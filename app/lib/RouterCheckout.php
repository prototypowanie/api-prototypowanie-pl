<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

/**
 * Checkout session dispatcher (Stripe, Przelewy24, or hosted /checkout.php fallback/proforma).
 */
final class RouterCheckout
{
    public static function checkoutToken(array $intent, array $cfg): string
    {
        $channelId = (string)($intent['channel_id'] ?? '');
        $secret = (string)($cfg['channels'][$channelId]['secret'] ?? '');
        if ($secret === '') {
            $secret = hash('sha256', (string)($cfg['db_path'] ?? 'prototypowanie-checkout'));
        }
        return hash_hmac('sha256', 'checkout:' . (string)($intent['id'] ?? ''), $secret);
    }

    public static function verifyCheckoutToken(array $intent, string $token, array $cfg): bool
    {
        if ($token === '' || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return false;
        }
        return hash_equals(self::checkoutToken($intent, $cfg), $token);
    }

    public static function hostedCheckoutUrl(array $intent, array $cfg): string
    {
        $base = rtrim((string)($cfg['base_url'] ?? 'https://api.prototypowanie.pl'), '/');
        return $base . '/checkout.php?id=' . rawurlencode((string)$intent['id'])
            . '&t=' . rawurlencode(self::checkoutToken($intent, $cfg));
    }

    public static function createCheckoutSession(
        array $intent,
        array $route,
        array $cfg,
        ?callable $httpPost = null
    ): array {
        $existingUrl = trim((string)($intent['checkout_url'] ?? ''));
        if ($existingUrl !== '') {
            return [
                'checkout_url' => $existingUrl,
                'provider_session_id' => (string)($intent['provider_session_id'] ?? ''),
                'dispatch_mode' => 'existing',
                'dispatch_note' => 'reused_existing_checkout_url',
            ];
        }

        $hosted = self::hostedCheckoutUrl($intent, $cfg);
        $selected = (string)($route['selected_provider'] ?? 'bank_transfer');

        // Do not hit real PSP hosts from local PHP CLI-server smoke tests unless a mock callable is supplied.
        if ($httpPost === null && PHP_SAPI === 'cli-server' && !empty($cfg['allow_loopback_urls'])) {
            return [
                'checkout_url' => $hosted,
                'provider_session_id' => '',
                'dispatch_mode' => 'hosted_checkout',
                'dispatch_note' => 'loopback_test_mode',
            ];
        }

        $poster = $httpPost ?? [self::class, 'curlPost'];
        $returnUrl = trim((string)($intent['return_url'] ?? '')) ?: ($hosted . '&paid=1');
        $cancelUrl = trim((string)($intent['cancel_url'] ?? '')) ?: ($hosted . '&cancelled=1');

        if ($selected === 'stripe' && RouterConfig::providerConfigured('stripe', $cfg)) {
            $res = self::dispatchStripe($intent, $cfg, $returnUrl, $cancelUrl, $poster);
            if ($res !== null) {
                return $res;
            }
            return [
                'checkout_url' => $hosted,
                'provider_session_id' => '',
                'dispatch_mode' => 'hosted_checkout',
                'dispatch_note' => 'stripe_dispatch_fallback',
            ];
        }

        if ($selected === 'przelewy24' && RouterConfig::providerConfigured('przelewy24', $cfg)) {
            $res = self::dispatchPrzelewy24($intent, $cfg, $returnUrl, $poster);
            if ($res !== null) {
                return $res;
            }
            return [
                'checkout_url' => $hosted,
                'provider_session_id' => '',
                'dispatch_mode' => 'hosted_checkout',
                'dispatch_note' => 'p24_dispatch_fallback',
            ];
        }

        return [
            'checkout_url' => $hosted,
            'provider_session_id' => '',
            'dispatch_mode' => 'hosted_checkout',
            'dispatch_note' => 'provider_' . $selected,
        ];
    }

    private static function dispatchStripe(
        array $intent,
        array $cfg,
        string $returnUrl,
        string $cancelUrl,
        callable $poster
    ): ?array {
        $stripe = (array)($cfg['providers']['stripe'] ?? []);
        $secretKey = (string)($stripe['secret_key'] ?? '');
        if ($secretKey === '') {
            return null;
        }
        $mode = ((string)($intent['mode'] ?? 'payment')) === 'subscription' ? 'subscription' : 'payment';
        $params = [
            'mode' => $mode,
            'success_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
            'customer_email' => (string)$intent['buyer_email'],
            'client_reference_id' => (string)$intent['id'],
            'metadata[router_intent_id]' => (string)$intent['id'],
            'metadata[channel_id]' => (string)$intent['channel_id'],
            'line_items[0][quantity]' => '1',
            'line_items[0][price_data][currency]' => strtolower((string)$intent['currency']),
            'line_items[0][price_data][unit_amount]' => (string)(int)$intent['gross_minor'],
            'line_items[0][price_data][product_data][name]' => (string)$intent['plan_name'],
        ];
        if ($mode === 'subscription') {
            $interval = ((string)($intent['billing_interval'] ?? 'month')) === 'year' ? 'year' : 'month';
            $params['line_items[0][price_data][recurring][interval]'] = $interval;
        }

        $resp = $poster(
            'https://api.stripe.com/v1/checkout/sessions',
            http_build_query($params),
            [
                'Authorization: Bearer ' . $secretKey,
                'Content-Type: application/x-www-form-urlencoded',
            ]
        );
        $decoded = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        $url = is_array($decoded) ? trim((string)($decoded['url'] ?? '')) : '';
        if (($resp['status'] ?? 0) >= 200 && ($resp['status'] ?? 0) < 300 && str_starts_with($url, 'https://')) {
            return [
                'checkout_url' => $url,
                'provider_session_id' => (string)($decoded['id'] ?? ''),
                'dispatch_mode' => 'live_psp',
                'dispatch_note' => 'stripe_checkout_session',
            ];
        }
        return null;
    }

    private static function dispatchPrzelewy24(
        array $intent,
        array $cfg,
        string $returnUrl,
        callable $poster
    ): ?array {
        $p24 = (array)($cfg['providers']['przelewy24'] ?? []);
        $merchantId = (int)($p24['merchant_id'] ?? 0);
        $posId = (int)($p24['pos_id'] ?? 0);
        $crc = (string)($p24['crc'] ?? '');
        $apiKey = (string)($p24['api_key'] ?? '');
        if ($merchantId <= 0 || $posId <= 0 || $crc === '' || $apiKey === '') {
            return null;
        }
        $sandbox = !empty($p24['sandbox']);
        $host = $sandbox ? 'https://sandbox.przelewy24.pl' : 'https://secure.przelewy24.pl';
        $amount = (int)$intent['gross_minor'];
        $currency = strtoupper((string)$intent['currency']);
        $sessionId = (string)$intent['id'];

        $signJson = json_encode([
            'sessionId' => $sessionId,
            'merchantId' => $merchantId,
            'amount' => $amount,
            'currency' => $currency,
            'crc' => $crc,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sign = hash('sha384', (string)$signJson);

        $baseUrl = rtrim((string)($cfg['base_url'] ?? 'https://api.prototypowanie.pl'), '/');
        $payload = json_encode([
            'merchantId' => $merchantId,
            'posId' => $posId,
            'sessionId' => $sessionId,
            'amount' => $amount,
            'currency' => $currency,
            'description' => (string)$intent['plan_name'] . ' (' . (string)$intent['external_order_id'] . ')',
            'email' => (string)$intent['buyer_email'],
            'country' => strtoupper((string)($intent['buyer_country'] ?? 'PL')) ?: 'PL',
            'language' => 'pl',
            'urlReturn' => $returnUrl,
            'urlStatus' => $baseUrl . '/api.php?op=webhooks/przelewy24',
            'sign' => $sign,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $resp = $poster(
            $host . '/api/v1/transaction/register',
            $payload,
            [
                'Authorization: Basic ' . base64_encode($posId . ':' . $apiKey),
                'Content-Type: application/json; charset=utf-8',
            ]
        );
        $decoded = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        $token = is_array($decoded) ? trim((string)($decoded['data']['token'] ?? '')) : '';
        if (($resp['status'] ?? 0) >= 200 && ($resp['status'] ?? 0) < 300 && $token !== '') {
            return [
                'checkout_url' => $host . '/trnRequest/' . rawurlencode($token),
                'provider_session_id' => $token,
                'dispatch_mode' => 'live_psp',
                'dispatch_note' => $sandbox ? 'p24_sandbox_session' : 'p24_live_session',
            ];
        }
        return null;
    }

    public static function curlPost(string $url, string $body, array $headers): array
    {
        if (!extension_loaded('curl')) {
            return ['status' => 0, 'body' => '', 'error' => 'missing_curl'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init_failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($raw) ? $raw : '', 'error' => $err];
    }
}
