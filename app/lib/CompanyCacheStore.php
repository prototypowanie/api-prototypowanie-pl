<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use PDO;
use RuntimeException;

/**
 * SQLite WAL store for multi-source NIP/VAT-UE lookup cache, daily quotas, and circuit-breaker state.
 */
final class CompanyCacheStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu cache NIP.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->pdo->exec('PRAGMA synchronous = NORMAL;');
        $this->pdo->exec('PRAGMA busy_timeout = 5000;');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS company_cache (
    cache_key TEXT PRIMARY KEY,
    country TEXT NOT NULL,
    nip TEXT NOT NULL,
    vat_id TEXT NOT NULL,
    source TEXT NOT NULL,
    is_negative INTEGER NOT NULL DEFAULT 0,
    payload_json TEXT NOT NULL,
    fetched_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    stale_until INTEGER NOT NULL,
    hit_count INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS provider_state (
    provider_key TEXT PRIMARY KEY,
    day_key TEXT NOT NULL DEFAULT '',
    day_count INTEGER NOT NULL DEFAULT 0,
    consec_errors INTEGER NOT NULL DEFAULT 0,
    circuit_open_until INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL
);
SQL);
    }

    public function get(string $cacheKey, int $now): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM company_cache WHERE cache_key = :k LIMIT 1');
        $stmt->execute([':k' => $cacheKey]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $payload = json_decode((string)$row['payload_json'], true);
        if (!is_array($payload)) {
            return null;
        }
        $expiresAt = (int)$row['expires_at'];
        $staleUntil = (int)$row['stale_until'];
        $state = $now <= $expiresAt ? 'fresh' : ($now <= $staleUntil ? 'stale' : 'expired');
        if ($state === 'fresh') {
            $up = $this->pdo->prepare('UPDATE company_cache SET hit_count = hit_count + 1 WHERE cache_key = :k');
            $up->execute([':k' => $cacheKey]);
            $row['hit_count'] = ((int)$row['hit_count']) + 1;
        }
        return ['state' => $state, 'row' => $row, 'payload' => $payload];
    }

    public function putPositive(string $cacheKey, array $company, int $now, int $freshTtl, int $staleTtl): void
    {
        $json = json_encode($company, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO company_cache (
    cache_key, country, nip, vat_id, source, is_negative, payload_json,
    fetched_at, expires_at, stale_until, hit_count, updated_at
) VALUES (
    :k, :cc, :nip, :vid, :src, 0, :json,
    :f, :e, :s, 0, :u
)
ON CONFLICT(cache_key) DO UPDATE SET
    country = excluded.country,
    nip = excluded.nip,
    vat_id = excluded.vat_id,
    source = excluded.source,
    is_negative = 0,
    payload_json = excluded.payload_json,
    fetched_at = excluded.fetched_at,
    expires_at = excluded.expires_at,
    stale_until = excluded.stale_until,
    updated_at = excluded.updated_at
SQL);
        $stmt->execute([
            ':k' => $cacheKey,
            ':cc' => (string)($company['country'] ?? 'PL'),
            ':nip' => (string)($company['nip'] ?? ''),
            ':vid' => (string)($company['vat_id'] ?? ''),
            ':src' => (string)($company['source'] ?? 'unknown'),
            ':json' => $json,
            ':f' => $now,
            ':e' => $now + max(60, $freshTtl),
            ':s' => $now + max($freshTtl, $staleTtl),
            ':u' => gmdate('c', $now),
        ]);
    }

    public function putNegative(
        string $cacheKey,
        string $country,
        string $nip,
        string $vatId,
        string $source,
        string $reason,
        int $now,
        int $negTtl
    ): void {
        $json = json_encode(['error' => $reason, 'source' => $source], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO company_cache (
    cache_key, country, nip, vat_id, source, is_negative, payload_json,
    fetched_at, expires_at, stale_until, hit_count, updated_at
) VALUES (
    :k, :cc, :nip, :vid, :src, 1, :json,
    :f, :e, :s, 0, :u
)
ON CONFLICT(cache_key) DO UPDATE SET
    source = excluded.source,
    is_negative = 1,
    payload_json = excluded.payload_json,
    fetched_at = excluded.fetched_at,
    expires_at = excluded.expires_at,
    stale_until = excluded.stale_until,
    updated_at = excluded.updated_at
SQL);
        $exp = $now + max(60, $negTtl);
        $stmt->execute([
            ':k' => $cacheKey,
            ':cc' => $country,
            ':nip' => $nip,
            ':vid' => $vatId,
            ':src' => $source,
            ':json' => $json,
            ':f' => $now,
            ':e' => $exp,
            ':s' => $exp,
            ':u' => gmdate('c', $now),
        ]);
    }

    private function loadProviderRow(string $providerKey, int $now): array
    {
        $day = gmdate('Y-m-d', $now);
        $stmt = $this->pdo->prepare('SELECT * FROM provider_state WHERE provider_key = :p LIMIT 1');
        $stmt->execute([':p' => $providerKey]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return [
                'provider_key' => $providerKey,
                'day_key' => $day,
                'day_count' => 0,
                'consec_errors' => 0,
                'circuit_open_until' => 0,
                'last_error' => '',
            ];
        }
        if ((string)$row['day_key'] !== $day) {
            $row['day_key'] = $day;
            $row['day_count'] = 0;
        }
        return $row;
    }

    public function canQueryProvider(string $providerKey, int $now, int $dailyLimit = 0): array
    {
        $row = $this->loadProviderRow($providerKey, $now);
        $openUntil = (int)$row['circuit_open_until'];
        $dayCount = (int)$row['day_count'];
        if ($openUntil > $now) {
            return [
                'allowed' => false,
                'reason' => 'circuit_open',
                'day_count' => $dayCount,
                'circuit_open_until' => $openUntil,
            ];
        }
        if ($dailyLimit > 0 && $dayCount >= $dailyLimit) {
            return [
                'allowed' => false,
                'reason' => 'daily_quota_reached',
                'day_count' => $dayCount,
                'circuit_open_until' => 0,
            ];
        }
        return [
            'allowed' => true,
            'reason' => 'ok',
            'day_count' => $dayCount,
            'circuit_open_until' => 0,
        ];
    }

    public function recordProviderSuccess(string $providerKey, int $now): void
    {
        $row = $this->loadProviderRow($providerKey, $now);
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO provider_state (provider_key, day_key, day_count, consec_errors, circuit_open_until, last_error, updated_at)
VALUES (:p, :d, :dc, 0, 0, '', :u)
ON CONFLICT(provider_key) DO UPDATE SET
    day_key = excluded.day_key,
    day_count = excluded.day_count,
    consec_errors = 0,
    circuit_open_until = 0,
    last_error = '',
    updated_at = excluded.updated_at
SQL);
        $stmt->execute([
            ':p' => $providerKey,
            ':d' => $row['day_key'],
            ':dc' => ((int)$row['day_count']) + 1,
            ':u' => gmdate('c', $now),
        ]);
    }

    public function recordProviderFailure(
        string $providerKey,
        int $now,
        string $error,
        int $threshold,
        int $cooldownSec,
        ?int $forceCooldownSec = null
    ): void {
        $row = $this->loadProviderRow($providerKey, $now);
        $errors = ((int)$row['consec_errors']) + 1;
        $openUntil = (int)$row['circuit_open_until'];
        if ($forceCooldownSec !== null) {
            $openUntil = $now + max(60, $forceCooldownSec);
        } elseif ($errors >= max(1, $threshold)) {
            $openUntil = $now + max(30, $cooldownSec);
        }
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO provider_state (provider_key, day_key, day_count, consec_errors, circuit_open_until, last_error, updated_at)
VALUES (:p, :d, :dc, :ce, :cu, :le, :u)
ON CONFLICT(provider_key) DO UPDATE SET
    day_key = excluded.day_key,
    day_count = excluded.day_count,
    consec_errors = excluded.consec_errors,
    circuit_open_until = excluded.circuit_open_until,
    last_error = excluded.last_error,
    updated_at = excluded.updated_at
SQL);
        $stmt->execute([
            ':p' => $providerKey,
            ':d' => $row['day_key'],
            ':dc' => ((int)$row['day_count']) + 1,
            ':ce' => $errors,
            ':cu' => $openUntil,
            ':le' => mb_substr($error, 0, 240, 'UTF-8'),
            ':u' => gmdate('c', $now),
        ]);
    }

    public function allProviderStates(int $now): array
    {
        $day = gmdate('Y-m-d', $now);
        $rows = $this->pdo->query('SELECT * FROM provider_state ORDER BY provider_key')->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $row) {
            $pKey = (string)$row['provider_key'];
            $dayCount = ((string)$row['day_key'] === $day) ? (int)$row['day_count'] : 0;
            $openUntil = (int)$row['circuit_open_until'];
            $out[$pKey] = [
                'day_count' => $dayCount,
                'consec_errors' => (int)$row['consec_errors'],
                'circuit_open' => $openUntil > $now,
                'circuit_open_until' => $openUntil > $now ? $openUntil : 0,
                'last_error' => (string)$row['last_error'],
            ];
        }
        return $out;
    }

    public function cacheStats(int $now): array
    {
        $stmt = $this->pdo->prepare(<<<SQL
SELECT
    COUNT(*) AS entries_total,
    COALESCE(SUM(CASE WHEN is_negative = 0 THEN 1 ELSE 0 END), 0) AS positive_entries,
    COALESCE(SUM(CASE WHEN is_negative = 1 THEN 1 ELSE 0 END), 0) AS negative_entries,
    COALESCE(SUM(CASE WHEN expires_at >= :now THEN 1 ELSE 0 END), 0) AS fresh_entries,
    COALESCE(SUM(CASE WHEN expires_at < :now AND stale_until >= :now THEN 1 ELSE 0 END), 0) AS stale_entries,
    COALESCE(SUM(hit_count), 0) AS total_cache_hits,
    MAX(updated_at) AS last_lookup_at
FROM company_cache
SQL);
        $stmt->execute([':now' => $now]);
        $row = $stmt->fetch() ?: [];
        return [
            'entries_total' => (int)($row['entries_total'] ?? 0),
            'positive_entries' => (int)($row['positive_entries'] ?? 0),
            'negative_entries' => (int)($row['negative_entries'] ?? 0),
            'fresh_entries' => (int)($row['fresh_entries'] ?? 0),
            'stale_entries' => (int)($row['stale_entries'] ?? 0),
            'total_cache_hits' => (int)($row['total_cache_hits'] ?? 0),
            'last_lookup_at' => $row['last_lookup_at'] !== null && $row['last_lookup_at'] !== '' ? (string)$row['last_lookup_at'] : null,
        ];
    }
}
