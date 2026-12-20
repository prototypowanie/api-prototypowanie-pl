<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/RouterConfig.php';
require_once dirname(__DIR__) . '/app/lib/GeoRouter.php';
require_once dirname(__DIR__) . '/app/lib/RouterStore.php';
require_once dirname(__DIR__) . '/app/lib/RouterCrypto.php';

use Prototypowanie\PayRouter\GeoRouter;
use Prototypowanie\PayRouter\RouterConfig;
use Prototypowanie\PayRouter\RouterCrypto;
use Prototypowanie\PayRouter\RouterStore;

function assertRouter(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$tmp = sys_get_temp_dir() . '/prototypowanie-router-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    $secret = 'router_ch_secret_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/api.config.php';
    $dbFile = $tmp . '/router.sqlite';

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => 'http://127.0.0.1:18997',
        'db_path' => $dbFile,
        'routing_rules_file' => dirname(__DIR__) . '/config/routing.rules.json',
        'channels_registry_file' => dirname(__DIR__) . '/config/channels.registry.json',
        'allow_loopback_urls' => true,
        'channels' => [
            'pay-onitok-com' => [
                'secret' => $secret,
                'domain' => 'pay.onitok.com',
                'webhook_url' => 'http://127.0.0.1:18998/api.php?op=router/webhook',
            ],
        ],
        'providers' => [
            'przelewy24' => ['merchant_id' => '100', 'pos_id' => '100', 'crc' => 'crc123', 'api_key' => 'api123', 'sandbox' => true],
            'stripe' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_test_123'],
            'bank_transfer' => ['enabled' => true],
            'sandbox' => ['enabled' => true],
        ],
    ], true) . ";\n");

    putenv("PROTOTYPOWANIE_PAY_API_CONFIG={$cfgFile}");
    putenv("PROTOTYPOWANIE_PAY_API_DB={$dbFile}");
    $cfg = RouterConfig::load();

    // 1. Geo-routing rules verification across PL / EU / GLOBAL
    $pl = GeoRouter::resolve('PL', 'payment', 'PLN', '5250001009', $cfg);
    assertRouter($pl['region'] === 'PL' && $pl['vat_bps'] === 2300 && $pl['selected_provider'] === 'przelewy24', 'PL routes to przelewy24 with 23% VAT');

    $plSub = GeoRouter::resolve('PL', 'subscription', 'PLN', '', $cfg);
    assertRouter($plSub['selected_provider'] === 'stripe', 'PL subscription prefers stripe when configured');

    $de = GeoRouter::resolve('DE', 'subscription', 'EUR', 'DE123456789', $cfg);
    assertRouter($de['region'] === 'EU' && $de['vat_bps'] === 0 && $de['selected_provider'] === 'stripe', 'DE with VAT-UE routes to EU 0% Reverse Charge + stripe');

    $us = GeoRouter::resolve('US', 'payment', 'USD', '', $cfg);
    assertRouter($us['region'] === 'GLOBAL' && $us['vat_bps'] === 0 && $us['selected_provider'] === 'stripe', 'US routes to GLOBAL 0% export + stripe');

    // 2. Store subscription intent + idempotency + cancellation
    $store = new RouterStore($dbFile);
    $intent = $store->createIntent([
        'external_order_id' => 'sub_ord_001',
        'mode' => 'subscription',
        'billing_interval' => 'month',
        'plan_id' => 'pro-tier',
        'plan_name' => 'OQLLM Pro Tier',
        'amount_minor' => 19900,
        'vat_minor' => 4577,
        'gross_minor' => 24477,
        'buyer_email' => 'dev@firma.pl',
        'buyer_vat_id' => '5250001009',
    ], ['channel_id' => 'pay-onitok-com', 'domain' => 'pay.onitok.com'], $plSub);
    $dup = $store->createIntent([
        'external_order_id' => 'sub_ord_001',
        'mode' => 'subscription',
        'billing_interval' => 'month',
        'plan_id' => 'pro-tier',
        'plan_name' => 'OQLLM Pro Tier',
        'amount_minor' => 19900,
        'vat_minor' => 4577,
        'gross_minor' => 24477,
        'buyer_email' => 'dev@firma.pl',
    ], ['channel_id' => 'pay-onitok-com', 'domain' => 'pay.onitok.com'], $plSub);
    assertRouter($intent['id'] === $dup['id'], 'idempotent router intent creation');

    $cancelled = $store->cancelSubscription('pay-onitok-com', $intent['id']);
    assertRouter($cancelled['status'] === 'cancelled' && (int)$cancelled['cancel_at_period_end'] === 1, 'subscription cancelled cleanly');

    // 3. Built-in HTTP smoke test (healthz, channels, route, HMAC intents/create, tamper 403)
    $port = 18997;
    $pid = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile), escapeshellarg($dbFile), $port, escapeshellarg(dirname(__DIR__) . '/app/public')
    )));
    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $h = @file_get_contents("http://127.0.0.1:{$port}/api.php?op=healthz");
            if (is_string($h) && str_contains($h, 'api-prototypowanie-pl')) {
                $ready = true;
                break;
            }
        }
        assertRouter($ready, 'router HTTP server started');

        $chRaw = @file_get_contents("http://127.0.0.1:{$port}/api.php?op=channels");
        $chData = is_string($chRaw) ? json_decode($chRaw, true) : null;
        assertRouter(is_array($chData) && count($chData['channels'] ?? []) >= 11, 'channels registry serves 11 channels');

        $body = json_encode([
            'external_order_id' => 'http_ord_002',
            'mode' => 'payment',
            'plan_id' => 'local-box',
            'plan_name' => 'Onitok Local Box',
            'amount_minor' => 890000,
            'vat_minor' => 204700,
            'gross_minor' => 1094700,
            'buyer_email' => 'ceo@firma.pl',
            'buyer_country' => 'PL',
            'currency' => 'PLN',
        ]);
        $ts = (string)time();
        $sig = RouterCrypto::sign($ts, $body, $secret);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nX-Channel-Id: pay-onitok-com\r\nX-Router-Timestamp: {$ts}\r\nX-Router-Signature: {$sig}\r\n",
                'content' => $body,
            ],
        ]);
        $r = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=intents/create", false, $ctx), true);
        assertRouter(($r['ok'] ?? false) === true && ($r['route']['region'] ?? '') === 'PL', 'HTTP intents/create succeeded');

        $badCtx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\nX-Channel-Id: pay-onitok-com\r\nX-Router-Timestamp: {$ts}\r\nX-Router-Signature: badsig\r\n",
                'content' => $body,
            ],
        ]);
        @file_get_contents("http://127.0.0.1:{$port}/api.php?op=intents/create", false, $badCtx);
        assertRouter(str_contains($http_response_header[0] ?? '', '403'), 'Tampered HMAC rejected with 403');
    } finally {
        if ($pid > 0) {
            shell_exec("kill {$pid} 2>/dev/null || true");
        }
    }

    echo "PASS api-prototypowanie-pl geo-router, subscriptions, HMAC intents, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
