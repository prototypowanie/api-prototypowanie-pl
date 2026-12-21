<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use PDO;
use RuntimeException;

/**
 * Central Offer & Price Registry (SQLite + JSON SSOT seed) synchronized with SaaS sites
 * and managed from admin.prototypowanie.pl.
 */
final class OfferRegistryStore
{
    private PDO $pdo;

    public function __construct(string $dbPath, array $seedChannels = [])
    {
        if ($dbPath === '') {
            throw new RuntimeException('Brak ścieżki bazy rejestru ofert.', 500);
        }
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy ofert.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
        if ($seedChannels !== []) {
            $this->ensureSeeded($seedChannels);
        }
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS offer_channels (
    channel_id TEXT PRIMARY KEY,
    org TEXT NOT NULL DEFAULT '',
    repo TEXT NOT NULL DEFAULT '',
    domain TEXT NOT NULL DEFAULT '',
    parent_domain TEXT NOT NULL DEFAULT '',
    brand TEXT NOT NULL DEFAULT '',
    currency TEXT NOT NULL DEFAULT 'PLN',
    modes_json TEXT NOT NULL DEFAULT '["payment"]',
    saas_catalog_url TEXT NOT NULL DEFAULT '',
    managed TEXT NOT NULL DEFAULT 'scaffold',
    last_synced_at TEXT NOT NULL DEFAULT '',
    sync_status TEXT NOT NULL DEFAULT 'seeded',
    sync_diff_json TEXT NOT NULL DEFAULT '[]',
    updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS offer_plans (
    channel_id TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    name TEXT NOT NULL,
    sub_pl TEXT NOT NULL DEFAULT '',
    mode TEXT NOT NULL DEFAULT 'payment',
    billing_interval TEXT NOT NULL DEFAULT 'one_time',
    net_minor INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'PLN',
    quote_only INTEGER NOT NULL DEFAULT 0,
    featured INTEGER NOT NULL DEFAULT 0,
    active INTEGER NOT NULL DEFAULT 1,
    source TEXT NOT NULL DEFAULT 'registry-seed',
    revision INTEGER NOT NULL DEFAULT 1,
    updated_by TEXT NOT NULL DEFAULT 'system',
    updated_at TEXT NOT NULL,
    PRIMARY KEY (channel_id, plan_id)
);
CREATE TABLE IF NOT EXISTS offer_audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    channel_id TEXT NOT NULL,
    plan_id TEXT NOT NULL DEFAULT '',
    action TEXT NOT NULL,
    actor TEXT NOT NULL,
    before_json TEXT NOT NULL DEFAULT '{}',
    after_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_offer_audit_created ON offer_audit_log (created_at DESC);
SQL);
    }

    public function seedIfEmpty(array $channels): void
    {
        $this->ensureSeeded($channels);
    }

    public function ensureSeeded(array $channels): void
    {
        $existingIds = [];
        foreach ($this->pdo->query('SELECT channel_id FROM offer_channels')->fetchAll() as $row) {
            $existingIds[(string)($row['channel_id'] ?? '')] = true;
        }
        $existingPlans = [];
        foreach ($this->pdo->query('SELECT channel_id, plan_id FROM offer_plans')->fetchAll() as $row) {
            $existingPlans[(string)($row['channel_id'] ?? '') . '|' . (string)($row['plan_id'] ?? '')] = true;
        }
        $auditedPlans = [];
        foreach ($this->pdo->query("SELECT DISTINCT channel_id, plan_id FROM offer_audit_log WHERE plan_id != ''")->fetchAll() as $row) {
            $auditedPlans[(string)($row['channel_id'] ?? '') . '|' . (string)($row['plan_id'] ?? '')] = true;
        }
        $now = gmdate('c');
        $this->pdo->beginTransaction();
        try {
            $insCh = $this->pdo->prepare(<<<SQL
INSERT OR IGNORE INTO offer_channels
    (channel_id, org, repo, domain, parent_domain, brand, currency, modes_json, saas_catalog_url, managed, sync_status, updated_at)
VALUES
    (:cid, :org, :repo, :domain, :parent, :brand, :curr, :modes, :saas, :managed, 'seeded', :now)
SQL);
            $insPlan = $this->pdo->prepare(<<<SQL
INSERT OR IGNORE INTO offer_plans
    (channel_id, plan_id, name, sub_pl, mode, billing_interval, net_minor, currency, quote_only, featured, active, source, revision, updated_by, updated_at)
VALUES
    (:cid, :pid, :name, :sub, :mode, :ival, :net, :curr, :quote, :feat, 1, 'registry-seed', 1, 'seed', :now)
SQL);
            foreach ($channels as $ch) {
                $cid = trim((string)($ch['channel_id'] ?? ''));
                if ($cid === '') {
                    continue;
                }
                if (!isset($existingIds[$cid])) {
                    $domain = trim((string)($ch['domain'] ?? ''));
                    $saasUrl = trim((string)($ch['saas_catalog_url'] ?? ''));
                    if ($saasUrl === '' && $domain !== '') {
                        $saasUrl = $cid === 'pay-onitok-com'
                            ? 'https://user.onitok.com/api.php?op=catalog'
                            : ('https://' . $domain . '/api.php?op=catalog');
                    }
                    $insCh->execute([
                        ':cid' => $cid,
                        ':org' => (string)($ch['org'] ?? ''),
                        ':repo' => (string)($ch['repo'] ?? ''),
                        ':domain' => $domain,
                        ':parent' => (string)($ch['parent_domain'] ?? ''),
                        ':brand' => (string)($ch['brand'] ?? $cid),
                        ':curr' => strtoupper((string)($ch['currency'] ?? 'PLN')),
                        ':modes' => json_encode(array_values((array)($ch['modes'] ?? ['payment'])), JSON_UNESCAPED_SLASHES),
                        ':saas' => $saasUrl,
                        ':managed' => (string)($ch['managed'] ?? 'scaffold'),
                        ':now' => $now,
                    ]);
                    $existingIds[$cid] = true;
                }
                foreach ((array)($ch['plans'] ?? []) as $p) {
                    $pid = trim((string)($p['id'] ?? ''));
                    if ($pid === '') {
                        continue;
                    }
                    $key = $cid . '|' . $pid;
                    if (isset($existingPlans[$key]) || isset($auditedPlans[$key])) {
                        continue;
                    }
                    $insPlan->execute([
                        ':cid' => $cid,
                        ':pid' => $pid,
                        ':name' => (string)($p['name'] ?? $pid),
                        ':sub' => (string)($p['sub_pl'] ?? ''),
                        ':mode' => (string)($p['mode'] ?? 'payment'),
                        ':ival' => (string)($p['interval'] ?? 'one_time'),
                        ':net' => (int)($p['net_minor'] ?? 0),
                        ':curr' => strtoupper((string)($p['currency'] ?? $ch['currency'] ?? 'PLN')),
                        ':quote' => !empty($p['quote_only']) ? 1 : 0,
                        ':feat' => !empty($p['featured']) ? 1 : 0,
                        ':now' => $now,
                    ]);
                    $existingPlans[$key] = true;
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function listChannels(?string $channelFilter = null, bool $includeInactive = false): array
    {
        if ($channelFilter !== null && $channelFilter !== '') {
            $stmt = $this->pdo->prepare('SELECT * FROM offer_channels WHERE channel_id = :cid ORDER BY channel_id');
            $stmt->execute([':cid' => $channelFilter]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $this->pdo->query('SELECT * FROM offer_channels ORDER BY channel_id')->fetchAll();
        }

        $planSql = $includeInactive
            ? 'SELECT * FROM offer_plans ORDER BY channel_id, plan_id'
            : 'SELECT * FROM offer_plans WHERE active = 1 ORDER BY channel_id, plan_id';
        $planRows = $this->pdo->query($planSql)->fetchAll();
        $plansByChannel = [];
        foreach ($planRows as $pr) {
            $plansByChannel[(string)$pr['channel_id']][] = self::formatPlan($pr);
        }

        $out = [];
        foreach ($rows as $row) {
            $cid = (string)$row['channel_id'];
            $plans = $plansByChannel[$cid] ?? [];
            $modes = json_decode((string)$row['modes_json'], true);
            $diff = json_decode((string)$row['sync_diff_json'], true);
            $digest = hash('sha256', json_encode($plans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
            $out[] = [
                'channel_id' => $cid,
                'org' => (string)$row['org'],
                'repo' => (string)$row['repo'],
                'domain' => (string)$row['domain'],
                'parent_domain' => (string)$row['parent_domain'],
                'brand' => (string)$row['brand'],
                'currency' => (string)$row['currency'],
                'modes' => is_array($modes) ? $modes : ['payment'],
                'saas_catalog_url' => (string)$row['saas_catalog_url'],
                'managed' => (string)$row['managed'],
                'last_synced_at' => (string)$row['last_synced_at'],
                'sync_status' => (string)$row['sync_status'],
                'sync_diff' => is_array($diff) ? $diff : [],
                'updated_at' => (string)$row['updated_at'],
                'plans_sha256' => $digest,
                'plans' => $plans,
            ];
        }
        return $out;
    }

    public function getChannel(string $channelId, bool $includeInactive = false): ?array
    {
        $list = $this->listChannels($channelId, $includeInactive);
        return $list[0] ?? null;
    }

    public function upsertChannelMeta(string $channelId, array $meta, string $actor): array
    {
        $cid = trim($channelId);
        if (preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $cid) !== 1) {
            throw new RuntimeException('Nieprawidłowy identyfikator kanału.', 422);
        }
        $existing = $this->getChannel($cid, true);
        $now = gmdate('c');
        $saasUrl = trim((string)($meta['saas_catalog_url'] ?? ($existing['saas_catalog_url'] ?? '')));
        if ($saasUrl !== '' && !preg_match('#^https?://#i', $saasUrl)) {
            throw new RuntimeException('URL katalogu SaaS musi zaczynać się od https:// lub http://.', 422);
        }

        if ($existing === null) {
            $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO offer_channels
    (channel_id, org, repo, domain, parent_domain, brand, currency, modes_json, saas_catalog_url, managed, sync_status, updated_at)
VALUES
    (:cid, :org, :repo, :domain, :parent, :brand, :curr, :modes, :saas, :managed, 'manual', :now)
SQL);
            $stmt->execute([
                ':cid' => $cid,
                ':org' => trim((string)($meta['org'] ?? '')),
                ':repo' => trim((string)($meta['repo'] ?? $cid)),
                ':domain' => trim((string)($meta['domain'] ?? '')),
                ':parent' => trim((string)($meta['parent_domain'] ?? '')),
                ':brand' => trim((string)($meta['brand'] ?? $cid)),
                ':curr' => strtoupper(trim((string)($meta['currency'] ?? 'PLN'))),
                ':modes' => json_encode(array_values((array)($meta['modes'] ?? ['payment', 'subscription'])), JSON_UNESCAPED_SLASHES),
                ':saas' => $saasUrl,
                ':managed' => trim((string)($meta['managed'] ?? 'admin')),
                ':now' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare(<<<SQL
UPDATE offer_channels
SET brand = :brand,
    domain = :domain,
    currency = :curr,
    saas_catalog_url = :saas,
    updated_at = :now
WHERE channel_id = :cid
SQL);
            $stmt->execute([
                ':brand' => trim((string)($meta['brand'] ?? $existing['brand'])),
                ':domain' => trim((string)($meta['domain'] ?? $existing['domain'])),
                ':curr' => strtoupper(trim((string)($meta['currency'] ?? $existing['currency']))),
                ':saas' => $saasUrl,
                ':now' => $now,
                ':cid' => $cid,
            ]);
        }

        $after = $this->getChannel($cid, true);
        $this->recordAudit($cid, '', 'channel.upsert', $actor, $existing ?? [], $after ?? []);
        return $after ?? [];
    }

    public function upsertPlan(string $channelId, array $input, string $actor, string $source = 'admin'): array
    {
        $cid = trim($channelId);
        $pid = trim((string)($input['id'] ?? $input['plan_id'] ?? ''));
        if ($cid === '' || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/i', $pid) !== 1) {
            throw new RuntimeException('Wymagany poprawny channel_id oraz plan_id.', 422);
        }
        $ch = $this->getChannel($cid, true);
        if ($ch === null) {
            throw new RuntimeException('Nieznany kanał: ' . $cid, 404);
        }
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Nazwa planu jest wymagana.', 422);
        }
        $mode = in_array((string)($input['mode'] ?? 'payment'), ['payment', 'subscription'], true)
            ? (string)$input['mode']
            : 'payment';
        $interval = in_array((string)($input['interval'] ?? 'one_time'), ['one_time', 'month', 'year'], true)
            ? (string)$input['interval']
            : ($mode === 'subscription' ? 'month' : 'one_time');
        $netMinor = max(0, (int)($input['net_minor'] ?? 0));
        $currency = strtoupper(trim((string)($input['currency'] ?? $ch['currency'] ?? 'PLN')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new RuntimeException('Waluta musi być 3-literowym kodem ISO (np. PLN, EUR, USD).', 422);
        }
        $subPl = trim((string)($input['sub_pl'] ?? ''));
        $quoteOnly = !empty($input['quote_only']) ? 1 : 0;
        $featured = !empty($input['featured']) ? 1 : 0;
        $active = array_key_exists('active', $input) ? (!empty($input['active']) ? 1 : 0) : 1;
        $now = gmdate('c');

        $prevStmt = $this->pdo->prepare('SELECT * FROM offer_plans WHERE channel_id = :cid AND plan_id = :pid LIMIT 1');
        $prevStmt->execute([':cid' => $cid, ':pid' => $pid]);
        $prev = $prevStmt->fetch();
        $rev = is_array($prev) ? ((int)$prev['revision'] + 1) : 1;

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO offer_plans
    (channel_id, plan_id, name, sub_pl, mode, billing_interval, net_minor, currency, quote_only, featured, active, source, revision, updated_by, updated_at)
VALUES
    (:cid, :pid, :name, :sub, :mode, :ival, :net, :curr, :quote, :feat, :active, :src, :rev, :actor, :now)
ON CONFLICT(channel_id, plan_id) DO UPDATE SET
    name = excluded.name,
    sub_pl = excluded.sub_pl,
    mode = excluded.mode,
    billing_interval = excluded.billing_interval,
    net_minor = excluded.net_minor,
    currency = excluded.currency,
    quote_only = excluded.quote_only,
    featured = excluded.featured,
    active = excluded.active,
    source = excluded.source,
    revision = excluded.revision,
    updated_by = excluded.updated_by,
    updated_at = excluded.updated_at
SQL);
        $stmt->execute([
            ':cid' => $cid,
            ':pid' => $pid,
            ':name' => $name,
            ':sub' => $subPl,
            ':mode' => $mode,
            ':ival' => $interval,
            ':net' => $netMinor,
            ':curr' => $currency,
            ':quote' => $quoteOnly,
            ':feat' => $featured,
            ':active' => $active,
            ':src' => $source,
            ':rev' => $rev,
            ':actor' => $actor,
            ':now' => $now,
        ]);

        $this->pdo->prepare("UPDATE offer_channels SET sync_status = :st, updated_at = :now WHERE channel_id = :cid")->execute([
            ':st' => $source === 'saas-sync' ? 'synced' : 'admin-override',
            ':now' => $now,
            ':cid' => $cid,
        ]);

        $prevStmt->execute([':cid' => $cid, ':pid' => $pid]);
        $afterRow = $prevStmt->fetch();
        $after = is_array($afterRow) ? self::formatPlan($afterRow) : [];
        $this->recordAudit($cid, $pid, 'plan.upsert', $actor, is_array($prev) ? self::formatPlan($prev) : [], $after);
        return $after;
    }

    public function deletePlan(string $channelId, string $planId, string $actor): array
    {
        $cid = trim($channelId);
        $pid = trim($planId);
        $prevStmt = $this->pdo->prepare('SELECT * FROM offer_plans WHERE channel_id = :cid AND plan_id = :pid LIMIT 1');
        $prevStmt->execute([':cid' => $cid, ':pid' => $pid]);
        $prev = $prevStmt->fetch();
        if (!is_array($prev)) {
            throw new RuntimeException('Nie znaleziono planu do dezaktywacji.', 404);
        }
        $now = gmdate('c');
        $this->pdo->prepare('UPDATE offer_plans SET active = 0, revision = revision + 1, updated_by = :actor, updated_at = :now WHERE channel_id = :cid AND plan_id = :pid')
            ->execute([':actor' => $actor, ':now' => $now, ':cid' => $cid, ':pid' => $pid]);
        $prevStmt->execute([':cid' => $cid, ':pid' => $pid]);
        $afterRow = $prevStmt->fetch();
        $after = is_array($afterRow) ? self::formatPlan($afterRow) : [];
        $this->recordAudit($cid, $pid, 'plan.deactivate', $actor, self::formatPlan($prev), $after);
        return $after;
    }

    /**
     * Pull live offers/prices from a channel's SaaS catalog URL, calculate drift,
     * and optionally apply updates into the central registry.
     */
    public function syncFromSaas(string $channelId, array $cfg, string $actor, bool $apply = false): array
    {
        $ch = $this->getChannel($channelId, true);
        if ($ch === null) {
            throw new RuntimeException('Nieznany kanał: ' . $channelId, 404);
        }
        $url = trim((string)($ch['saas_catalog_url'] ?? ''));
        if ($url === '') {
            throw new RuntimeException('Kanał nie ma skonfigurowanego saas_catalog_url.', 422);
        }

        $allowLoopback = !empty($cfg['allow_loopback_urls']);
        $remote = self::fetchJson($url, $allowLoopback);
        $now = gmdate('c');
        if (!$remote['ok'] || !is_array($remote['data'])) {
            $err = 'HTTP ' . (int)$remote['status'] . ' przy pobieraniu ' . $url;
            $this->pdo->prepare('UPDATE offer_channels SET last_synced_at = :now, sync_status = :st, sync_diff_json = :diff WHERE channel_id = :cid')
                ->execute([
                    ':now' => $now,
                    ':st' => 'unreachable',
                    ':diff' => json_encode([['type' => 'error', 'message' => $err]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ':cid' => $channelId,
                ]);
            return [
                'channel_id' => $channelId,
                'saas_catalog_url' => $url,
                'ok' => false,
                'status' => 'unreachable',
                'error' => $err,
                'diffs' => [],
                'applied' => 0,
            ];
        }

        $rawItems = $remote['data']['packages'] ?? $remote['data']['plans'] ?? [];
        if (!is_array($rawItems)) {
            $rawItems = [];
        }

        $existingById = [];
        foreach ($ch['plans'] as $p) {
            $existingById[$p['id']] = $p;
        }

        $diffs = [];
        $applied = 0;
        foreach ($rawItems as $item) {
            if (!is_array($item) || empty($item['id'])) {
                continue;
            }
            $pid = trim((string)$item['id']);
            $rName = trim((string)($item['name'] ?? $pid));
            $rNet = (int)($item['net_minor'] ?? 0);
            $rCurr = strtoupper(trim((string)($item['currency'] ?? $ch['currency'] ?? 'PLN')));
            $rMode = in_array((string)($item['mode'] ?? ''), ['payment', 'subscription'], true)
                ? (string)$item['mode']
                : ($existingById[$pid]['mode'] ?? 'payment');
            $rInterval = in_array((string)($item['interval'] ?? ''), ['one_time', 'month', 'year'], true)
                ? (string)$item['interval']
                : ($existingById[$pid]['interval'] ?? ($rMode === 'subscription' ? 'month' : 'one_time'));
            $rSub = trim((string)($item['sub_pl'] ?? ($existingById[$pid]['sub_pl'] ?? '')));
            $rQuote = !empty($item['quote_only']);
            $rFeatured = !empty($item['featured']);

            $cur = $existingById[$pid] ?? null;
            if ($cur === null) {
                $diffs[] = ['type' => 'added', 'plan_id' => $pid, 'remote_net_minor' => $rNet, 'remote_name' => $rName, 'currency' => $rCurr];
            } elseif ((int)$cur['net_minor'] !== $rNet || (string)$cur['currency'] !== $rCurr || (string)$cur['name'] !== $rName) {
                $diffs[] = [
                    'type' => 'changed',
                    'plan_id' => $pid,
                    'local_net_minor' => (int)$cur['net_minor'],
                    'remote_net_minor' => $rNet,
                    'local_currency' => (string)$cur['currency'],
                    'remote_currency' => $rCurr,
                    'local_name' => (string)$cur['name'],
                    'remote_name' => $rName,
                ];
            }

            if ($apply && ($cur === null || (int)$cur['net_minor'] !== $rNet || (string)$cur['currency'] !== $rCurr || (string)$cur['name'] !== $rName || (string)$cur['sub_pl'] !== $rSub)) {
                $this->upsertPlan($channelId, [
                    'id' => $pid,
                    'name' => $rName,
                    'sub_pl' => $rSub,
                    'mode' => $rMode,
                    'interval' => $rInterval,
                    'net_minor' => $rNet,
                    'currency' => $rCurr,
                    'quote_only' => $rQuote,
                    'featured' => $rFeatured,
                    'active' => true,
                ], $actor, 'saas-sync');
                $applied++;
            }
        }

        $status = $diffs === [] ? 'synced' : ($apply ? 'synced' : 'drift');
        $this->pdo->prepare('UPDATE offer_channels SET last_synced_at = :now, sync_status = :st, sync_diff_json = :diff WHERE channel_id = :cid')
            ->execute([
                ':now' => $now,
                ':st' => $status,
                ':diff' => json_encode($apply ? [] : $diffs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ':cid' => $channelId,
            ]);

        return [
            'channel_id' => $channelId,
            'saas_catalog_url' => $url,
            'ok' => true,
            'status' => $status,
            'remote_count' => count($rawItems),
            'diffs' => $diffs,
            'applied' => $applied,
            'synced_at' => $now,
        ];
    }

    public function exportCanonicalRegistry(array $cfg): array
    {
        $baseFile = (string)($cfg['channels_registry_file'] ?? '');
        $base = ($baseFile !== '' && is_file($baseFile))
            ? (json_decode((string)@file_get_contents($baseFile), true) ?: [])
            : [];
        $baseById = [];
        foreach ((array)($base['channels'] ?? []) as $c) {
            if (!empty($c['channel_id'])) {
                $baseById[(string)$c['channel_id']] = $c;
            }
        }

        $channels = [];
        foreach ($this->listChannels(null, false) as $ch) {
            $orig = $baseById[$ch['channel_id']] ?? [];
            $exportedPlans = [];
            foreach ($ch['plans'] as $p) {
                $planEntry = [
                    'id' => $p['id'],
                    'name' => $p['name'],
                    'mode' => $p['mode'],
                    'interval' => $p['interval'],
                    'net_minor' => $p['net_minor'],
                    'currency' => $p['currency'],
                ];
                if ($p['sub_pl'] !== '') {
                    $planEntry['sub_pl'] = $p['sub_pl'];
                }
                if ($p['quote_only']) {
                    $planEntry['quote_only'] = true;
                }
                if ($p['featured']) {
                    $planEntry['featured'] = true;
                }
                $exportedPlans[] = $planEntry;
            }
            $channels[] = array_merge($orig, [
                'channel_id' => $ch['channel_id'],
                'org' => $ch['org'],
                'repo' => $ch['repo'],
                'domain' => $ch['domain'],
                'parent_domain' => $ch['parent_domain'],
                'brand' => $ch['brand'],
                'currency' => $ch['currency'],
                'modes' => $ch['modes'],
                'saas_catalog_url' => $ch['saas_catalog_url'],
                'plans' => $exportedPlans,
                'managed' => $ch['managed'],
            ]);
        }

        $doc = [
            'schema' => (string)($base['schema'] ?? 'prototypowanie.pay-channels/v1'),
            'router_api_url' => (string)($base['router_api_url'] ?? 'https://api.prototypowanie.pl'),
            'personauth_issuer' => (string)($base['personauth_issuer'] ?? 'https://personauth.com'),
            'exported_at' => gmdate('c'),
            'channels' => $channels,
        ];
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        return [
            'sha256' => hash('sha256', $json),
            'channels_count' => count($channels),
            'plans_count' => array_sum(array_map(static fn(array $c): int => count($c['plans']), $channels)),
            'registry' => $doc,
        ];
    }

    public function auditLog(int $limit = 50): array
    {
        $lim = max(1, min(200, $limit));
        $rows = $this->pdo->query("SELECT * FROM offer_audit_log ORDER BY id DESC LIMIT {$lim}")->fetchAll();
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'channel_id' => (string)$r['channel_id'],
            'plan_id' => (string)$r['plan_id'],
            'action' => (string)$r['action'],
            'actor' => (string)$r['actor'],
            'before' => json_decode((string)$r['before_json'], true) ?: [],
            'after' => json_decode((string)$r['after_json'], true) ?: [],
            'created_at' => (string)$r['created_at'],
        ], $rows);
    }

    private function recordAudit(string $channelId, string $planId, string $action, string $actor, array $before, array $after): void
    {
        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO offer_audit_log (channel_id, plan_id, action, actor, before_json, after_json, created_at)
VALUES (:cid, :pid, :act, :actor, :before, :after, :now)
SQL);
        $stmt->execute([
            ':cid' => $channelId,
            ':pid' => $planId,
            ':act' => $action,
            ':actor' => $actor,
            ':before' => json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':after' => json_encode($after, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => gmdate('c'),
        ]);
    }

    private static function formatPlan(array $r): array
    {
        return [
            'id' => (string)$r['plan_id'],
            'name' => (string)$r['name'],
            'sub_pl' => (string)$r['sub_pl'],
            'mode' => (string)$r['mode'],
            'interval' => (string)$r['billing_interval'],
            'net_minor' => (int)$r['net_minor'],
            'currency' => (string)$r['currency'],
            'quote_only' => (int)$r['quote_only'] === 1,
            'featured' => (int)$r['featured'] === 1,
            'active' => (int)$r['active'] === 1,
            'source' => (string)$r['source'],
            'revision' => (int)$r['revision'],
            'updated_by' => (string)$r['updated_by'],
            'updated_at' => (string)$r['updated_at'],
        ];
    }

    private static function fetchJson(string $url, bool $allowLoopback): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($scheme !== 'https' && !($allowLoopback && $isLoop && $scheme === 'http')) {
            return ['ok' => false, 'status' => 0, 'data' => null];
        }
        if (extension_loaded('curl')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'status' => 0, 'data' => null];
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 7,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_PROTOCOLS => $allowLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                CURLOPT_SSL_VERIFYPEER => !$isLoop,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: PrototypowanieOfferSync/1.0'],
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            return ['ok' => is_array($decoded) && $code >= 200 && $code < 300, 'status' => $code, 'data' => is_array($decoded) ? $decoded : null];
        }
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $ctx);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return ['ok' => is_array($decoded), 'status' => is_array($decoded) ? 200 : 0, 'data' => is_array($decoded) ? $decoded : null];
    }
}
