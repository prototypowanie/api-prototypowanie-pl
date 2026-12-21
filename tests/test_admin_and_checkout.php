<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/RouterConfig.php';
require_once dirname(__DIR__) . '/app/lib/GeoRouter.php';
require_once dirname(__DIR__) . '/app/lib/RouterStore.php';
require_once dirname(__DIR__) . '/app/lib/RouterCrypto.php';
require_once dirname(__DIR__) . '/app/lib/RouterCheckout.php';
require_once dirname(__DIR__) . '/app/lib/AdminAuth.php';
require_once dirname(__DIR__) . '/app/lib/AdminConfigStore.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\AdminConfigStore;
use Prototypowanie\PayRouter\GeoRouter;
use Prototypowanie\PayRouter\RouterCheckout;
use Prototypowanie\PayRouter\RouterConfig;
use Prototypowanie\PayRouter\RouterCrypto;
use Prototypowanie\PayRouter\RouterStore;

function assertCheck(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function httpCall(string $url, string $method = 'GET', ?string $body = null, array $headers = [], ?string &$respBody = null): int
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

function pickFreePortAdmin(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0');
    assertCheck($sock !== false, 'allocated ephemeral loopback port');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string)$name);
    return (int)end($parts);
}

$tmp = sys_get_temp_dir() . '/prototypowanie-admin-checkout-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$pids = [];

try {
    $secret = 'ch_secret_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/api.config.php';
    $dbFile = $tmp . '/router.sqlite';
    $overrideFile = $tmp . '/routing.rules.override.json';
    $publicPort = pickFreePortAdmin();
    $adminPort = pickFreePortAdmin();

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$publicPort}",
        'db_path' => $dbFile,
        'routing_rules_file' => dirname(__DIR__) . '/config/routing.rules.json',
        'routing_rules_override_file' => $overrideFile,
        'channels_registry_file' => dirname(__DIR__) . '/config/channels.registry.json',
        'allow_loopback_urls' => true,
        'channels' => [
            'pay-personauth-com' => [
                'secret' => $secret,
                'domain' => 'pay.personauth.com',
            ],
        ],
        'providers' => [
            'stripe' => ['secret_key' => 'sk_live_secret_9876', 'webhook_secret' => 'whsec_secret_4321', 'publishable_key' => 'pk_live_pub_1111'],
            'przelewy24' => ['merchant_id' => '12345', 'pos_id' => '12345', 'crc' => 'crc_secret_0000', 'api_key' => 'p24_api_secret_5555', 'sandbox' => true],
            'bank_transfer' => ['enabled' => true, 'recipient' => 'Softreck', 'bank_name' => 'mBank', 'iban' => 'PL61109010140000071219812874'],
            'sandbox' => ['enabled' => true],
        ],
    ], true) . ";\n");

    putenv("PROTOTYPOWANIE_PAY_API_CONFIG={$cfgFile}");
    putenv("PROTOTYPOWANIE_PAY_API_DB={$dbFile}");
    putenv("PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE={$overrideFile}");
    putenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1');

    $cfg = RouterConfig::load();
    $store = new RouterStore($dbFile);

    // 1. RouterCheckout unit tests: Stripe live session, P24 register, graceful fallback
    $routeStripe = GeoRouter::resolve('US', 'payment', 'USD', '', $cfg);
    $intent = $store->createIntent([
        'external_order_id' => 'ord_stripe_001',
        'mode' => 'payment',
        'plan_id' => 'starter',
        'plan_name' => 'Starter Plan',
        'amount_minor' => 10000,
        'vat_minor' => 0,
        'gross_minor' => 10000,
        'buyer_email' => 'buyer@example.com',
        'buyer_name' => 'ACME Corp',
        'buyer_address' => 'Main St 1, 10001 NYC',
        'return_url' => "http://127.0.0.1:{$publicPort}/?paid=1",
        'cancel_url' => "http://127.0.0.1:{$publicPort}/?cancelled=1",
    ], ['channel_id' => 'pay-personauth-com', 'domain' => 'pay.personauth.com'], $routeStripe, $cfg);

    $stripeSession = RouterCheckout::createCheckoutSession($intent, $routeStripe, $cfg, static function (string $url, string $body, array $headers): array {
        assertCheck(str_contains($url, 'api.stripe.com/v1/checkout/sessions'), 'calls Stripe sessions endpoint');
        return ['status' => 200, 'body' => json_encode(['id' => 'cs_test_123', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_123']), 'error' => ''];
    });
    assertCheck($stripeSession['dispatch_mode'] === 'live_psp' && str_starts_with($stripeSession['checkout_url'], 'https://checkout.stripe.com/'), 'Stripe live checkout_url generated');

    $stripeFallback = RouterCheckout::createCheckoutSession($intent, $routeStripe, $cfg, static fn(): array => ['status' => 502, 'body' => 'err', 'error' => 'timeout']);
    assertCheck($stripeFallback['dispatch_mode'] === 'hosted_checkout' && str_contains($stripeFallback['checkout_url'], '/checkout.php?id='), 'Stripe outage falls back cleanly to hosted checkout');

    $routeP24 = GeoRouter::resolve('PL', 'payment', 'PLN', '5250001009', $cfg);
    $p24Session = RouterCheckout::createCheckoutSession($intent, $routeP24, $cfg, static function (string $url): array {
        assertCheck(str_contains($url, 'przelewy24.pl/api/v1/transaction/register'), 'calls Przelewy24 register endpoint');
        return ['status' => 200, 'body' => json_encode(['data' => ['token' => 'P24_TOK_ABC']]), 'error' => ''];
    });
    assertCheck($p24Session['dispatch_mode'] === 'live_psp' && str_ends_with($p24Session['checkout_url'], '/trnRequest/P24_TOK_ABC'), 'P24 checkout_url generated');

    // 2. HTTP test on api.prototypowanie.pl public server: intents/create returns checkout_url & /checkout.php renders
    $pubPid = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile),
        escapeshellarg($dbFile),
        escapeshellarg($overrideFile),
        $publicPort,
        escapeshellarg(dirname(__DIR__) . '/app/public')
    )));
    $pids[] = $pubPid;

    $pubReady = false;
    for ($i = 0; $i < 30; $i++) {
        usleep(100000);
        if (httpCall("http://127.0.0.1:{$publicPort}/api.php?op=healthz") === 200) {
            $pubReady = true;
            break;
        }
    }
    assertCheck($pubReady, 'public API PHP server booted');

    $reqBody = json_encode([
        'external_order_id' => 'pay_pa_101',
        'mode' => 'payment',
        'plan_id' => 'pro',
        'plan_name' => 'PersonAuth Pro',
        'amount_minor' => 10000,
        'vat_minor' => 2300,
        'gross_minor' => 12300,
        'buyer_email' => 'ceo@firma.pl',
        'buyer_country' => 'PL',
        'currency' => 'PLN',
        'buyer_name' => 'Firma Test Sp. z o.o.',
        'buyer_street' => 'ul. Prosta 10',
        'buyer_postal_code' => '00-001',
        'buyer_city' => 'Warszawa',
        'return_url' => "http://127.0.0.1:{$publicPort}/?paid=1",
    ]);
    $ts = (string)time();
    $sig = RouterCrypto::sign($ts, (string)$reqBody, $secret);
    $createRespRaw = '';
    $createCode = httpCall(
        "http://127.0.0.1:{$publicPort}/api.php?op=intents/create",
        'POST',
        (string)$reqBody,
        ['Content-Type: application/json', 'X-Channel-Id: pay-personauth-com', "X-Router-Timestamp: {$ts}", "X-Router-Signature: {$sig}"],
        $createRespRaw
    );
    $createData = json_decode($createRespRaw, true);
    assertCheck($createCode === 200 && !empty($createData['checkout_url']) && $createData['checkout_url'] === ($createData['intent']['checkout_url'] ?? ''), 'intents/create returns checkout_url');

    $checkoutHtml = '';
    $checkoutCode = httpCall((string)$createData['checkout_url'], 'GET', null, [], $checkoutHtml);
    assertCheck($checkoutCode === 200 && str_contains($checkoutHtml, 'PersonAuth Pro') && str_contains($checkoutHtml, 'PL61109010140000071219812874'), 'hosted /checkout.php renders plan & IBAN');

    $badCheckoutCode = httpCall("http://127.0.0.1:{$publicPort}/checkout.php?id=" . rawurlencode((string)$createData['intent']['id']) . '&t=' . str_repeat('0', 64));
    assertCheck($badCheckoutCode === 403, 'tampered /checkout.php HMAC token returns 403');
    assertCheck(httpCall("http://127.0.0.1:{$publicPort}/checkout.php?id=rpay_" . str_repeat('a', 24) . '&t=' . str_repeat('0', 64)) === 404, 'unknown intent on /checkout.php returns 404');

    // 3. Admin auth enforcement: 401 unauth, 403 wrong email, 200 ONLY info@prototypowanie.pl
    $unauthAdminPort = $adminPort;
    $unauthPid = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile),
        escapeshellarg($dbFile),
        escapeshellarg($overrideFile),
        $unauthAdminPort,
        escapeshellarg(dirname(__DIR__) . '/app/admin')
    )));
    $pids[] = $unauthPid;
    for ($i = 0; $i < 30; $i++) {
        usleep(100000);
        if (httpCall("http://127.0.0.1:{$unauthAdminPort}/api.php?op=healthz") === 200) {
            break;
        }
    }
    assertCheck(httpCall("http://127.0.0.1:{$unauthAdminPort}/") === 401, 'unauthenticated admin.prototypowanie.pl/ returns 401');
    assertCheck(httpCall("http://127.0.0.1:{$unauthAdminPort}/api.php?op=admin/state") === 401, 'unauthenticated admin/state returns 401');
    assertCheck(httpCall("http://127.0.0.1:{$unauthAdminPort}/api.php?op=admin/providers", 'POST', '{}') === 401, 'unauthenticated admin/providers returns 401');

    // Wrong PersonAuth email -> 403
    $wrongPort = pickFreePortAdmin();
    $wrongPid = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1 PROTOTYPOWANIE_ADMIN_TEST_EMAIL=intruder@personauth.com php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile),
        escapeshellarg($dbFile),
        escapeshellarg($overrideFile),
        $wrongPort,
        escapeshellarg(dirname(__DIR__) . '/app/admin')
    )));
    $pids[] = $wrongPid;
    for ($i = 0; $i < 30; $i++) {
        usleep(100000);
        if (httpCall("http://127.0.0.1:{$wrongPort}/api.php?op=healthz") === 200) {
            break;
        }
    }
    assertCheck(httpCall("http://127.0.0.1:{$wrongPort}/") === 403, 'wrong PersonAuth email rejected with 403 on /');
    assertCheck(httpCall("http://127.0.0.1:{$wrongPort}/api.php?op=admin/state") === 403, 'wrong PersonAuth email rejected with 403 on admin/state');

    // Allowed email info@prototypowanie.pl -> 200 + masked secrets + CSRF enforcement + live mutations
    $okPort = pickFreePortAdmin();
    $okPid = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1 PROTOTYPOWANIE_ADMIN_TEST_EMAIL=info@prototypowanie.pl php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($cfgFile),
        escapeshellarg($dbFile),
        escapeshellarg($overrideFile),
        $okPort,
        escapeshellarg(dirname(__DIR__) . '/app/admin')
    )));
    $pids[] = $okPid;
    for ($i = 0; $i < 30; $i++) {
        usleep(100000);
        if (httpCall("http://127.0.0.1:{$okPort}/api.php?op=healthz") === 200) {
            break;
        }
    }
    $okDash = '';
    assertCheck(httpCall("http://127.0.0.1:{$okPort}/", 'GET', null, [], $okDash) === 200 && str_contains($okDash, 'info@prototypowanie.pl'), 'info@prototypowanie.pl gets 200 admin dashboard');

    // Extract session cookie & CSRF from /api.php?op=session
    $sessHdrCtx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true]]);
    $sessRaw = (string)@file_get_contents("http://127.0.0.1:{$okPort}/api.php?op=session", false, $sessHdrCtx);
    $sessData = json_decode($sessRaw, true);
    $cookie = '';
    foreach ($http_response_header as $hdr) {
        if (stripos($hdr, 'Set-Cookie:') === 0) {
            $pair = trim(explode(';', substr($hdr, 11), 2)[0]);
            $cookie = $pair;
        }
    }
    $csrf = (string)($sessData['csrf'] ?? '');
    assertCheck($cookie !== '' && $csrf !== '' && ($sessData['authorized'] ?? false) === true, 'session reports authorized=true and issues CSRF + cookie');

    $stateRaw = '';
    $stateCode = httpCall("http://127.0.0.1:{$okPort}/api.php?op=admin/state", 'GET', null, ["Cookie: {$cookie}"], $stateRaw);
    assertCheck($stateCode === 200 && !str_contains($stateRaw, 'sk_live_secret_9876') && str_contains($stateRaw, '9876'), 'admin/state masks raw secret keys');

    // Missing CSRF -> 403
    assertCheck(httpCall("http://127.0.0.1:{$okPort}/api.php?op=admin/providers", 'POST', '{}', ["Cookie: {$cookie}", 'Content-Type: application/json']) === 403, 'missing CSRF rejected with 403');

    // Atomic provider save preserves existing Stripe secrets while updating publishable_key + Tpay credentials
    $saveProvRaw = '';
    $saveProvCode = httpCall(
        "http://127.0.0.1:{$okPort}/api.php?op=admin/providers",
        'POST',
        json_encode([
            'providers' => [
                'stripe' => ['publishable_key' => 'pk_live_updated_2222'],
                'tpay' => ['client_id' => 'tpay_cli_1', 'client_secret' => 'tpay_sec_9999', 'sandbox' => true],
            ],
        ]),
        ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json'],
        $saveProvRaw
    );
    assertCheck($saveProvCode === 200, 'admin/providers save returns 200');
    $reloaded = RouterConfig::load();
    assertCheck(
        $reloaded['providers']['stripe']['secret_key'] === 'sk_live_secret_9876'
        && $reloaded['providers']['stripe']['publishable_key'] === 'pk_live_updated_2222'
        && $reloaded['providers']['tpay']['client_id'] === 'tpay_cli_1'
        && $reloaded['providers']['tpay']['client_secret'] === 'tpay_sec_9999',
        'atomic saveProviders preserves existing blank secret and persists updates'
    );
    assertCheck(count(glob($cfgFile . '.bak-*') ?: []) >= 1, 'atomic saveProviders created timestamped backup');

    // Routing priority override + reset
    $saveRouteRaw = '';
    $saveRouteCode = httpCall(
        "http://127.0.0.1:{$okPort}/api.php?op=admin/routing",
        'POST',
        json_encode([
            'regions' => [
                [
                    'id' => 'PL',
                    'default_currency' => 'PLN',
                    'provider_order' => [
                        'payment' => ['tpay', 'przelewy24', 'stripe', 'payu', 'bank_transfer', 'sandbox'],
                        'subscription' => ['stripe', 'przelewy24', 'tpay', 'payu', 'bank_transfer', 'sandbox'],
                    ],
                ],
            ],
        ]),
        ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json'],
        $saveRouteRaw
    );
    assertCheck($saveRouteCode === 200 && is_file($overrideFile), 'admin/routing writes override JSON');
    $afterRoute = GeoRouter::resolve('PL', 'payment', 'PLN', '', $reloaded);
    assertCheck($afterRoute['selected_provider'] === 'tpay', 'GeoRouter uses updated PL provider priority (tpay first)');

    assertCheck(
        httpCall("http://127.0.0.1:{$okPort}/api.php?op=admin/routing/reset", 'POST', '{}', ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json']) === 200
        && !is_file($overrideFile),
        'admin/routing/reset removes override file'
    );

    // Admin mark-paid on the open routed intent
    $markPaidRaw = '';
    $markPaidCode = httpCall(
        "http://127.0.0.1:{$okPort}/api.php?op=admin/intents/mark-paid",
        'POST',
        json_encode(['intent_id' => $createData['intent']['id'], 'provider' => 'bank_transfer', 'provider_reference' => 'BANK-PL-77']),
        ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json'],
        $markPaidRaw
    );
    $markPaidData = json_decode($markPaidRaw, true);
    assertCheck($markPaidCode === 200 && ($markPaidData['intent']['status'] ?? '') === 'paid', 'admin/intents/mark-paid settles open intent');

    echo "PASS prototypowanie/api-prototypowanie-pl admin.prototypowanie.pl auth, config, geo-routing & checkout tests\n";
} finally {
    foreach ($pids as $pid) {
        if ($pid > 0) {
            @exec("kill {$pid} >/dev/null 2>&1");
        }
    }
    @exec('rm -rf ' . escapeshellarg($tmp));
}
