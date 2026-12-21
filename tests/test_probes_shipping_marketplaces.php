<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/RouterConfig.php';
require_once dirname(__DIR__) . '/app/lib/GeoRouter.php';
require_once dirname(__DIR__) . '/app/lib/RouterStore.php';
require_once dirname(__DIR__) . '/app/lib/RouterCrypto.php';
require_once dirname(__DIR__) . '/app/lib/RouterCheckout.php';
require_once dirname(__DIR__) . '/app/lib/CompanyCacheStore.php';
require_once dirname(__DIR__) . '/app/lib/CompanyLookupRouter.php';
require_once dirname(__DIR__) . '/app/lib/AdminAuth.php';
require_once dirname(__DIR__) . '/app/lib/AdminConfigStore.php';
require_once dirname(__DIR__) . '/app/lib/PaymentEndpointTester.php';
require_once dirname(__DIR__) . '/app/lib/LogisticsStore.php';
require_once dirname(__DIR__) . '/app/lib/LogisticsConnector.php';

use Prototypowanie\PayRouter\AdminConfigStore;
use Prototypowanie\PayRouter\LogisticsConnector;
use Prototypowanie\PayRouter\LogisticsStore;
use Prototypowanie\PayRouter\PaymentEndpointTester;
use Prototypowanie\PayRouter\RouterConfig;
use Prototypowanie\PayRouter\RouterStore;

function assertOps(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function httpCallOps(string $url, string $method = 'GET', ?string $body = null, array $headers = [], ?string &$respBody = null): int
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

$tmp = sys_get_temp_dir() . '/prototypowanie-ops-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$pids = [];

try {
    $secret = 'ch_secret_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/api.config.php';
    $dbFile = $tmp . '/router.sqlite';
    $overrideFile = $tmp . '/routing.rules.override.json';
    $publicPort = 18991;
    $adminPort = 18992;
    $unauthPort = 18990;
    $wrongPort = 18989;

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
            'stripe' => ['secret_key' => 'sk_live_secret_9876', 'webhook_secret' => 'whsec_secret_4321'],
            'przelewy24' => ['merchant_id' => '1234', 'pos_id' => '1234', 'crc' => 'crc_secret_0000', 'api_key' => 'p24_api_secret_5555', 'sandbox' => true],
            'tpay' => ['client_id' => 'tpay_id', 'client_secret' => 'tpay_sec_1111', 'sandbox' => true],
            'payu' => ['pos_id' => '1', 'second_key' => 'sec', 'client_id' => 'cid', 'client_secret' => 'csec', 'sandbox' => true],
            'paypal' => ['client_id' => 'pp_id', 'client_secret' => 'pp_sec_2222', 'sandbox' => true],
            'bank_transfer' => ['enabled' => true, 'recipient' => 'Softreck', 'iban' => 'PL61109010140000071219812874'],
            'sandbox' => ['enabled' => true],
        ],
        'shipping_providers' => [
            'inpost' => ['enabled' => true, 'organization_id' => '777', 'api_token' => 'inpost_tok_secret_999', 'sandbox' => true],
        ],
        'marketplaces' => [
            'allegro' => ['enabled' => true, 'client_id' => 'alg_cid', 'client_secret' => 'allegro_sec_888', 'sandbox' => true],
            'ebay' => ['enabled' => true, 'client_id' => 'eb_cid', 'client_secret' => 'ebay_sec_777', 'sandbox' => true],
            'amazon' => ['enabled' => true, 'seller_id' => 'AMZ1', 'lwa_client_id' => 'lwa_id', 'lwa_client_secret' => 'amazon_lwa_sec_666', 'refresh_token' => 'Atzr|ref', 'sandbox' => true],
            'empik' => ['enabled' => true, 'base_url' => 'https://marketplace.empik.com', 'shop_id' => 'EMP1', 'api_key' => 'empik_key_555'],
        ],
    ], true) . ";\n");

    putenv("PROTOTYPOWANIE_PAY_API_CONFIG={$cfgFile}");
    putenv("PROTOTYPOWANIE_PAY_API_DB={$dbFile}");
    putenv("PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE={$overrideFile}");
    putenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1');

    $cfg = RouterConfig::load();
    $store = new RouterStore($dbFile);
    $logistics = new LogisticsStore($dbFile);

    // 1. PaymentEndpointTester unit checks: IBAN + mocked PSP probes + webhook signature tests
    assertOps(PaymentEndpointTester::validateIban('PL61 1090 1014 0000 0712 1981 2874')['valid'] === true, 'Valid Polish IBAN Mod-97 passes');
    assertOps(PaymentEndpointTester::validateIban('PL61 1090 1014 0000 0712 1981 2875')['valid'] === false, 'Invalid IBAN checksum fails');

    $bankProbe = PaymentEndpointTester::probeProvider('bank_transfer', $cfg);
    assertOps($bankProbe['ok'] === true, 'bank_transfer probe succeeds with valid IBAN');

    $stripeProbe = PaymentEndpointTester::probeProvider('stripe', $cfg, static fn(): array => ['status' => 200, 'body' => '{"available":[]}', 'error' => '']);
    assertOps($stripeProbe['ok'] === true && !str_contains(json_encode($stripeProbe), 'sk_live_secret_9876'), 'Stripe probe succeeds without leaking key');

    $p24Probe = PaymentEndpointTester::probeProvider('przelewy24', $cfg, static fn(): array => ['status' => 200, 'body' => '{"data":true}', 'error' => '']);
    assertOps($p24Probe['ok'] === true, 'P24 probe succeeds');

    $tpayProbe = PaymentEndpointTester::probeProvider('tpay', $cfg, static fn(): array => ['status' => 200, 'body' => '{"access_token":"tok"}', 'error' => '']);
    assertOps($tpayProbe['ok'] === true, 'Tpay probe succeeds');

    $payuProbe = PaymentEndpointTester::probeProvider('payu', $cfg, static fn(): array => ['status' => 200, 'body' => '{"access_token":"tok"}', 'error' => '']);
    assertOps($payuProbe['ok'] === true, 'PayU probe succeeds');

    $ppProbe = PaymentEndpointTester::probeProvider('paypal', $cfg, static fn(): array => ['status' => 200, 'body' => '{"access_token":"tok"}', 'error' => '']);
    assertOps($ppProbe['ok'] === true, 'PayPal probe succeeds');

    $whStripe = PaymentEndpointTester::runEndpointTest('webhook_verify_test', ['provider' => 'stripe'], $cfg, $store);
    $whP24 = PaymentEndpointTester::runEndpointTest('webhook_verify_test', ['provider' => 'przelewy24'], $cfg, $store);
    assertOps($whStripe['ok'] === true && $whP24['ok'] === true, 'Webhook verify tests accept valid and reject tampered payloads');

    // 2. LogisticsConnector & LogisticsStore unit tests (InPost ShipX + Allegro/eBay/Amazon/Empik sync)
    $inpostProbe = LogisticsConnector::probeCarrier('inpost', $cfg, static fn(string $m, string $u): array => [
        'status' => str_contains($u, '/v1/organizations/777') ? 200 : 404,
        'body' => '{"id":777}',
        'error' => '',
    ]);
    assertOps($inpostProbe['ok'] === true, 'InPost ShipX organization probe succeeds');

    $algSync = LogisticsConnector::syncMarketplaceOrders('allegro', $cfg, $logistics, static function (string $m, string $u): array {
        if (str_contains($u, '/auth/oauth/token')) {
            return ['status' => 200, 'body' => '{"access_token":"alg_tok"}', 'error' => ''];
        }
        return [
            'status' => 200,
            'body' => json_encode([
                'checkoutForms' => [[
                    'id' => 'alg-cf-1001',
                    'buyer' => ['login' => 'janek', 'email' => 'janek@example.pl'],
                    'delivery' => [
                        'address' => ['firstName' => 'Jan', 'lastName' => 'Kowalski', 'street' => 'ul. Polna 1', 'zipCode' => '00-001', 'city' => 'Warszawa', 'countryCode' => 'PL', 'phoneNumber' => '500600700'],
                        'pickupPoint' => ['id' => 'WAW01A'],
                        'method' => ['name' => 'Allegro Paczkomaty InPost'],
                    ],
                    'summary' => ['totalToPay' => ['amount' => '149.99', 'currency' => 'PLN']],
                    'payment' => ['type' => 'ONLINE'],
                    'lineItems' => [['offer' => ['name' => 'Moduł X'], 'quantity' => 1]],
                ]],
            ]),
            'error' => '',
        ];
    });
    assertOps($algSync['synced_count'] === 1 && $algSync['orders'][0]['pickup_point'] === 'WAW01A', 'Allegro order synced & normalized');

    $ebSync = LogisticsConnector::syncMarketplaceOrders('ebay', $cfg, $logistics, static function (string $m, string $u): array {
        if (str_contains($u, 'oauth2/token')) {
            return ['status' => 200, 'body' => '{"access_token":"eb_tok"}', 'error' => ''];
        }
        return [
            'status' => 200,
            'body' => json_encode([
                'orders' => [[
                    'orderId' => '12-34567-890',
                    'buyer' => ['username' => 'hans_de'],
                    'fulfillmentStartInstructions' => [[
                        'shippingStep' => [
                            'shippingCarrierCode' => 'DHL',
                            'shipTo' => ['fullName' => 'Hans Weber', 'email' => 'hans@de.example', 'contactAddress' => ['addressLine1' => 'Berliner Str 5', 'postalCode' => '10115', 'city' => 'Berlin', 'countryCode' => 'DE']],
                        ],
                    ]],
                    'pricingSummary' => ['total' => ['value' => '89.50', 'currency' => 'EUR']],
                    'orderPaymentStatus' => 'PAID',
                ]],
            ]),
            'error' => '',
        ];
    });
    assertOps($ebSync['synced_count'] === 1 && $ebSync['orders'][0]['shipping_country'] === 'DE', 'eBay order synced & normalized');

    $amzSync = LogisticsConnector::syncMarketplaceOrders('amazon', $cfg, $logistics, static function (string $m, string $u): array {
        if (str_contains($u, 'api.amazon.com/auth/o2/token')) {
            return ['status' => 200, 'body' => '{"access_token":"amz_tok"}', 'error' => ''];
        }
        return [
            'status' => 200,
            'body' => json_encode([
                'payload' => ['Orders' => [[
                    'AmazonOrderId' => '305-1234567-8901234',
                    'OrderTotal' => ['Amount' => '299.00', 'CurrencyCode' => 'PLN'],
                    'OrderStatus' => 'Unshipped',
                    'ShippingAddress' => ['Name' => 'Maria Nowak', 'AddressLine1' => 'Rynek 2', 'PostalCode' => '30-001', 'City' => 'Kraków', 'CountryCode' => 'PL'],
                ]]],
            ]),
            'error' => '',
        ];
    });
    assertOps($amzSync['synced_count'] === 1 && $amzSync['orders'][0]['total_minor'] === 29900, 'Amazon SP-API order synced & normalized');

    $empSync = LogisticsConnector::syncMarketplaceOrders('empik', $cfg, $logistics, static fn(): array => [
        'status' => 200,
        'body' => json_encode([
            'orders' => [[
                'order_id' => 'EMP-777',
                'total_price' => 59.0,
                'currency_iso_code' => 'PLN',
                'order_state' => 'SHIPPING',
                'customer_notification_email' => 'empik@example.pl',
                'customer' => ['firstname' => 'Ewa', 'lastname' => 'Lis', 'shipping_address' => ['street_1' => 'Długa 9', 'zip_code' => '80-001', 'city' => 'Gdańsk', 'country_iso_code' => 'PL']],
            ]],
        ]),
        'error' => '',
    ]);
    assertOps($empSync['synced_count'] === 1, 'Empik Mirakl order synced');

    $shp = $logistics->createShipment([
        'carrier' => 'inpost',
        'service_type' => 'inpost_locker_standard',
        'target_point' => 'WAW01A',
        'marketplace_order_id' => $algSync['orders'][0]['id'],
        'external_order_id' => 'alg-cf-1001',
        'recipient_name' => 'Jan Kowalski',
        'recipient_email' => 'janek@example.pl',
        'recipient_phone' => '500600700',
        'recipient_city' => 'Warszawa',
        'recipient_postal_code' => '00-001',
    ]);
    $inpostRes = LogisticsConnector::dispatchInPostShipment($shp, $cfg, static fn(): array => [
        'status' => 201,
        'body' => json_encode(['id' => 999888, 'tracking_number' => '620123456789012345678901', 'status' => 'confirmed']),
        'error' => '',
    ]);
    $updatedShp = $logistics->updateShipment($shp['id'], [
        'status' => $inpostRes['status'],
        'tracking_number' => $inpostRes['tracking_number'],
        'carrier_shipment_id' => $inpostRes['carrier_shipment_id'],
        'label_url' => $inpostRes['label_url'],
    ]);
    $linkedOrd = $logistics->linkShipmentToOrder($algSync['orders'][0]['id'], $updatedShp['id'], 'shipped');
    assertOps($updatedShp['tracking_number'] === '620123456789012345678901' && ($linkedOrd['fulfillment_status'] ?? '') === 'shipped', 'InPost dispatch updates tracking and links marketplace order');

    // 3. Boot public & admin HTTP servers to verify end-to-end tests + 401/403 security gates
    $bootServer = static function (int $port, string $docroot, ?string $adminEmail = null) use ($cfgFile, $dbFile, $overrideFile, &$pids): void {
        $env = sprintf(
            'PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE=%s PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK=1',
            escapeshellarg($cfgFile),
            escapeshellarg($dbFile),
            escapeshellarg($overrideFile)
        );
        if ($adminEmail !== null) {
            $env .= ' PROTOTYPOWANIE_ADMIN_TEST_EMAIL=' . escapeshellarg($adminEmail);
        }
        $pid = (int)trim((string)shell_exec("{$env} php -S 127.0.0.1:{$port} -t " . escapeshellarg($docroot) . ' >/dev/null 2>&1 & echo $!'));
        $pids[] = $pid;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            if (httpCallOps("http://127.0.0.1:{$port}/api.php?op=healthz") === 200) {
                return;
            }
        }
        assertOps(false, "PHP server failed to boot on port {$port}");
    };

    $bootServer($publicPort, dirname(__DIR__) . '/app/public');
    $bootServer($unauthPort, dirname(__DIR__) . '/app/admin');
    $bootServer($wrongPort, dirname(__DIR__) . '/app/admin', 'other@personauth.com');
    $bootServer($adminPort, dirname(__DIR__) . '/app/admin', 'info@prototypowanie.pl');

    // Security gates (401 unauth, 403 wrong email)
    foreach (['admin/shipments', 'admin/tests/provider', 'admin/tests/endpoint', 'admin/marketplaces/probe'] as $op) {
        $method = $op === 'admin/shipments' ? 'GET' : 'POST';
        assertOps(httpCallOps("http://127.0.0.1:{$unauthPort}/api.php?op={$op}", $method, $method === 'POST' ? '{}' : null) === 401, "unauth {$op} blocked with 401");
        assertOps(httpCallOps("http://127.0.0.1:{$wrongPort}/api.php?op={$op}", $method, $method === 'POST' ? '{}' : null) === 403, "wrong email {$op} blocked with 403");
    }

    // Authenticated session for info@prototypowanie.pl
    $sessRaw = (string)@file_get_contents("http://127.0.0.1:{$adminPort}/api.php?op=session", false, stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true]]));
    $sessData = json_decode($sessRaw, true);
    $cookie = '';
    foreach ($http_response_header as $hdr) {
        if (stripos($hdr, 'Set-Cookie:') === 0) {
            $cookie = trim(explode(';', substr($hdr, 11), 2)[0]);
        }
    }
    $csrf = (string)($sessData['csrf'] ?? '');
    $hdrs = ["Cookie: {$cookie}", 'X-Admin-Prototypowanie: 1', "X-CSRF: {$csrf}", 'Content-Type: application/json'];

    // State response contains zero raw secrets
    $stBody = '';
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/state", 'GET', null, ["Cookie: {$cookie}"], $stBody) === 200, 'admin/state returns 200');
    foreach (['sk_live_secret_9876', 'inpost_tok_secret_999', 'allegro_sec_888', 'ebay_sec_777', 'amazon_lwa_sec_666'] as $rawSec) {
        assertOps(!str_contains($stBody, $rawSec), "Raw secret {$rawSec} must never appear in admin/state");
    }

    // Live endpoint test: healthz, route, hmac_intent_checkout (produces real clickable checkout_url)
    $tRes = '';
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/tests/endpoint", 'POST', json_encode(['test_type' => 'healthz']), $hdrs, $tRes) === 200 && json_decode($tRes, true)['report']['ok'] === true, 'admin endpoint healthz test passes');
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/tests/endpoint", 'POST', json_encode(['test_type' => 'route', 'params' => ['country' => 'DE', 'mode' => 'subscription', 'vat_id' => 'DE123456789']]), $hdrs, $tRes) === 200 && json_decode($tRes, true)['report']['remote_route']['vat_bps'] === 0, 'admin endpoint route test passes');
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/tests/endpoint", 'POST', json_encode(['test_type' => 'hmac_intent_checkout', 'params' => ['country' => 'PL']]), $hdrs, $tRes) === 200, 'admin endpoint hmac_intent_checkout returns 200');
    $hmacRep = json_decode($tRes, true)['report'] ?? [];
    assertOps(($hmacRep['ok'] ?? false) === true && str_contains((string)($hmacRep['checkout_url'] ?? ''), '/checkout.php?id='), 'hmac_intent_checkout verified intents/create, intents/status & checkout_url');

    // SSRF guard: channel_probe rejects unknown channel_id
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/tests/endpoint", 'POST', json_encode(['test_type' => 'channel_probe', 'params' => ['channel_id' => 'evil-internal']]), $hdrs) === 422, 'channel_probe rejects non-registry domain');

    // Save shipping provider & marketplace credentials while preserving untouched masked secrets
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/shipping/providers", 'POST', json_encode(['shipping_providers' => ['inpost' => ['default_service' => 'inpost_courier_standard']]]), $hdrs) === 200, 'admin/shipping/providers saves');
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/marketplaces/providers", 'POST', json_encode(['marketplaces' => ['empik' => ['shop_id' => 'EMP2']]]), $hdrs) === 200, 'admin/marketplaces/providers saves');
    $reloaded = RouterConfig::load();
    assertOps($reloaded['shipping_providers']['inpost']['api_token'] === 'inpost_tok_secret_999' && $reloaded['shipping_providers']['inpost']['default_service'] === 'inpost_courier_standard', 'shipping save preserves untouched secret');
    assertOps($reloaded['marketplaces']['allegro']['client_secret'] === 'allegro_sec_888' && $reloaded['marketplaces']['empik']['shop_id'] === 'EMP2', 'marketplace save preserves untouched secrets');

    // Create shipment via HTTP & create marketplace order via HTTP
    $mpCreate = '';
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/marketplaces/orders/create", 'POST', json_encode([
        'marketplace' => 'kaufland',
        'external_order_id' => 'KFL-555',
        'buyer_name' => 'Piotr Zieliński',
        'buyer_email' => 'piotr@example.pl',
        'total_minor' => 25000,
    ]), $hdrs, $mpCreate) === 200, 'admin/marketplaces/orders/create returns 200');
    $mpId = json_decode($mpCreate, true)['order']['id'] ?? '';

    $shpCreate = '';
    assertOps(httpCallOps("http://127.0.0.1:{$adminPort}/api.php?op=admin/shipments/create", 'POST', json_encode([
        'carrier' => 'dpd',
        'marketplace_order_id' => $mpId,
        'external_order_id' => 'KFL-555',
        'recipient_name' => 'Piotr Zieliński',
        'recipient_city' => 'Poznań',
    ]), $hdrs, $shpCreate) === 200, 'admin/shipments/create returns 200');
    assertOps(str_contains($shpCreate, 'KFL-555') && str_contains($shpCreate, 'ready_for_shipment'), 'shipment links back to marketplace order');

    echo "PASS prototypowanie/api-prototypowanie-pl endpoint tests, shipments & marketplaces\n";
} finally {
    foreach ($pids as $pid) {
        if ($pid > 0) {
            @exec("kill {$pid} >/dev/null 2>&1");
        }
    }
    @exec('rm -rf ' . escapeshellarg($tmp));
}
