<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

/**
 * Payment endpoint & PSP credential tester for admin.prototypowanie.pl.
 * Never returns raw secrets in any probe payload.
 */
final class PaymentEndpointTester
{
    public static function validateIban(string $raw): array
    {
        $iban = strtoupper((string)preg_replace('/\s+/', '', trim($raw)));
        if ($iban === '') {
            return ['valid' => false, 'iban' => '', 'reason' => 'empty'];
        }
        if (preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return ['valid' => false, 'iban' => $iban, 'reason' => 'invalid_format'];
        }
        if (str_starts_with($iban, 'PL') && strlen($iban) !== 28) {
            return ['valid' => false, 'iban' => $iban, 'reason' => 'pl_length_must_be_28'];
        }
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $digits = '';
        $len = strlen($rearranged);
        for ($i = 0; $i < $len; $i++) {
            $ch = $rearranged[$i];
            $ord = ord($ch);
            if ($ord >= 65 && $ord <= 90) {
                $digits .= (string)($ord - 55);
            } else {
                $digits .= $ch;
            }
        }
        $rem = 0;
        $dLen = strlen($digits);
        for ($i = 0; $i < $dLen; $i++) {
            $rem = ($rem * 10 + (int)$digits[$i]) % 97;
        }
        return [
            'valid' => ($rem === 1),
            'iban' => $iban,
            'reason' => $rem === 1 ? 'mod97_ok' : 'mod97_checksum_failed',
        ];
    }

    public static function probeProvider(string $providerId, array $cfg, ?callable $httpReq = null): array
    {
        $id = strtolower(trim($providerId));
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => self::httpRequest($m, $u, $h, $b, $cfg);
        $p = (array)($cfg['providers'][$id] ?? []);
        $configured = RouterConfig::providerConfigured($id, $cfg);
        $start = microtime(true);

        if ($id === 'bank_transfer') {
            $enabled = !empty($p['enabled']);
            $recipient = trim((string)($p['recipient'] ?? ''));
            $ibanCheck = self::validateIban((string)($p['iban'] ?? ''));
            $ok = $enabled && $recipient !== '' && $ibanCheck['valid'];
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => $configured,
                'mode' => 'offline_proforma',
                'status_code' => $ok ? 200 : 422,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => 'bank_transfer://iban',
                'summary' => $ok
                    ? 'Przelew aktywny (IBAN Mod-97 OK, odbiorca ustawiony)'
                    : 'Brak poprawnego IBAN (' . $ibanCheck['reason'] . ') lub odbiorcy',
            ];
        }

        if ($id === 'sandbox') {
            $enabled = !empty($p['enabled']);
            return [
                'ok' => $enabled,
                'provider' => $id,
                'configured' => $enabled,
                'mode' => 'sandbox',
                'status_code' => $enabled ? 200 : 412,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => 'checkout.php#sandbox',
                'summary' => $enabled ? 'Tryb sandbox włączony' : 'Tryb sandbox wyłączony',
            ];
        }

        if (!$configured) {
            return [
                'ok' => false,
                'provider' => $id,
                'configured' => false,
                'mode' => !empty($p['sandbox']) ? 'sandbox' : 'live',
                'status_code' => 0,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => '',
                'summary' => 'Brak wymaganych kluczy API w api.config.php',
            ];
        }

        if ($id === 'stripe') {
            $sk = (string)$p['secret_key'];
            $mode = str_starts_with($sk, 'sk_test_') ? 'sandbox' : 'live';
            $url = 'https://api.stripe.com/v1/balance';
            $resp = $requester('GET', $url, ['Authorization: Bearer ' . $sk], null);
            $code = (int)($resp['status'] ?? 0);
            $ok = $code >= 200 && $code < 300;
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => true,
                'mode' => $mode,
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'Połączenie Stripe /v1/balance OK' : ('Błąd Stripe HTTP ' . $code),
            ];
        }

        if ($id === 'przelewy24') {
            $sbx = !empty($p['sandbox']);
            $host = $sbx ? 'https://sandbox.przelewy24.pl' : 'https://secure.przelewy24.pl';
            $url = $host . '/api/v1/testAccess';
            $auth = base64_encode((string)$p['pos_id'] . ':' . (string)$p['api_key']);
            $resp = $requester('GET', $url, ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['data']);
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'Przelewy24 testAccess OK' : ('Błąd P24 HTTP ' . $code),
            ];
        }

        if ($id === 'tpay') {
            $sbx = !empty($p['sandbox']);
            $host = $sbx ? 'https://openapi.sandbox.tpay.com' : 'https://api.tpay.com';
            $url = $host . '/oauth/auth';
            $body = http_build_query([
                'client_id' => (string)$p['client_id'],
                'client_secret' => (string)$p['client_secret'],
                'scope' => 'read',
            ]);
            $resp = $requester('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $body);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['access_token']);
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'Tpay OAuth token OK' : ('Błąd Tpay HTTP ' . $code),
            ];
        }

        if ($id === 'payu') {
            $sbx = !empty($p['sandbox']);
            $host = $sbx ? 'https://secure.snd.payu.com' : 'https://secure.payu.com';
            $url = $host . '/pl/standard/user/oauth/authorize';
            $body = http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => (string)$p['client_id'],
                'client_secret' => (string)$p['client_secret'],
            ]);
            $resp = $requester('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $body);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['access_token']);
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'PayU OAuth authorize OK' : ('Błąd PayU HTTP ' . $code),
            ];
        }

        if ($id === 'paypal') {
            $sbx = !empty($p['sandbox']);
            $host = $sbx ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
            $url = $host . '/v1/oauth2/token';
            $auth = base64_encode((string)$p['client_id'] . ':' . (string)$p['client_secret']);
            $resp = $requester('POST', $url, ['Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], 'grant_type=client_credentials');
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['access_token']);
            return [
                'ok' => $ok,
                'provider' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'PayPal OAuth2 OK' : ('Błąd PayPal HTTP ' . $code),
            ];
        }

        return [
            'ok' => false,
            'provider' => $id,
            'configured' => false,
            'mode' => 'unknown',
            'status_code' => 400,
            'latency_ms' => 0,
            'endpoint' => '',
            'summary' => 'Nieznany operator płatności',
        ];
    }

    public static function runEndpointTest(
        string $testType,
        array $params,
        array $cfg,
        RouterStore $store,
        ?callable $httpReq = null
    ): array {
        $type = trim($testType);
        $baseUrl = rtrim((string)($cfg['base_url'] ?? 'https://api.prototypowanie.pl'), '/');
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => self::httpRequest($m, $u, $h, $b, $cfg);
        $start = microtime(true);

        if ($type === 'healthz') {
            $resp = $requester('GET', $baseUrl . '/api.php?op=healthz', ['Accept: application/json'], null);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code === 200 && !empty($json['ok']);
            return [
                'ok' => $ok,
                'test_type' => $type,
                'http_status' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $baseUrl . '/api.php?op=healthz',
                'result' => $json,
            ];
        }

        if ($type === 'route') {
            $country = strtoupper(trim((string)($params['country'] ?? 'PL'))) ?: 'PL';
            $mode = trim((string)($params['mode'] ?? 'payment')) ?: 'payment';
            $currency = strtoupper(trim((string)($params['currency'] ?? '')));
            $vatId = trim((string)($params['vat_id'] ?? ''));

            $localRoute = GeoRouter::resolve($country, $mode, $currency, $vatId, $cfg);
            $payload = json_encode([
                'country' => $country,
                'mode' => $mode,
                'currency' => $currency,
                'vat_id' => $vatId,
            ], JSON_UNESCAPED_SLASHES) ?: '{}';
            $resp = $requester('POST', $baseUrl . '/api.php?op=route', ['Content-Type: application/json', 'Accept: application/json'], $payload);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code === 200 && !empty($json['ok']);
            return [
                'ok' => $ok,
                'test_type' => $type,
                'http_status' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $baseUrl . '/api.php?op=route',
                'local_route' => $localRoute,
                'remote_route' => $json['route'] ?? null,
            ];
        }

        if ($type === 'company_lookup') {
            $nip = trim((string)($params['nip'] ?? '5260250274'));
            $country = strtoupper(trim((string)($params['country'] ?? 'PL'))) ?: 'PL';
            $cache = new CompanyCacheStore((string)$cfg['company_db_path']);
            $company = CompanyLookupRouter::lookup($nip, $country, $cfg, $cache, !empty($params['refresh']));
            return [
                'ok' => !empty($company['found']) || isset($company['name']),
                'test_type' => $type,
                'http_status' => 200,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => 'CompanyLookupRouter::lookup',
                'result' => $company,
            ];
        }

        if ($type === 'hmac_intent_checkout') {
            $channels = (array)($cfg['channels'] ?? []);
            $reqCh = trim((string)($params['channel_id'] ?? ''));
            if ($reqCh !== '' && !isset($channels[$reqCh])) {
                throw new \RuntimeException('Kanał nie istnieje w konfiguracji api.config.php.', 422);
            }
            $channelId = $reqCh !== '' ? $reqCh : (string)array_key_first($channels);
            if ($channelId === '' || empty($channels[$channelId]['secret'])) {
                throw new \RuntimeException('Brak kanału z kluczem HMAC w api.config.php.', 412);
            }
            $secret = (string)$channels[$channelId]['secret'];
            $extOrder = 'admtest_' . bin2hex(random_bytes(5));
            $country = strtoupper(trim((string)($params['country'] ?? 'PL'))) ?: 'PL';
            $mode = trim((string)($params['mode'] ?? 'payment')) ?: 'payment';
            $net = max(100, (int)($params['amount_minor'] ?? 10000));
            $vat = $country === 'PL' ? (int)round($net * 0.23) : 0;
            $gross = $net + $vat;
            $currency = strtoupper(trim((string)($params['currency'] ?? ($country === 'PL' ? 'PLN' : ($country === 'US' ? 'USD' : 'EUR')))));

            $body = json_encode([
                'external_order_id' => $extOrder,
                'mode' => $mode,
                'billing_interval' => $mode === 'subscription' ? 'month' : 'one_time',
                'plan_id' => 'admin-smoke-test',
                'plan_name' => 'Admin Endpoint Smoke Test',
                'amount_minor' => $net,
                'vat_minor' => $vat,
                'gross_minor' => $gross,
                'currency' => $currency,
                'buyer_email' => AdminAuth::ALLOWED_ADMIN_EMAIL,
                'buyer_country' => $country,
                'buyer_vat_id' => trim((string)($params['vat_id'] ?? '')),
                'return_url' => $baseUrl . '/api.php?op=healthz',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

            $ts = (string)time();
            $sig = RouterCrypto::sign($ts, $body, $secret);
            $createResp = $requester('POST', $baseUrl . '/api.php?op=intents/create', [
                'Content-Type: application/json',
                'X-Channel-Id: ' . $channelId,
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ], $body);
            $createCode = (int)($createResp['status'] ?? 0);
            $createJson = is_string($createResp['body'] ?? null) ? json_decode((string)$createResp['body'], true) : null;
            $intentId = (string)($createJson['intent']['id'] ?? '');
            $checkoutUrl = (string)($createJson['checkout_url'] ?? $createJson['intent']['checkout_url'] ?? '');

            $statusCode = 0;
            $statusOk = false;
            if ($createCode === 200 && $intentId !== '') {
                $ts2 = (string)time();
                $sig2 = RouterCrypto::sign($ts2, 'GET:' . $intentId, $secret);
                $stResp = $requester('GET', $baseUrl . '/api.php?op=intents/status&id=' . rawurlencode($intentId), [
                    'X-Channel-Id: ' . $channelId,
                    'X-Router-Timestamp: ' . $ts2,
                    'X-Router-Signature: ' . $sig2,
                ], null);
                $statusCode = (int)($stResp['status'] ?? 0);
                $stJson = is_string($stResp['body'] ?? null) ? json_decode((string)$stResp['body'], true) : null;
                $statusOk = $statusCode === 200 && !empty($stJson['ok']);
            }

            return [
                'ok' => $createCode === 200 && $statusOk && $checkoutUrl !== '',
                'test_type' => $type,
                'create_http_status' => $createCode,
                'status_http_status' => $statusCode,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'channel_id' => $channelId,
                'intent_id' => $intentId,
                'selected_provider' => (string)($createJson['route']['selected_provider'] ?? ''),
                'dispatch_mode' => (string)($createJson['checkout']['dispatch_mode'] ?? ''),
                'checkout_url' => $checkoutUrl,
            ];
        }

        if ($type === 'webhook_verify_test') {
            $provider = strtolower(trim((string)($params['provider'] ?? 'stripe')));
            if ($provider === 'przelewy24') {
                $crc = (string)($cfg['providers']['przelewy24']['crc'] ?? '');
                $usedTemp = $crc === '';
                $effectiveCrc = $usedTemp ? 'ephemeral_test_crc' : $crc;
                $payload = [
                    'merchantId' => (int)($cfg['providers']['przelewy24']['merchant_id'] ?: 100),
                    'posId' => (int)($cfg['providers']['przelewy24']['pos_id'] ?: 100),
                    'sessionId' => 'rpay_test_session',
                    'amount' => 12300,
                    'originAmount' => 12300,
                    'currency' => 'PLN',
                    'orderId' => 987654,
                    'methodId' => 25,
                    'statement' => 'Test P24',
                ];
                $signData = $payload + ['crc' => $effectiveCrc];
                $payload['sign'] = hash('sha384', (string)json_encode($signData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $validOk = RouterCrypto::verifyP24Signature($payload, $effectiveCrc);
                $tampered = $payload;
                $tampered['amount'] = 1;
                $tamperRejected = !RouterCrypto::verifyP24Signature($tampered, $effectiveCrc);
                return [
                    'ok' => $validOk && $tamperRejected,
                    'test_type' => $type,
                    'provider' => 'przelewy24',
                    'used_configured_secret' => !$usedTemp,
                    'valid_signature_accepted' => $validOk,
                    'tampered_payload_rejected' => $tamperRejected,
                    'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                ];
            }

            $sec = (string)($cfg['providers']['stripe']['webhook_secret'] ?? '');
            $usedTemp = $sec === '';
            $effectiveSec = $usedTemp ? 'whsec_ephemeral_test' : $sec;
            $raw = json_encode(['id' => 'evt_test_1', 'type' => 'checkout.session.completed']) ?: '{}';
            $ts = (string)time();
            $sig = RouterCrypto::sign($ts, $raw, $effectiveSec);
            $validOk = RouterCrypto::verifyStripeSignature($raw, "t={$ts},v1={$sig}", $effectiveSec);
            $tamperRejected = !RouterCrypto::verifyStripeSignature($raw . ' ', "t={$ts},v1={$sig}", $effectiveSec);
            return [
                'ok' => $validOk && $tamperRejected,
                'test_type' => $type,
                'provider' => 'stripe',
                'used_configured_secret' => !$usedTemp,
                'valid_signature_accepted' => $validOk,
                'tampered_payload_rejected' => $tamperRejected,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
            ];
        }

        if ($type === 'channel_probe') {
            $channelId = trim((string)($params['channel_id'] ?? ''));
            $matched = null;
            foreach (RouterConfig::registry($cfg) as $ch) {
                if ((string)($ch['channel_id'] ?? '') === $channelId) {
                    $matched = $ch;
                    break;
                }
            }
            if ($matched === null || empty($matched['domain'])) {
                throw new \RuntimeException('Kanał spoza rejestru channels.registry.json (odrzucono).', 422);
            }
            $domain = strtolower(trim((string)$matched['domain']));
            if (preg_match('/^[a-z0-9.-]{3,120}$/', $domain) !== 1) {
                throw new \RuntimeException('Nieprawidłowa domena kanału.', 422);
            }
            $hResp = $requester('GET', 'https://' . $domain . '/api.php?op=healthz', ['Accept: application/json'], null);
            $rootResp = $requester('GET', 'https://' . $domain . '/', [], null);
            $hCode = (int)($hResp['status'] ?? 0);
            $rCode = (int)($rootResp['status'] ?? 0);
            return [
                'ok' => $hCode === 200 && in_array($rCode, [200, 302, 401], true),
                'test_type' => $type,
                'channel_id' => $channelId,
                'domain' => $domain,
                'healthz_status' => $hCode,
                'root_status' => $rCode,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
            ];
        }

        throw new \RuntimeException('Nieznany typ testu endpointu.', 422);
    }

    public static function httpRequest(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        array $cfg
    ): array {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['status' => 0, 'body' => '', 'error' => 'invalid_url'];
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost'], true);
        $allowLoop = !empty($cfg['allow_loopback_urls']) || getenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK') === '1';
        if ($scheme !== 'https' && !($allowLoop && $scheme === 'http' && $isLoop)) {
            return ['status' => 0, 'body' => '', 'error' => 'blocked_scheme_or_host'];
        }
        if (!extension_loaded('curl')) {
            return ['status' => 0, 'body' => '', 'error' => 'missing_curl'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init_failed'];
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($raw) ? $raw : '', 'error' => $err];
    }
}
