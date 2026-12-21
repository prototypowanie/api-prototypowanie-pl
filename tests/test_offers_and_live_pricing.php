<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/RouterConfig.php';
require_once dirname(__DIR__) . '/app/lib/GeoRouter.php';
require_once dirname(__DIR__) . '/app/lib/RouterStore.php';
require_once dirname(__DIR__) . '/app/lib/OfferRegistryStore.php';
require_once dirname(__DIR__) . '/app/lib/AdminAuth.php';

use Prototypowanie\PayRouter\OfferRegistryStore;
use Prototypowanie\PayRouter\RouterConfig;

function assertOffer(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function httpCallOffer(string $url, string $method = 'GET', ?string $body = null, array $headers = [], ?string &$respBody = null): int
{
    $opts = [
        'http' => [
            'method' => $method,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => implode("\r\n", $headers),
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    }
    $ctx = stream_context_create($opts);
    $raw = @file_get_contents($url, false, $ctx);
    $respBody = is_string($raw) ? $raw : '';
    $statusLine = $http_response_header[0] ?? '';
    if (preg_match('#\s(\d{3})\b#', $statusLine, $m) === 1) {
        return (int)$m[1];
    }
    return 0;
}

function pickFreePort(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0');
    assertOffer($sock !== false, 'allocated ephemeral loopback port');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string)$name);
    return (int)end($parts);
}

$tmp = sys_get_temp_dir() . '/prototypowanie-offers-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$pids = [];

try {
    $cfgFile = $tmp . '/api.config.php';
    $dbFile = $tmp . '/router.sqlite';
    $offersDb = $tmp . '/offers-registry.sqlite';
    $publicPort = pickFreePort();
    $adminPort = pickFreePort();
    $unauthPort = pickFreePort();
    $wrongPort = pickFreePort();

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$publicPort}",
        'db_path' => $dbFile,
        'offers_db_path' => $offersDb,
        'routing_rules_file' => dirname(__DIR__) . '/config/routing.rules.json',
        'channels_registry_file' => dirname(__DIR__) . '/config/channels.registry.json',
        'allow_loopback_urls' => true,
    ], true) . ";\n");

    putenv("PROTOTYPOWANIE_PAY_API_CONFIG={$cfgFile}");
    putenv("PROTOTYPOWANIE_PAY_API_DB={$dbFile}");
    putenv("PROTOTYPOWANIE_OFFERS_DB={$offersDb}");
    putenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1');

    $cfg = RouterConfig::load();
    $seed = RouterConfig::registry($cfg);
    $offers = new OfferRegistryStore($offersDb, $seed);

    // 1. Incremental ensureSeeded preserves admin override while adding newly added channel
    $offers->upsertPlan('pay-personauth-com', [
        'id' => 'starter',
        'name' => 'PersonAuth Starter',
        'mode' => 'subscription',
        'interval' => 'month',
        'net_minor' => 9900,
        'currency' => 'PLN',
    ], 'info@prototypowanie.pl', 'admin');

    $extraSeed = array_merge($seed, [[
        'channel_id' => 'pay-new-wave-test',
        'org' => 'test',
        'repo' => 'pay-new-wave-test',
        'domain' => 'pay.new-wave.test',
        'parent_domain' => 'new-wave.test',
        'brand' => 'NewWave',
        'currency' => 'PLN',
        'modes' => ['payment'],
        'plans' => [['id' => 'basic', 'name' => 'Basic', 'mode' => 'payment', 'interval' => 'one_time', 'net_minor' => 4900, 'currency' => 'PLN']],
    ]]);
    $offers->ensureSeeded($extraSeed);
    $chPa = $offers->getChannel('pay-personauth-com');
    $starter = array_values(array_filter($chPa['plans'], static fn(array $p): bool => $p['id'] === 'starter'))[0] ?? null;
    $newWave = $offers->getChannel('pay-new-wave-test');
    assertOffer($starter !== null && (int)$starter['net_minor'] === 9900, 'ensureSeeded preserves admin-overridden price');
    assertOffer($newWave !== null && count($newWave['plans']) === 1, 'ensureSeeded inserts missing channels');

    // 2. Boot public + admin HTTP servers
    $bootServer = static function (int $port, string $docroot, ?string $adminEmail = null) use ($cfgFile, $dbFile, $offersDb, &$pids): void {
        $env = sprintf(
            'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_OFFERS_DB=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1',
            escapeshellarg($cfgFile),
            escapeshellarg($dbFile),
            escapeshellarg($offersDb)
        );
        if ($adminEmail !== null) {
            $env .= ' PROTOTYPOWANIE_ADMIN_TEST_EMAIL=' . escapeshellarg($adminEmail);
        }
        $pid = (int)trim((string)shell_exec("{$env} php -S 127.0.0.1:{$port} -t " . escapeshellarg($docroot) . ' >/dev/null 2>&1 & echo $!'));
        $pids[] = $pid;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            if (httpCallOffer("http://127.0.0.1:{$port}/api.php?op=healthz") === 200) {
                return;
            }
        }
        assertOffer(false, "PHP server failed to boot on port {$port}");
    };

    $bootServer($publicPort, dirname(__DIR__) . '/app/public');
    $bootServer($unauthPort, dirname(__DIR__) . '/app/admin');
    $bootServer($wrongPort, dirname(__DIR__) . '/app/admin', 'other@personauth.com');
    $bootServer($adminPort, dirname(__DIR__) . '/app/admin', 'info@prototypowanie.pl');

    // Public offers API & thin client JS check
    $listRaw = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$publicPort}/api.php?op=offers/list", 'GET', null, [], $listRaw) === 200, 'public offers/list returns 200');
    $listJson = json_decode($listRaw, true);
    assertOffer(($listJson['channels_count'] ?? 0) >= 50, 'public offers/list includes >= 50 channels');

    $chRaw = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$publicPort}/api.php?op=offers/channel&channel=pay-personauth-com", 'GET', null, [], $chRaw) === 200, 'public offers/channel returns 200');
    assertOffer(str_contains($chRaw, '"net_minor":9900'), 'public offers/channel serves overridden price');
    assertOffer(httpCallOffer("http://127.0.0.1:{$publicPort}/client/payment-form.js") === 200, 'central /client/payment-form.js served with 200');
    $lpJs = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$publicPort}/client/live-prices.js", 'GET', null, [], $lpJs) === 200 && str_contains($lpJs, 'PrototypowanieLivePrices'), 'central /client/live-prices.js served with 200');
    $emptyCentral = array_values(array_filter($listJson['channels'] ?? [], static fn(array $c): bool => empty($c['plans'])));
    assertOffer($emptyCentral === [], 'all 65 central channels have non-empty plans');

    // Security gates on admin/offers/*
    assertOffer(httpCallOffer("http://127.0.0.1:{$unauthPort}/api.php?op=admin/offers/list") === 401, 'unauth admin/offers/list -> 401');
    assertOffer(httpCallOffer("http://127.0.0.1:{$unauthPort}/api.php?op=admin/offers/upsert", 'POST', '{}') === 401, 'unauth admin/offers/upsert -> 401');
    assertOffer(httpCallOffer("http://127.0.0.1:{$wrongPort}/api.php?op=admin/offers/upsert", 'POST', '{}') === 403, 'wrong email admin/offers/upsert -> 403');

    // Session + CSRF for info@prototypowanie.pl
    $sessRaw = (string)@file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=session", false, stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true]]));
    $sess = json_decode($sessRaw, true);
    $cookie = '';
    foreach ($http_response_header as $hdr) {
        if (stripos($hdr, 'Set-Cookie:') === 0) {
            $cookie = trim(explode(';', substr($hdr, 11), 2)[0]);
        }
    }
    $csrf = (string)($sess['csrf'] ?? '');
    $hdrs = ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json'];

    assertOffer(httpCallOffer("http://127.0.0.1:{$adminPort}/api.php?op=admin/offers/upsert", 'POST', '{}', ["Cookie: {$cookie}"]) === 403, 'missing CSRF rejected with 403');

    // Update price via admin/offers/upsert -> immediately reflected in public /api.php?op=offers/channel
    $upsertCode = httpCallOffer("http://127.0.0.1:{$adminPort}/api.php?op=admin/offers/upsert", 'POST', json_encode([
        'channel_id' => 'pay-personauth-com',
        'channel' => ['saas_catalog_url' => "http://127.0.0.1:{$publicPort}/api.php?op=offers/channel&channel=pay-lockerless-com"],
        'plan' => [
            'id' => 'starter',
            'name' => 'PersonAuth Starter',
            'mode' => 'subscription',
            'interval' => 'month',
            'net_minor' => 14900,
            'currency' => 'PLN',
        ],
    ]), $hdrs);
    assertOffer($upsertCode === 200, 'admin/offers/upsert returns 200');

    $chAfterRaw = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$publicPort}/api.php?op=offers/channel&channel=pay-personauth-com", 'GET', null, [], $chAfterRaw) === 200, 'public offers/channel after upsert returns 200');
    assertOffer(str_contains($chAfterRaw, '"net_minor":14900'), 'price updated via admin immediately visible in public API');

    // Export canonical registry & audit log check
    $expRaw = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$adminPort}/api.php?op=admin/offers/export-registry", 'GET', null, ["Cookie: {$cookie}"], $expRaw) === 200, 'export-registry returns 200');
    $expData = json_decode($expRaw, true);
    assertOffer(($expData['channels_count'] ?? 0) >= 50 && strlen((string)($expData['sha256'] ?? '')) === 64, 'export-registry returns canonical snapshot');

    // Loopback sync-from-saas drift & delete plan check
    $driftRaw = '';
    assertOffer(httpCallOffer("http://127.0.0.1:{$adminPort}/api.php?op=admin/offers/sync-from-saas", 'POST', json_encode(['channel_id' => 'pay-new-wave-test', 'apply' => false]), $hdrs, $driftRaw) === 200, 'sync-from-saas returns 200');
    assertOffer(httpCallOffer("http://127.0.0.1:{$adminPort}/api.php?op=admin/offers/delete", 'POST', json_encode(['channel_id' => 'pay-new-wave-test', 'plan_id' => 'basic']), $hdrs) === 200, 'admin/offers/delete returns 200');
    $offers->ensureSeeded($extraSeed);
    $nwAfter = $offers->getChannel('pay-new-wave-test');
    assertOffer($nwAfter !== null && $nwAfter['plans'] === [], 'ensureSeeded does not re-activate admin-deactivated plans');

    echo "PASS prototypowanie/api-prototypowanie-pl OfferRegistryStore, public offers API, thin client & admin pricing tests\n";
} finally {
    foreach ($pids as $pid) {
        if ($pid > 0) {
            @exec("kill {$pid} >/dev/null 2>&1");
        }
    }
    @exec('rm -rf ' . escapeshellarg($tmp));
}
