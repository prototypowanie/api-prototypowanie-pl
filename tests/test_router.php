<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/RouterConfig.php';
require_once dirname(__DIR__) . '/app/lib/GeoRouter.php';
require_once dirname(__DIR__) . '/app/lib/RouterStore.php';
require_once dirname(__DIR__) . '/app/lib/RouterCrypto.php';
require_once dirname(__DIR__) . '/app/lib/CompanyCacheStore.php';
require_once dirname(__DIR__) . '/app/lib/CompanyLookupRouter.php';
require_once dirname(__DIR__) . '/app/lib/OfferRegistryStore.php';
require_once dirname(__DIR__) . '/app/lib/AdminAuth.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\CompanyCacheStore;
use Prototypowanie\PayRouter\CompanyLookupRouter;
use Prototypowanie\PayRouter\GeoRouter;
use Prototypowanie\PayRouter\OfferRegistryStore;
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
    $adminToken = 'admin_tok_' . bin2hex(random_bytes(8));
    $cfgFile = $tmp . '/api.config.php';
    $dbFile = $tmp . '/router.sqlite';
    $offersDbFile = $tmp . '/offers.sqlite';

    file_put_contents($cfgFile, "<?php\nreturn " . var_export([
        'base_url' => 'http://127.0.0.1:18997',
        'admin_token' => $adminToken,
        'admin_allowed_emails' => ['info@prototypowanie.pl'],
        'db_path' => $dbFile,
        'offers_db_path' => $offersDbFile,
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
        assertRouter(is_array($chData) && count($chData['channels'] ?? []) >= 35, 'channels registry serves >= 35 channels');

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

        // 4. Multi-source NIP/VAT-UE router & SQLite WAL cache tests
        $companyDb = $tmp . '/company-cache.sqlite';
        $cfg['company_db_path'] = $companyDb;
        $cache = new CompanyCacheStore($companyDb);
        $t0 = 1766270000;

        // 4a. Cache hit on 2nd lookup (fetcher invoked once)
        $mfCalls = 0;
        $mfFetcher = function (string $method, string $url) use (&$mfCalls): array {
            $mfCalls++;
            return [
                'status' => 200,
                'body' => json_encode([
                    'result' => [
                        'subject' => [
                            'name' => 'MINISTERSTWO FINANSÓW',
                            'nip' => '5260250274',
                            'statusVat' => 'Czynny',
                            'regon' => '000002217',
                            'krs' => '',
                            'residenceAddress' => 'ŚWIĘTOKRZYSKA 12, 00-916 WARSZAWA',
                        ],
                    ],
                ]),
                'error' => '',
            ];
        };
        $c1 = CompanyLookupRouter::lookup('5260250274', 'PL', $cfg, $cache, false, $mfFetcher, $t0);
        $c2 = CompanyLookupRouter::lookup('PL 526-025-02-74', 'PL', $cfg, $cache, false, $mfFetcher, $t0 + 60);
        assertRouter($mfCalls === 1 && $c1['cache']['hit'] === false && $c2['cache']['hit'] === true, 'Central cache HIT avoids duplicate upstream fetch');
        $cStats = $cache->cacheStats($t0 + 60);
        assertRouter(
            $cStats['entries_total'] >= 1
            && $cStats['positive_entries'] >= 1
            && $cStats['total_cache_hits'] >= 1
            && is_string($cStats['last_lookup_at']),
            'CompanyCacheStore::cacheStats tracks aggregate counts & hits without PII'
        );

        // 4b. Daily quota reached -> routes to eu_vies without calling MF
        $qCfg = $cfg;
        $qCfg['company_providers']['mf_wykaz']['daily_limit'] = 1;
        $seenUrls = [];
        $quotaFetcher = function (string $method, string $url) use (&$seenUrls): array {
            $seenUrls[] = $url;
            return [
                'status' => 200,
                'body' => json_encode(['isValid' => true, 'name' => 'VIES SP. Z O.O.', 'address' => 'UL. TESTOWA 2, WARSZAWA']),
                'error' => '',
            ];
        };
        $cQuota = CompanyLookupRouter::lookup('5261040828', 'PL', $qCfg, $cache, false, $quotaFetcher, $t0 + 65);
        assertRouter(count($seenUrls) === 1 && str_contains($seenUrls[0], 'ec.europa.eu') && $cQuota['source'] === 'eu-vies', 'MF daily quota routes PL lookup to EU VIES');

        // 4c. MF 429 WL-191 opens circuit immediately and fails over to EU VIES
        $freshCache = new CompanyCacheStore($tmp . '/company-cache-wl191.sqlite');
        $wlFetcher = function (string $method, string $url): array {
            if (str_contains($url, 'wykazpodatnikowvat.mf.gov.pl')) {
                return ['status' => 429, 'body' => json_encode(['code' => 'WL-191', 'message' => 'Przekroczony limit']), 'error' => ''];
            }
            return [
                'status' => 200,
                'body' => json_encode(['isValid' => true, 'name' => 'VIES FALLBACK', 'address' => 'KRAKÓW']),
                'error' => '',
            ];
        };
        $wlRes = CompanyLookupRouter::lookup('5260250274', 'PL', $cfg, $freshCache, false, $wlFetcher, $t0);
        assertRouter($wlRes['source'] === 'eu-vies', 'MF 429/WL-191 triggers failover to VIES');
        $mfGate = $freshCache->canQueryProvider('mf_wykaz', $t0 + 5, 90);
        assertRouter($mfGate['allowed'] === false && $mfGate['reason'] === 'circuit_open', 'MF WL-191 opens circuit breaker');

        // 4d. GUS BIR1 SOAP/MTOM & CEIDG v3 adapters
        $birCache = new CompanyCacheStore($tmp . '/company-cache-bir.sqlite');
        $birCfg = $cfg;
        $birCfg['company_providers']['mf_wykaz']['enabled'] = false;
        $birCfg['company_providers']['gus_bir1'] = ['enabled' => true, 'api_key' => 'test_gus_key', 'endpoint' => 'https://bir.test/svc'];
        $birFetcher = function (string $method, string $url, array $headers, ?string $reqBody): array {
            $b = (string)$reqBody;
            if (str_contains($b, 'Zaloguj')) {
                return ['status' => 200, 'body' => "--uuid:1\r\n<s:Envelope><s:Body><ZalogujResponse><ZalogujResult>SID123</ZalogujResult></ZalogujResponse></s:Body></s:Envelope>\r\n--uuid:1--", 'error' => ''];
            }
            if (str_contains($b, 'DaneSzukajPodmioty')) {
                return ['status' => 200, 'body' => '<s:Envelope><s:Body><DaneSzukajPodmiotyResponse><DaneSzukajPodmiotyResult>&lt;root&gt;&lt;dane&gt;&lt;Regon&gt;012345678&lt;/Regon&gt;&lt;Nazwa&gt;LAB OQLOS SP. Z O.O.&lt;/Nazwa&gt;&lt;Ulica&gt;UL. POMIAROWA&lt;/Ulica&gt;&lt;NrNieruchomosci&gt;5&lt;/NrNieruchomosci&gt;&lt;NrLokalu&gt;2&lt;/NrLokalu&gt;&lt;KodPocztowy&gt;80-001&lt;/KodPocztowy&gt;&lt;Miejscowosc&gt;GDAŃSK&lt;/Miejscowosc&gt;&lt;Typ&gt;P&lt;/Typ&gt;&lt;/dane&gt;&lt;/root&gt;</DaneSzukajPodmiotyResult></DaneSzukajPodmiotyResponse></s:Body></s:Envelope>', 'error' => ''];
            }
            return ['status' => 200, 'body' => '<s:Envelope><s:Body><WylogujResponse/></s:Body></s:Envelope>', 'error' => ''];
        };
        $birRes = CompanyLookupRouter::lookup('5260250274', 'PL', $birCfg, $birCache, false, $birFetcher, $t0);
        assertRouter($birRes['source'] === 'gus-bir1' && $birRes['name'] === 'LAB OQLOS SP. Z O.O.' && str_contains($birRes['address'], 'GDAŃSK'), 'GUS BIR1 SOAP/MTOM parsed cleanly');

        $ceidgCache = new CompanyCacheStore($tmp . '/company-cache-ceidg.sqlite');
        $ceidgCfg = $cfg;
        $ceidgCfg['company_providers']['mf_wykaz']['enabled'] = false;
        $ceidgCfg['company_providers']['ceidg_v3'] = ['enabled' => true, 'token' => 'tok_abc', 'base_url' => 'https://ceidg.test/v3/firmy'];
        $ceidgFetcher = function (string $method, string $url, array $headers): array {
            assertRouter(in_array('Authorization: Bearer tok_abc', $headers, true), 'CEIDG v3 sends Bearer token');
            return ['status' => 200, 'body' => json_encode(['firmy' => [['nazwa' => 'JAN KOWALSKI OQL', 'status' => 'AKTYWNY', 'adresDzialalnosci' => ['ulica' => 'LEŚNA', 'budynek' => '10', 'kod' => '00-001', 'miasto' => 'WARSZAWA']]]]), 'error' => ''];
        };
        $ceidgRes = CompanyLookupRouter::lookup('5260250274', 'PL', $ceidgCfg, $ceidgCache, false, $ceidgFetcher, $t0);
        assertRouter($ceidgRes['source'] === 'ceidg-v3' && $ceidgRes['name'] === 'JAN KOWALSKI OQL', 'CEIDG v3 parsed cleanly');

        // 4e. Per-country EU VIES circuit breaker + stale-if-error + negative cache
        $viesCache = new CompanyCacheStore($tmp . '/company-cache-vies.sqlite');
        $failVies = fn (string $m, string $u): array => ['status' => 0, 'body' => '', 'error' => 'timeout'];
        for ($k = 0; $k < 3; $k++) {
            $threw = false;
            try {
                CompanyLookupRouter::lookup('DE129274202', 'DE', $cfg, $viesCache, false, $failVies, $t0 + $k);
            } catch (\RuntimeException) {
                $threw = true;
            }
            assertRouter($threw, 'VIES DE failure throws 502');
        }
        assertRouter($viesCache->canQueryProvider('eu_vies:DE', $t0 + 10)['allowed'] === false, 'eu_vies:DE circuit opens after 3 errors');
        assertRouter($viesCache->canQueryProvider('eu_vies:FR', $t0 + 10)['allowed'] === true, 'eu_vies:FR stays isolated and allowed');

        $viesCache->putPositive('PL:5260250274', ['found' => true, 'valid' => true, 'source' => 'mf-wykaz-vat', 'country' => 'PL', 'nip' => '5260250274', 'vat_id' => 'PL5260250274', 'name' => 'STALE CO', 'address' => 'WAW'], $t0 - 100000, 60, 2592000);
        $staleRes = CompanyLookupRouter::lookup('5260250274', 'PL', $cfg, $viesCache, false, $failVies, $t0);
        assertRouter($staleRes['cache']['hit'] === true && $staleRes['cache']['stale'] === true && $staleRes['name'] === 'STALE CO', 'stale-if-error returns cached company on upstream outage');

        $negNotFound = fn (string $m, string $u): array => str_contains($u, 'mf.gov.pl')
            ? ['status' => 200, 'body' => json_encode(['result' => ['subject' => null]]), 'error' => '']
            : ['status' => 200, 'body' => json_encode(['isValid' => false]), 'error' => ''];
        $negCaught = 0;
        for ($k = 0; $k < 2; $k++) {
            try {
                CompanyLookupRouter::lookup('5252445767', 'PL', $cfg, $birCache, false, $negNotFound, $t0 + $k);
            } catch (\RuntimeException $e) {
                if ($e->getCode() === 404) $negCaught++;
            }
        }
        assertRouter($negCaught === 2, 'Negative cache preserves 404 without repeated upstream error');

        // 4f. HTTP /api.php?op=company/providers (including cache_stats telemetry) and signed /api.php?op=company/lookup validation + tamper rejection
        $provHttp = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=company/providers"), true);
        $stats = $provHttp['cache_stats'] ?? null;
        assertRouter(
            ($provHttp['ok'] ?? false) === true
            && count($provHttp['providers'] ?? []) >= 5
            && is_array($stats)
            && array_key_exists('entries_total', $stats)
            && array_key_exists('positive_entries', $stats)
            && array_key_exists('negative_entries', $stats)
            && array_key_exists('fresh_entries', $stats)
            && array_key_exists('stale_entries', $stats)
            && array_key_exists('total_cache_hits', $stats)
            && array_key_exists('last_lookup_at', $stats)
            && !isset($stats['nip'], $stats['vat_id'], $stats['name'], $stats['address']),
            'HTTP company/providers exposes aggregate cache_stats without taxpayer PII'
        );

        $coBody = json_encode(['nip' => '1234567890', 'country' => 'PL']);
        $coTs = (string)time();
        $coSig = RouterCrypto::sign($coTs, $coBody, $secret);
        $coCtx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\nX-Channel-Id: pay-onitok-com\r\nX-Router-Timestamp: {$coTs}\r\nX-Router-Signature: {$coSig}\r\n",
                'content' => $coBody,
            ],
        ]);
        @file_get_contents("http://127.0.0.1:{$port}/api.php?op=company/lookup", false, $coCtx);
        assertRouter(str_contains($http_response_header[0] ?? '', '422'), 'HTTP company/lookup validates PL NIP checksum (422)');

        // 5. Offline PSP webhook & adapter contract tests (Stripe, Przelewy24, unconfigured live fallback)
        $whSecret = 'whsec_test_123';
        $whBody = '{"id":"evt_test_1","livemode":false}';
        $whTs = (string)time();
        $whSig = 't=' . $whTs . ',v1=' . RouterCrypto::sign($whTs, $whBody, $whSecret);
        assertRouter(RouterCrypto::verifyStripeSignature($whBody, $whSig, $whSecret), 'Valid Stripe signature verifies');
        assertRouter(!RouterCrypto::verifyStripeSignature($whBody . 'x', $whSig, $whSecret), 'Tampered Stripe body fails verification');
        $oldTs = (string)(time() - 900);
        $expiredSig = 't=' . $oldTs . ',v1=' . RouterCrypto::sign($oldTs, $whBody, $whSecret);
        assertRouter(!RouterCrypto::verifyStripeSignature($whBody, $expiredSig, $whSecret), 'Expired Stripe signature fails verification');

        $p24Crc = 'crc123';
        $p24Payload = [
            'merchantId' => 100,
            'posId' => 100,
            'sessionId' => 'sess_001',
            'amount' => 19900,
            'originAmount' => 19900,
            'currency' => 'PLN',
            'orderId' => 55501,
            'methodId' => 25,
            'statement' => 'p24-55501',
        ];
        $p24SignJson = json_encode($p24Payload + ['crc' => $p24Crc], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $p24Payload['sign'] = hash('sha384', (string)$p24SignJson);
        assertRouter(RouterCrypto::verifyP24Signature($p24Payload, $p24Crc), 'Valid Przelewy24 SHA-384 signature verifies');
        $badP24 = $p24Payload;
        $badP24['amount'] = 1;
        assertRouter(!RouterCrypto::verifyP24Signature($badP24, $p24Crc), 'Tampered Przelewy24 payload fails verification');

        $noLiveCfg = $cfg;
        $noLiveCfg['providers'] = ['bank_transfer' => ['enabled' => true], 'sandbox' => ['enabled' => true]];
        $noLiveRoute = GeoRouter::resolve('PL', 'payment', 'PLN', '', $noLiveCfg);
        assertRouter($noLiveRoute['live_psp_available'] === false && $noLiveRoute['selected_provider'] === 'bank_transfer', 'Unconfigured live PSP falls back cleanly to bank_transfer');

        // 6. Central Offer Registry + SaaS price sync + Thin Client JS delivery
        $offersRaw = @file_get_contents("http://127.0.0.1:{$port}/api.php?op=offers/list");
        $offersData = is_string($offersRaw) ? json_decode($offersRaw, true) : null;
        assertRouter(is_array($offersData) && ($offersData['ok'] ?? false) === true && ($offersData['channels_count'] ?? 0) >= 20, 'GET /api.php?op=offers/list returns seeded channels');

        $onitokOffer = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=offers/channel&channel=pay-onitok-com"), true);
        assertRouter(($onitokOffer['ok'] ?? false) === true && count($onitokOffer['channel']['plans'] ?? []) >= 4, 'GET /api.php?op=offers/channel returns pay-onitok-com plans');

        $thinJs = @file_get_contents("http://127.0.0.1:{$port}/client/payment-form.js");
        assertRouter(is_string($thinJs) && str_contains($thinJs, 'PrototypowaniePaymentForm'), 'Thin client payment-form.js served over HTTP');

        // Reject unauthenticated admin/offers/upsert with 403
        $ctxNoAdmin = stream_context_create([
            'http' => [
                'method' => 'POST',
                'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\n",
                'content' => json_encode(['channel_id' => 'pay-onitok-com', 'plan' => ['id' => 'start', 'name' => 'Test', 'net_minor' => 500000]]),
            ],
        ]);
        @file_get_contents("http://127.0.0.1:{$port}/api.php?op=admin/offers/upsert", false, $ctxNoAdmin);
        assertRouter(str_contains($http_response_header[0] ?? '', '403'), 'admin/offers/upsert rejects missing X-Admin-Token (403)');

        // Authenticated upsert + SaaS drift sync against loopback mock SaaS catalog
        $mockSaasPort = 18996;
        $mockSaasScript = $tmp . '/mock_saas_catalog.php';
        file_put_contents($mockSaasScript, <<<'PHP'
<?php
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'packages' => [
        ['id' => 'start', 'name' => 'Onitok Start (SaaS Live)', 'net_minor' => 510000, 'currency' => 'PLN', 'mode' => 'payment', 'interval' => 'one_time'],
    ],
]);
PHP);
        $pidSaas = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!', $mockSaasPort, escapeshellarg($mockSaasScript))));
        try {
            usleep(200000);
            $ctxAdminUpsert = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'ignore_errors' => true,
                    'header' => "Content-Type: application/json\r\nX-Admin-Token: {$adminToken}\r\nX-Admin-Actor: info@prototypowanie.pl\r\n",
                    'content' => json_encode([
                        'channel_id' => 'pay-onitok-com',
                        'channel' => ['saas_catalog_url' => "http://127.0.0.1:{$mockSaasPort}/api.php?op=catalog"],
                        'plan' => ['id' => 'start', 'name' => 'Onitok Start (Admin)', 'net_minor' => 495000, 'currency' => 'PLN', 'mode' => 'payment', 'interval' => 'one_time'],
                    ]),
                ],
            ]);
            $upRes = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=admin/offers/upsert", false, $ctxAdminUpsert), true);
            assertRouter(($upRes['ok'] ?? false) === true && ($upRes['plan']['net_minor'] ?? 0) === 495000 && ($upRes['plan']['revision'] ?? 0) === 2, 'admin/offers/upsert updates price and bumps revision');

            $ctxSyncCheck = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'ignore_errors' => true,
                    'header' => "Content-Type: application/json\r\nX-Admin-Token: {$adminToken}\r\nX-Admin-Actor: info@prototypowanie.pl\r\n",
                    'content' => json_encode(['channel_id' => 'pay-onitok-com', 'apply' => false]),
                ],
            ]);
            $driftRes = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=admin/offers/sync-from-saas", false, $ctxSyncCheck), true);
            assertRouter(($driftRes['ok'] ?? false) === true && ($driftRes['results'][0]['status'] ?? '') === 'drift' && count($driftRes['results'][0]['diffs'] ?? []) === 1, 'sync-from-saas detects price drift (495000 vs 510000)');

            $ctxSyncApply = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'ignore_errors' => true,
                    'header' => "Content-Type: application/json\r\nX-Admin-Token: {$adminToken}\r\nX-Admin-Actor: info@prototypowanie.pl\r\n",
                    'content' => json_encode(['channel_id' => 'pay-onitok-com', 'apply' => true]),
                ],
            ]);
            $syncRes = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=admin/offers/sync-from-saas", false, $ctxSyncApply), true);
            assertRouter(($syncRes['ok'] ?? false) === true && ($syncRes['results'][0]['status'] ?? '') === 'synced' && ($syncRes['results'][0]['applied'] ?? 0) === 1, 'sync-from-saas applies live SaaS price');

            $ctxExport = stream_context_create(['http' => ['header' => "X-Admin-Token: {$adminToken}\r\n"]]);
            $expRes = json_decode((string)@file_get_contents("http://127.0.0.1:{$port}/api.php?op=admin/offers/export-registry", false, $ctxExport), true);
            assertRouter(($expRes['ok'] ?? false) === true && strlen((string)($expRes['sha256'] ?? '')) === 64 && ($expRes['channels_count'] ?? 0) >= 20, 'admin/offers/export-registry returns canonical SSOT + SHA-256');
        } finally {
            if ($pidSaas > 0) {
                shell_exec("kill {$pidSaas} 2>/dev/null || true");
            }
        }
    } finally {
        if ($pid > 0) {
            shell_exec("kill {$pid} 2>/dev/null || true");
        }
    }

    echo "PASS api-prototypowanie-pl geo-router, subscriptions, HMAC intents, central NIP cache/router, and HTTP endpoints\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
