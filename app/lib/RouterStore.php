<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use PDO;
use RuntimeException;

/**
 * SQLite WAL store for centrally routed payment and subscription intents (api.prototypowanie.pl).
 */
final class RouterStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy routera płatności.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS routed_intents (
    id TEXT PRIMARY KEY,
    channel_id TEXT NOT NULL,
    channel_domain TEXT NOT NULL,
    external_order_id TEXT NOT NULL,
    mode TEXT NOT NULL,
    billing_interval TEXT NOT NULL DEFAULT 'one_time',
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    currency TEXT NOT NULL,
    amount_minor INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    buyer_email TEXT NOT NULL,
    buyer_country TEXT NOT NULL DEFAULT 'PL',
    buyer_vat_id TEXT NOT NULL DEFAULT '',
    billing_entity_id TEXT NOT NULL,
    selected_provider TEXT NOT NULL,
    geo_route_json TEXT NOT NULL,
    status TEXT NOT NULL,
    is_live INTEGER NOT NULL DEFAULT 0,
    provider_reference TEXT NOT NULL DEFAULT '',
    receipt_sha256 TEXT NOT NULL DEFAULT '',
    callback_url TEXT NOT NULL DEFAULT '',
    cancel_at_period_end INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (channel_id, external_order_id)
);

CREATE TABLE IF NOT EXISTS router_webhooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_key TEXT NOT NULL UNIQUE,
    intent_id TEXT NOT NULL,
    provider TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS channel_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    intent_id TEXT NOT NULL,
    channel_id TEXT NOT NULL,
    target_url TEXT NOT NULL,
    event_type TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    signature TEXT NOT NULL,
    http_code INTEGER NOT NULL DEFAULT 0,
    delivered_at TEXT NOT NULL DEFAULT '',
    last_error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
SQL);
    }

    public function findByChannelOrder(string $channelId, string $extOrderId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM routed_intents WHERE channel_id = :c AND external_order_id = :o LIMIT 1');
        $stmt->execute([':c' => $channelId, ':o' => $extOrderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function getIntent(string $id): ?array
    {
        if (preg_match('/^rpay_[a-f0-9]{20,40}$/', $id) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM routed_intents WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function createIntent(array $input, array $channel, array $route): array
    {
        $channelId = (string)$channel['channel_id'];
        $extOrderId = trim((string)($input['external_order_id'] ?? ''));
        $planId = trim((string)($input['plan_id'] ?? ''));
        $planName = trim((string)($input['plan_name'] ?? ''));
        $mode = in_array((string)($input['mode'] ?? 'payment'), ['payment', 'subscription'], true)
            ? (string)$input['mode']
            : 'payment';
        $interval = in_array((string)($input['billing_interval'] ?? 'one_time'), ['one_time', 'month', 'year'], true)
            ? (string)$input['billing_interval']
            : ($mode === 'subscription' ? 'month' : 'one_time');
        $amountMinor = (int)($input['amount_minor'] ?? -1);
        $vatMinor = (int)($input['vat_minor'] ?? -1);
        $grossMinor = (int)($input['gross_minor'] ?? -1);
        $buyerEmail = strtolower(trim((string)($input['buyer_email'] ?? '')));

        if (!preg_match('/^[a-z0-9._-]{2,64}$/i', $extOrderId) || $planId === '' || $planName === '') {
            throw new RuntimeException('Nieprawidłowe dane zamówienia lub planu.', 422);
        }
        if ($amountMinor < 0 || $vatMinor < 0 || $grossMinor <= 0 || ($amountMinor + $vatMinor) !== $grossMinor) {
            throw new RuntimeException('Niespójne kwoty (netto + VAT != brutto).', 422);
        }
        if (!filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Wymagany poprawny adres e-mail nabywcy.', 422);
        }

        $existing = $this->findByChannelOrder($channelId, $extOrderId);
        if ($existing !== null) {
            if ((int)$existing['gross_minor'] !== $grossMinor || (string)$existing['currency'] !== (string)$route['currency']) {
                throw new RuntimeException('Istniejąca intencja ma inną kwotę lub walutę.', 409);
            }
            return $existing;
        }

        $id = 'rpay_' . bin2hex(random_bytes(14));
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO routed_intents (
    id, channel_id, channel_domain, external_order_id, mode, billing_interval,
    plan_id, plan_name, currency, amount_minor, vat_minor, gross_minor,
    buyer_email, buyer_country, buyer_vat_id, billing_entity_id, selected_provider,
    geo_route_json, status, callback_url, created_at, updated_at
) VALUES (
    :id, :cid, :cdom, :ext, :mode, :ival,
    :pid, :pname, :curr, :net, :vat, :gross,
    :email, :cc, :vatid, :ent, :prov,
    :rjson, 'open', :cb, :now, :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':cid' => $channelId,
            ':cdom' => (string)($channel['domain'] ?? ''),
            ':ext' => $extOrderId,
            ':mode' => $mode,
            ':ival' => $interval,
            ':pid' => $planId,
            ':pname' => $planName,
            ':curr' => (string)$route['currency'],
            ':net' => $amountMinor,
            ':vat' => $vatMinor,
            ':gross' => $grossMinor,
            ':email' => $buyerEmail,
            ':cc' => (string)$route['country'],
            ':vatid' => trim((string)($input['buyer_vat_id'] ?? '')),
            ':ent' => (string)($route['billing_entity']['id'] ?? 'prototypowanie-pl'),
            ':prov' => (string)$route['selected_provider'],
            ':rjson' => json_encode($route, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':cb' => trim((string)($input['callback_url'] ?? ($channel['webhook_url'] ?? ''))),
            ':now' => $now,
        ]);
        return $this->getIntent($id) ?? throw new RuntimeException('Błąd odczytu intencji.', 500);
    }

    public function cancelSubscription(string $channelId, string $intentId): array
    {
        $intent = $this->getIntent($intentId);
        if ($intent === null || (string)$intent['channel_id'] !== $channelId) {
            throw new RuntimeException('Nie znaleziono intencji subskrypcji.', 404);
        }
        if ((string)$intent['mode'] !== 'subscription') {
            throw new RuntimeException('Tylko intencje subskrypcyjne można anulować.', 422);
        }
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE routed_intents
SET status = 'cancelled', cancel_at_period_end = 1, updated_at = :now
WHERE id = :id AND channel_id = :cid
SQL);
        $stmt->execute([':now' => $now, ':id' => $intentId, ':cid' => $channelId]);
        return $this->getIntent($intentId) ?? $intent;
    }

    public function markSettled(string $intentId, string $provider, bool $isLive, string $ref, string $eventKey, array $payload): array
    {
        $intent = $this->getIntent($intentId);
        if ($intent === null) {
            throw new RuntimeException('Nie znaleziono intencji.', 404);
        }
        $now = gmdate('c');
        $newStatus = ((string)$intent['mode'] === 'subscription') ? 'active' : 'paid';
        $sha = hash('sha256', (string)json_encode([$intentId, $provider, $isLive ? 1 : 0, $ref, $now]));

        $stmt = $this->pdo->prepare(<<<SQL
UPDATE routed_intents
SET status = :st, is_live = :live, selected_provider = :prov, provider_reference = :ref, receipt_sha256 = :sha, updated_at = :now
WHERE id = :id
SQL);
        $stmt->execute([
            ':st' => $newStatus,
            ':live' => $isLive ? 1 : 0,
            ':prov' => $provider,
            ':ref' => $ref,
            ':sha' => $sha,
            ':now' => $now,
            ':id' => $intentId,
        ]);
        $ev = $this->pdo->prepare('INSERT OR IGNORE INTO router_webhooks (event_key, intent_id, provider, payload_json, created_at) VALUES (:k, :id, :p, :pl, :now)');
        $ev->execute([
            ':k' => $eventKey,
            ':id' => $intentId,
            ':p' => $provider,
            ':pl' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => $now,
        ]);
        return $this->getIntent($intentId) ?? $intent;
    }

    public function recordOutbox(string $intentId, string $channelId, string $url, string $ev, string $payload, string $sig, int $code, bool $ok, string $err): void
    {
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO channel_outbox (intent_id, channel_id, target_url, event_type, payload_json, signature, http_code, delivered_at, last_error, created_at)
VALUES (:id, :cid, :url, :ev, :pl, :sig, :code, :deliv, :err, :now)
SQL);
        $now = gmdate('c');
        $stmt->execute([
            ':id' => $intentId,
            ':cid' => $channelId,
            ':url' => $url,
            ':ev' => $ev,
            ':pl' => $payload,
            ':sig' => $sig,
            ':code' => $code,
            ':deliv' => $ok ? $now : '',
            ':err' => $err,
            ':now' => $now,
        ]);
    }
}
