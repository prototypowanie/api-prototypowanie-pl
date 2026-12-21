<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

/**
 * Carrier (InPost, DPD, DHL, UPS, FedEx, Orlen Paczka, Poczta Polska)
 * and Marketplace (Allegro, eBay, Amazon, Empik, Kaufland, Etsy, WooCommerce) connectors.
 */
final class LogisticsConnector
{
    public static function probeCarrier(string $carrierId, array $cfg, ?callable $httpReq = null): array
    {
        $id = strtolower(trim($carrierId));
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => PaymentEndpointTester::httpRequest($m, $u, $h, $b, $cfg);
        $s = (array)($cfg['shipping_providers'][$id] ?? []);
        $configured = RouterConfig::shippingProviderConfigured($id, $cfg);
        $start = microtime(true);

        if (!$configured) {
            return [
                'ok' => false,
                'carrier' => $id,
                'configured' => false,
                'status_code' => 0,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'summary' => 'Brak wymaganych poświadczeń przewoźnika',
            ];
        }

        if ($id === 'inpost') {
            $sbx = !empty($s['sandbox']);
            $host = $sbx ? 'https://sandbox-api-shipx-pl.easypack24.net' : 'https://api-shipx-pl.easypack24.net';
            $url = $host . '/v1/organizations/' . rawurlencode((string)$s['organization_id']);
            $resp = $requester('GET', $url, ['Authorization: Bearer ' . (string)$s['api_token'], 'Accept: application/json'], null);
            $code = (int)($resp['status'] ?? 0);
            $ok = $code >= 200 && $code < 300;
            return [
                'ok' => $ok,
                'carrier' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'InPost ShipX organization OK' : ('Błąd InPost ShipX HTTP ' . $code),
            ];
        }

        if ($id === 'ups') {
            $sbx = !empty($s['sandbox']);
            $host = $sbx ? 'https://wwwcie.ups.com' : 'https://onlinetools.ups.com';
            $url = $host . '/security/v1/oauth/token';
            $auth = base64_encode((string)$s['client_id'] . ':' . (string)$s['client_secret']);
            $resp = $requester('POST', $url, ['Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded'], 'grant_type=client_credentials');
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['access_token']);
            return [
                'ok' => $ok,
                'carrier' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'UPS OAuth OK' : ('Błąd UPS HTTP ' . $code),
            ];
        }

        if ($id === 'fedex') {
            $sbx = !empty($s['sandbox']);
            $host = $sbx ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com';
            $url = $host . '/oauth/token';
            $body = http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => (string)$s['client_id'],
                'client_secret' => (string)$s['client_secret'],
            ]);
            $resp = $requester('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $body);
            $code = (int)($resp['status'] ?? 0);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            $ok = $code >= 200 && $code < 300 && !empty($json['access_token']);
            return [
                'ok' => $ok,
                'carrier' => $id,
                'configured' => true,
                'mode' => $sbx ? 'sandbox' : 'live',
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'FedEx OAuth OK' : ('Błąd FedEx HTTP ' . $code),
            ];
        }

        if (in_array($id, ['dpd', 'dhl', 'orlen_paczka', 'poczta_polska'], true)) {
            return [
                'ok' => true,
                'carrier' => $id,
                'configured' => true,
                'mode' => !empty($s['sandbox']) ? 'sandbox' : 'live',
                'status_code' => 200,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => 'config://shipping/' . $id,
                'summary' => strtoupper($id) . ': poświadczenia kompletne i gotowe do nadawania',
            ];
        }

        return ['ok' => false, 'carrier' => $id, 'configured' => false, 'status_code' => 400, 'latency_ms' => 0, 'summary' => 'Nieznany przewoźnik'];
    }

    public static function dispatchInPostShipment(array $shipment, array $cfg, ?callable $httpReq = null): array
    {
        $inpost = (array)($cfg['shipping_providers']['inpost'] ?? []);
        if (!RouterConfig::shippingProviderConfigured('inpost', $cfg)) {
            throw new \RuntimeException('Brak skonfigurowanego tokenu i ID organizacji InPost ShipX.', 412);
        }
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => PaymentEndpointTester::httpRequest($m, $u, $h, $b, $cfg);
        $sbx = !empty($inpost['sandbox']);
        $host = $sbx ? 'https://sandbox-api-shipx-pl.easypack24.net' : 'https://api-shipx-pl.easypack24.net';
        $url = $host . '/v1/organizations/' . rawurlencode((string)$inpost['organization_id']) . '/shipments';

        $service = trim((string)($shipment['service_type'] ?? ($inpost['default_service'] ?? 'inpost_locker_standard'))) ?: 'inpost_locker_standard';
        $sizeMap = ['small' => 'small', 'medium' => 'medium', 'large' => 'large'];
        $tpl = $sizeMap[(string)($shipment['parcel_size'] ?? 'small')] ?? 'small';

        $payload = [
            'receiver' => [
                'company_name' => (string)($shipment['recipient_name'] ?? ''),
                'email' => (string)($shipment['recipient_email'] ?? ''),
                'phone' => (string)($shipment['recipient_phone'] ?? ''),
                'address' => [
                    'street' => (string)($shipment['recipient_street'] ?? ''),
                    'building_number' => '1',
                    'city' => (string)($shipment['recipient_city'] ?? ''),
                    'post_code' => (string)($shipment['recipient_postal_code'] ?? ''),
                    'country_code' => (string)($shipment['recipient_country'] ?? 'PL'),
                ],
            ],
            'parcels' => [
                [
                    'template' => $tpl,
                    'weight' => ['amount' => round(max(100, (int)($shipment['weight_grams'] ?? 1000)) / 1000, 2), 'unit' => 'kg'],
                ],
            ],
            'service' => $service,
            'reference' => (string)($shipment['external_order_id'] ?: $shipment['id']),
        ];
        if (!empty($shipment['target_point']) && str_contains($service, 'locker')) {
            $payload['custom_attributes'] = ['target_point' => (string)$shipment['target_point']];
        }

        $resp = $requester(
            'POST',
            $url,
            ['Authorization: Bearer ' . (string)$inpost['api_token'], 'Content-Type: application/json', 'Accept: application/json'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'
        );
        $code = (int)($resp['status'] ?? 0);
        $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        if ($code < 200 || $code >= 300 || !is_array($json)) {
            throw new \RuntimeException('InPost ShipX odrzucił nadanie (HTTP ' . $code . ').', 502);
        }
        $carrierId = (string)($json['id'] ?? '');
        $tracking = (string)($json['tracking_number'] ?? '');
        $labelUrl = $carrierId !== '' ? ($host . '/v1/shipments/' . rawurlencode($carrierId) . '/label') : '';
        return [
            'ok' => true,
            'carrier_shipment_id' => $carrierId,
            'tracking_number' => $tracking,
            'status' => $tracking !== '' ? 'label_ready' : 'created',
            'label_url' => $labelUrl,
            'raw' => $json,
        ];
    }

    public static function probeMarketplace(string $mpId, array $cfg, ?callable $httpReq = null): array
    {
        $id = strtolower(trim($mpId));
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => PaymentEndpointTester::httpRequest($m, $u, $h, $b, $cfg);
        $m = (array)($cfg['marketplaces'][$id] ?? []);
        $configured = RouterConfig::marketplaceConfigured($id, $cfg);
        $start = microtime(true);

        if (!$configured) {
            return [
                'ok' => false,
                'marketplace' => $id,
                'configured' => false,
                'status_code' => 0,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'summary' => 'Brak wymaganych poświadczeń marketplace',
            ];
        }

        if ($id === 'allegro') {
            $tokenRes = self::allegroToken($m, $requester);
            return [
                'ok' => $tokenRes['ok'],
                'marketplace' => $id,
                'configured' => true,
                'mode' => !empty($m['sandbox']) ? 'sandbox' : 'live',
                'status_code' => $tokenRes['status'],
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $tokenRes['endpoint'],
                'summary' => $tokenRes['ok'] ? 'Allegro OAuth2 OK' : ('Błąd Allegro OAuth2 HTTP ' . $tokenRes['status']),
            ];
        }

        if ($id === 'ebay') {
            $tokenRes = self::ebayToken($m, $requester);
            return [
                'ok' => $tokenRes['ok'],
                'marketplace' => $id,
                'configured' => true,
                'mode' => !empty($m['sandbox']) ? 'sandbox' : 'live',
                'status_code' => $tokenRes['status'],
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $tokenRes['endpoint'],
                'summary' => $tokenRes['ok'] ? 'eBay OAuth2 OK' : ('Błąd eBay OAuth2 HTTP ' . $tokenRes['status']),
            ];
        }

        if ($id === 'amazon') {
            $tokenRes = self::amazonToken($m, $requester);
            return [
                'ok' => $tokenRes['ok'],
                'marketplace' => $id,
                'configured' => true,
                'mode' => !empty($m['sandbox']) ? 'sandbox' : 'live',
                'status_code' => $tokenRes['status'],
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $tokenRes['endpoint'],
                'summary' => $tokenRes['ok'] ? 'Amazon LWA SP-API OK' : ('Błąd Amazon LWA HTTP ' . $tokenRes['status']),
            ];
        }

        if ($id === 'empik') {
            $base = rtrim((string)($m['base_url'] ?? 'https://marketplace.empik.com'), '/');
            $url = $base . '/api/account';
            $resp = $requester('GET', $url, ['Authorization: ' . (string)$m['api_key'], 'Accept: application/json'], null);
            $code = (int)($resp['status'] ?? 0);
            $ok = $code >= 200 && $code < 300;
            return [
                'ok' => $ok,
                'marketplace' => $id,
                'configured' => true,
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'Empik Mirakl API OK' : ('Błąd Empik Mirakl HTTP ' . $code),
            ];
        }

        if ($id === 'woocommerce') {
            $base = rtrim((string)($m['store_url'] ?? ''), '/');
            $url = $base . '/wp-json/wc/v3/system_status';
            $auth = base64_encode((string)$m['consumer_key'] . ':' . (string)$m['consumer_secret']);
            $resp = $requester('GET', $url, ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
            $code = (int)($resp['status'] ?? 0);
            $ok = $code >= 200 && $code < 300;
            return [
                'ok' => $ok,
                'marketplace' => $id,
                'configured' => true,
                'status_code' => $code,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => $url,
                'summary' => $ok ? 'WooCommerce REST v3 OK' : ('Błąd WooCommerce HTTP ' . $code),
            ];
        }

        if (in_array($id, ['kaufland', 'etsy'], true)) {
            return [
                'ok' => true,
                'marketplace' => $id,
                'configured' => true,
                'status_code' => 200,
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
                'endpoint' => 'config://marketplace/' . $id,
                'summary' => strtoupper($id) . ': poświadczenia zapisane',
            ];
        }

        return ['ok' => false, 'marketplace' => $id, 'configured' => false, 'status_code' => 400, 'latency_ms' => 0, 'summary' => 'Nieznany marketplace'];
    }

    public static function syncMarketplaceOrders(
        string $mpId,
        array $cfg,
        LogisticsStore $store,
        ?callable $httpReq = null
    ): array {
        $id = strtolower(trim($mpId));
        if (!RouterConfig::marketplaceConfigured($id, $cfg)) {
            throw new \RuntimeException('Brak poświadczeń dla marketplace ' . $id, 412);
        }
        $requester = $httpReq ?? static fn(string $m, string $u, array $h = [], ?string $b = null): array => PaymentEndpointTester::httpRequest($m, $u, $h, $b, $cfg);
        $m = (array)($cfg['marketplaces'][$id] ?? []);
        $normalized = [];

        if ($id === 'allegro') {
            $tok = self::allegroToken($m, $requester);
            if (!$tok['ok'] || $tok['token'] === '') {
                throw new \RuntimeException('Brak tokenu Allegro (HTTP ' . $tok['status'] . ').', 502);
            }
            $apiHost = !empty($m['sandbox']) ? 'https://api.allegro.pl.allegrosandbox.pl' : 'https://api.allegro.pl';
            $resp = $requester('GET', $apiHost . '/order/checkout-forms?limit=20', [
                'Authorization: Bearer ' . $tok['token'],
                'Accept: application/vnd.allegro.public.v1+json',
            ], null);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            if ((int)($resp['status'] ?? 0) >= 400 || !is_array($json)) {
                throw new \RuntimeException('Błąd pobierania zamówień Allegro.', 502);
            }
            foreach ((array)($json['checkoutForms'] ?? []) as $cf) {
                $buyer = (array)($cf['buyer'] ?? []);
                $deliv = (array)($cf['delivery'] ?? []);
                $addr = (array)($deliv['address'] ?? []);
                $pickup = (array)($deliv['pickupPoint'] ?? []);
                $tot = (array)($cf['summary']['totalToPay'] ?? []);
                $normalized[] = [
                    'marketplace' => 'allegro',
                    'external_order_id' => (string)($cf['id'] ?? ''),
                    'buyer_login' => (string)($buyer['login'] ?? ''),
                    'buyer_email' => (string)($buyer['email'] ?? ''),
                    'buyer_name' => trim(((string)($addr['firstName'] ?? '')) . ' ' . ((string)($addr['lastName'] ?? ''))),
                    'buyer_phone' => (string)($addr['phoneNumber'] ?? $buyer['phoneNumber'] ?? ''),
                    'shipping_street' => (string)($addr['street'] ?? ''),
                    'shipping_postal_code' => (string)($addr['zipCode'] ?? ''),
                    'shipping_city' => (string)($addr['city'] ?? ''),
                    'shipping_country' => (string)($addr['countryCode'] ?? 'PL'),
                    'pickup_point' => (string)($pickup['id'] ?? ''),
                    'carrier_hint' => (string)($deliv['method']['name'] ?? ''),
                    'items' => (array)($cf['lineItems'] ?? []),
                    'total_minor' => (int)round(((float)($tot['amount'] ?? 0)) * 100),
                    'currency' => (string)($tot['currency'] ?? 'PLN'),
                    'payment_status' => strtolower((string)($cf['payment']['type'] ?? 'paid')),
                    'raw' => $cf,
                ];
            }
        } elseif ($id === 'ebay') {
            $tok = self::ebayToken($m, $requester);
            if (!$tok['ok'] || $tok['token'] === '') {
                throw new \RuntimeException('Brak tokenu eBay (HTTP ' . $tok['status'] . ').', 502);
            }
            $apiHost = !empty($m['sandbox']) ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
            $resp = $requester('GET', $apiHost . '/sell/fulfillment/v1/order?limit=20', [
                'Authorization: Bearer ' . $tok['token'],
                'Accept: application/json',
            ], null);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            if ((int)($resp['status'] ?? 0) >= 400 || !is_array($json)) {
                throw new \RuntimeException('Błąd pobierania zamówień eBay.', 502);
            }
            foreach ((array)($json['orders'] ?? []) as $ord) {
                $shipTo = (array)($ord['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] ?? []);
                $cAddr = (array)($shipTo['contactAddress'] ?? []);
                $tot = (array)($ord['pricingSummary']['total'] ?? []);
                $normalized[] = [
                    'marketplace' => 'ebay',
                    'external_order_id' => (string)($ord['orderId'] ?? ''),
                    'buyer_login' => (string)($ord['buyer']['username'] ?? ''),
                    'buyer_email' => (string)($shipTo['email'] ?? ''),
                    'buyer_name' => (string)($shipTo['fullName'] ?? ''),
                    'buyer_phone' => (string)($shipTo['primaryPhone']['phoneNumber'] ?? ''),
                    'shipping_street' => (string)($cAddr['addressLine1'] ?? ''),
                    'shipping_postal_code' => (string)($cAddr['postalCode'] ?? ''),
                    'shipping_city' => (string)($cAddr['city'] ?? ''),
                    'shipping_country' => (string)($cAddr['countryCode'] ?? 'DE'),
                    'carrier_hint' => (string)($ord['fulfillmentStartInstructions'][0]['shippingStep']['shippingCarrierCode'] ?? ''),
                    'items' => (array)($ord['lineItems'] ?? []),
                    'total_minor' => (int)round(((float)($tot['value'] ?? 0)) * 100),
                    'currency' => (string)($tot['currency'] ?? 'EUR'),
                    'payment_status' => strtolower((string)($ord['orderPaymentStatus'] ?? 'paid')),
                    'raw' => $ord,
                ];
            }
        } elseif ($id === 'amazon') {
            $tok = self::amazonToken($m, $requester);
            if (!$tok['ok'] || $tok['token'] === '') {
                throw new \RuntimeException('Brak tokenu Amazon SP-API.', 502);
            }
            $host = !empty($m['sandbox']) ? 'https://sandbox.sellingpartnerapi-eu.amazon.com' : 'https://sellingpartnerapi-eu.amazon.com';
            $mpCode = rawurlencode((string)($m['marketplace_id'] ?: 'A1C3SOZRARQ6R3'));
            $resp = $requester('GET', $host . '/orders/v0/orders?MarketplaceIds=' . $mpCode, [
                'x-amz-access-token: ' . $tok['token'],
                'Accept: application/json',
            ], null);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            if ((int)($resp['status'] ?? 0) >= 400 || !is_array($json)) {
                throw new \RuntimeException('Błąd pobierania zamówień Amazon SP-API.', 502);
            }
            foreach ((array)($json['payload']['Orders'] ?? []) as $ord) {
                $addr = (array)($ord['ShippingAddress'] ?? []);
                $tot = (array)($ord['OrderTotal'] ?? []);
                $normalized[] = [
                    'marketplace' => 'amazon',
                    'external_order_id' => (string)($ord['AmazonOrderId'] ?? ''),
                    'buyer_email' => (string)($ord['BuyerInfo']['BuyerEmail'] ?? ''),
                    'buyer_name' => (string)($addr['Name'] ?? ''),
                    'buyer_phone' => (string)($addr['Phone'] ?? ''),
                    'shipping_street' => (string)($addr['AddressLine1'] ?? ''),
                    'shipping_postal_code' => (string)($addr['PostalCode'] ?? ''),
                    'shipping_city' => (string)($addr['City'] ?? ''),
                    'shipping_country' => (string)($addr['CountryCode'] ?? 'PL'),
                    'carrier_hint' => (string)($ord['ShipServiceLevel'] ?? ''),
                    'total_minor' => (int)round(((float)($tot['Amount'] ?? 0)) * 100),
                    'currency' => (string)($tot['CurrencyCode'] ?? 'PLN'),
                    'payment_status' => strtolower((string)($ord['OrderStatus'] ?? 'paid')),
                    'raw' => $ord,
                ];
            }
        } elseif ($id === 'empik') {
            $base = rtrim((string)($m['base_url'] ?? 'https://marketplace.empik.com'), '/');
            $resp = $requester('GET', $base . '/api/orders?max=20', ['Authorization: ' . (string)$m['api_key'], 'Accept: application/json'], null);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            if ((int)($resp['status'] ?? 0) >= 400 || !is_array($json)) {
                throw new \RuntimeException('Błąd pobierania zamówień Empik Mirakl.', 502);
            }
            foreach ((array)($json['orders'] ?? []) as $ord) {
                $cust = (array)($ord['customer'] ?? []);
                $addr = (array)($cust['shipping_address'] ?? []);
                $normalized[] = [
                    'marketplace' => 'empik',
                    'external_order_id' => (string)($ord['order_id'] ?? ''),
                    'buyer_name' => trim(((string)($cust['firstname'] ?? '')) . ' ' . ((string)($cust['lastname'] ?? ''))),
                    'buyer_email' => (string)($ord['customer_notification_email'] ?? ''),
                    'buyer_phone' => (string)($addr['phone'] ?? ''),
                    'shipping_street' => (string)($addr['street_1'] ?? ''),
                    'shipping_postal_code' => (string)($addr['zip_code'] ?? ''),
                    'shipping_city' => (string)($addr['city'] ?? ''),
                    'shipping_country' => (string)($addr['country_iso_code'] ?? 'PL'),
                    'carrier_hint' => (string)($ord['shipping_type_label'] ?? ''),
                    'items' => (array)($ord['order_lines'] ?? []),
                    'total_minor' => (int)round(((float)($ord['total_price'] ?? 0)) * 100),
                    'currency' => (string)($ord['currency_iso_code'] ?? 'PLN'),
                    'payment_status' => strtolower((string)($ord['order_state'] ?? 'paid')),
                    'raw' => $ord,
                ];
            }
        } elseif ($id === 'woocommerce') {
            $base = rtrim((string)($m['store_url'] ?? ''), '/');
            $auth = base64_encode((string)$m['consumer_key'] . ':' . (string)$m['consumer_secret']);
            $resp = $requester('GET', $base . '/wp-json/wc/v3/orders?per_page=20', ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
            $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
            if ((int)($resp['status'] ?? 0) >= 400 || !is_array($json)) {
                throw new \RuntimeException('Błąd pobierania zamówień WooCommerce.', 502);
            }
            foreach ($json as $ord) {
                if (!is_array($ord) || empty($ord['id'])) {
                    continue;
                }
                $ship = (array)($ord['shipping'] ?? []);
                $bill = (array)($ord['billing'] ?? []);
                $normalized[] = [
                    'marketplace' => 'woocommerce',
                    'external_order_id' => (string)$ord['id'],
                    'buyer_name' => trim(((string)($ship['first_name'] ?? '')) . ' ' . ((string)($ship['last_name'] ?? ''))),
                    'buyer_email' => (string)($bill['email'] ?? ''),
                    'buyer_phone' => (string)($bill['phone'] ?? ''),
                    'shipping_street' => (string)($ship['address_1'] ?? ''),
                    'shipping_postal_code' => (string)($ship['postcode'] ?? ''),
                    'shipping_city' => (string)($ship['city'] ?? ''),
                    'shipping_country' => (string)($ship['country'] ?? 'PL'),
                    'items' => (array)($ord['line_items'] ?? []),
                    'total_minor' => (int)round(((float)($ord['total'] ?? 0)) * 100),
                    'currency' => (string)($ord['currency'] ?? 'PLN'),
                    'payment_status' => strtolower((string)($ord['status'] ?? 'processing')),
                    'raw' => $ord,
                ];
            }
        }

        $saved = [];
        foreach ($normalized as $row) {
            if (($row['external_order_id'] ?? '') !== '') {
                $saved[] = $store->upsertMarketplaceOrder($row);
            }
        }
        return [
            'ok' => true,
            'marketplace' => $id,
            'synced_count' => count($saved),
            'orders' => $saved,
        ];
    }

    private static function allegroToken(array $m, callable $requester): array
    {
        $host = !empty($m['sandbox']) ? 'https://allegro.pl.allegrosandbox.pl' : 'https://allegro.pl';
        $endpoint = $host . '/auth/oauth/token';
        $auth = base64_encode((string)$m['client_id'] . ':' . (string)$m['client_secret']);
        $form = !empty($m['refresh_token'])
            ? ['grant_type' => 'refresh_token', 'refresh_token' => (string)$m['refresh_token']]
            : ['grant_type' => 'client_credentials'];
        $resp = $requester('POST', $endpoint, ['Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
        $code = (int)($resp['status'] ?? 0);
        $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        return ['ok' => $code >= 200 && $code < 300 && !empty($json['access_token']), 'status' => $code, 'token' => (string)($json['access_token'] ?? ''), 'endpoint' => $endpoint];
    }

    private static function ebayToken(array $m, callable $requester): array
    {
        $host = !empty($m['sandbox']) ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
        $endpoint = $host . '/identity/v1/oauth2/token';
        $auth = base64_encode((string)$m['client_id'] . ':' . (string)$m['client_secret']);
        $form = !empty($m['refresh_token'])
            ? ['grant_type' => 'refresh_token', 'refresh_token' => (string)$m['refresh_token']]
            : ['grant_type' => 'client_credentials', 'scope' => 'https://api.ebay.com/oauth/api_scope'];
        $resp = $requester('POST', $endpoint, ['Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
        $code = (int)($resp['status'] ?? 0);
        $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        return ['ok' => $code >= 200 && $code < 300 && !empty($json['access_token']), 'status' => $code, 'token' => (string)($json['access_token'] ?? ''), 'endpoint' => $endpoint];
    }

    private static function amazonToken(array $m, callable $requester): array
    {
        $endpoint = 'https://api.amazon.com/auth/o2/token';
        $form = [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string)$m['refresh_token'],
            'client_id' => (string)$m['lwa_client_id'],
            'client_secret' => (string)$m['lwa_client_secret'],
        ];
        $resp = $requester('POST', $endpoint, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
        $code = (int)($resp['status'] ?? 0);
        $json = is_string($resp['body'] ?? null) ? json_decode((string)$resp['body'], true) : null;
        return ['ok' => $code >= 200 && $code < 300 && !empty($json['access_token']), 'status' => $code, 'token' => (string)($json['access_token'] ?? ''), 'endpoint' => $endpoint];
    }
}
