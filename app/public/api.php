<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/GeoRouter.php';
require_once $libDir . '/RouterStore.php';
require_once $libDir . '/RouterCrypto.php';
require_once $libDir . '/CompanyCacheStore.php';
require_once $libDir . '/CompanyLookupRouter.php';
require_once $libDir . '/OfferRegistryStore.php';

use Prototypowanie\PayRouter\CompanyCacheStore;
use Prototypowanie\PayRouter\CompanyLookupRouter;
use Prototypowanie\PayRouter\GeoRouter;
use Prototypowanie\PayRouter\OfferRegistryStore;
use Prototypowanie\PayRouter\RouterConfig;
use Prototypowanie\PayRouter\RouterCrypto;
use Prototypowanie\PayRouter\RouterStore;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = RouterConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $sendJson(200, [
            'ok' => true,
            'service' => 'api-prototypowanie-pl',
            'schema' => 'prototypowanie.pay-router/v1',
            'entity' => 'prototypowanie.pl',
            'registered_channels_count' => count(RouterConfig::registry($cfg)),
        ]);
    }

    if ($op === 'channels' && $method === 'GET') {
        $channels = [];
        foreach (RouterConfig::registry($cfg) as $ch) {
            $channels[] = [
                'channel_id' => $ch['channel_id'],
                'repo' => $ch['org'] . '/' . $ch['repo'],
                'domain' => $ch['domain'],
                'personauth_client_id' => $ch['personauth_client_id'],
                'modes' => $ch['modes'],
                'currency' => $ch['currency'],
            ];
        }
        $sendJson(200, ['ok' => true, 'channels' => $channels]);
    }

    if ($op === 'openapi' && $method === 'GET') {
        $sendJson(200, [
            'openapi' => '3.1.0',
            'info' => ['title' => 'api.prototypowanie.pl Geo-Router Payment API', 'version' => '1.0.0'],
            'paths' => [
                '/api.php?op=healthz' => ['get' => ['summary' => 'Router health & entity identity']],
                '/api.php?op=channels' => ['get' => ['summary' => 'Registered pay-[domena]-com channels']],
                '/api.php?op=route' => ['post' => ['summary' => 'Resolve geo-location entity, VAT, and PSP order']],
                '/api.php?op=company/providers' => ['get' => ['summary' => 'Inspect NIP/VAT-UE source quotas and circuit-breaker health']],
                '/api.php?op=company/lookup' => ['post' => ['summary' => 'Cached multi-source NIP / VAT-UE lookup (HMAC)']],
                '/api.php?op=offers/list' => ['get' => ['summary' => 'Central registry of all channel offers and prices']],
                '/api.php?op=offers/channel' => ['get' => ['summary' => 'Single channel offers and prices for thin client']],
                '/api.php?op=admin/offers/upsert' => ['post' => ['summary' => 'Create/update channel plan price or metadata (admin token)']],
                '/api.php?op=admin/offers/sync-from-saas' => ['post' => ['summary' => 'Check/apply price drift from SaaS catalog URL (admin token)']],
                '/api.php?op=admin/offers/export-registry' => ['get' => ['summary' => 'Export canonical channels.registry.json snapshot (admin token)']],
                '/api.php?op=intents/create' => ['post' => ['summary' => 'Create routed payment or subscription intent (HMAC)']],
                '/api.php?op=intents/status' => ['get' => ['summary' => 'Fetch routed intent status (HMAC)']],
                '/api.php?op=subscriptions/cancel' => ['post' => ['summary' => 'Cancel routed subscription (HMAC)']],
                '/api.php?op=webhooks/stripe' => ['post' => ['summary' => 'Stripe webhook verifier (raw body)']],
                '/api.php?op=webhooks/przelewy24' => ['post' => ['summary' => 'Przelewy24 webhook verifier (SHA-384)']],
            ],
        ]);
    }

    if ($op === 'route') {
        if ($method !== 'POST' && $method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST lub GET.']);
        }
        $body = [];
        if ($method === 'POST') {
            $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        } else {
            $body = $_GET;
        }
        $country = (string)($body['country'] ?? '');
        $mode = (string)($body['mode'] ?? 'payment');
        $currency = (string)($body['currency'] ?? '');
        $vatId = (string)($body['vat_id'] ?? '');
        $route = GeoRouter::resolve($country, $mode, $currency, $vatId, $cfg, $_SERVER);
        $sendJson(200, ['ok' => true, 'route' => $route]);
    }

    if ($op === 'company/providers' && $method === 'GET') {
        $companyCache = new CompanyCacheStore((string)$cfg['company_db_path']);
        $sendJson(200, [
            'ok' => true,
            'providers' => CompanyLookupRouter::providerStatuses($cfg, $companyCache),
            'cache_stats' => $companyCache->cacheStats(time()),
        ]);
    }

    if ($op === 'offers/list' && $method === 'GET') {
        header('Access-Control-Allow-Origin: *');
        $offers = new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));
        $chFilter = trim((string)($_GET['channel'] ?? ''));
        $items = $offers->listChannels($chFilter !== '' ? $chFilter : null, false);
        $sendJson(200, [
            'ok' => true,
            'schema' => 'prototypowanie.offer-registry/v1',
            'channels_count' => count($items),
            'channels' => $items,
        ]);
    }

    if ($op === 'offers/channel' && $method === 'GET') {
        header('Access-Control-Allow-Origin: *');
        $cid = trim((string)($_GET['channel'] ?? ''));
        if ($cid === '') {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagany parametr channel.']);
        }
        $offers = new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));
        $ch = $offers->getChannel($cid, false);
        if ($ch === null) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono kanału ofertowego.']);
        }
        $sendJson(200, ['ok' => true, 'channel' => $ch]);
    }

    if (str_starts_with($op, 'admin/offers/')) {
        $expectedToken = (string)($cfg['admin_token'] ?? '');
        $providedToken = (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '');
        if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            $sendJson(403, ['ok' => false, 'error' => 'Wymagany poprawny nagłówek X-Admin-Token.']);
        }
        $actor = trim((string)($_SERVER['HTTP_X_ADMIN_ACTOR'] ?? 'admin-api'));
        $offers = new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));

        if ($op === 'admin/offers/export-registry' && $method === 'GET') {
            $sendJson(200, ['ok' => true] + $offers->exportCanonicalRegistry($cfg));
        }
        if ($op === 'admin/offers/audit' && $method === 'GET') {
            $sendJson(200, ['ok' => true, 'items' => $offers->auditLog((int)($_GET['limit'] ?? 50))]);
        }
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        if ($op === 'admin/offers/upsert') {
            $cid = trim((string)($body['channel_id'] ?? ''));
            if (!empty($body['channel']) && is_array($body['channel'])) {
                $offers->upsertChannelMeta($cid, $body['channel'], $actor);
            }
            $plan = null;
            if (!empty($body['plan']) && is_array($body['plan'])) {
                $plan = $offers->upsertPlan($cid, $body['plan'], $actor, 'admin');
            }
            $sendJson(200, ['ok' => true, 'channel' => $offers->getChannel($cid, true), 'plan' => $plan]);
        }
        if ($op === 'admin/offers/delete') {
            $cid = trim((string)($body['channel_id'] ?? ''));
            $pid = trim((string)($body['plan_id'] ?? ''));
            $plan = $offers->deletePlan($cid, $pid, $actor);
            $sendJson(200, ['ok' => true, 'plan' => $plan]);
        }
        if ($op === 'admin/offers/sync-from-saas') {
            $cid = trim((string)($body['channel_id'] ?? ''));
            $apply = !empty($body['apply']);
            if ($cid !== '') {
                $res = $offers->syncFromSaas($cid, $cfg, $actor, $apply);
                $sendJson(200, ['ok' => true, 'results' => [$res]]);
            }
            $results = [];
            foreach ($offers->listChannels(null, false) as $c) {
                if (!empty($c['saas_catalog_url'])) {
                    $results[] = $offers->syncFromSaas($c['channel_id'], $cfg, $actor, $apply);
                }
            }
            $sendJson(200, ['ok' => true, 'results' => $results]);
        }
        $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja admin/offers.']);
    }

    if ($op === 'company/lookup') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
        RouterCrypto::verifyChannelRequest($_SERVER, $raw, $cfg['channels']);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $companyCache = new CompanyCacheStore((string)$cfg['company_db_path']);
        $company = CompanyLookupRouter::lookup(
            (string)($body['nip'] ?? ''),
            (string)($body['country'] ?? 'PL'),
            $cfg,
            $companyCache,
            !empty($body['refresh'])
        );
        $sendJson(200, ['ok' => true, 'company' => $company]);
    }

    $store = new RouterStore((string)$cfg['db_path']);

    if ($op === 'intents/create') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $channel = RouterCrypto::verifyChannelRequest($_SERVER, $raw, $cfg['channels']);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $route = GeoRouter::resolve(
            (string)($body['buyer_country'] ?? ''),
            (string)($body['mode'] ?? 'payment'),
            (string)($body['currency'] ?? ''),
            (string)($body['buyer_vat_id'] ?? ''),
            $cfg,
            $_SERVER
        );
        $intent = $store->createIntent($body, $channel, $route);
        $sendJson(200, ['ok' => true, 'intent' => $intent, 'route' => $route]);
    }

    if ($op === 'intents/status') {
        if ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET.']);
        }
        $id = trim((string)($_GET['id'] ?? ''));
        $channel = RouterCrypto::verifyChannelRequest($_SERVER, 'GET:' . $id, $cfg['channels']);
        $intent = $store->getIntent($id);
        if ($intent === null || (string)$intent['channel_id'] !== (string)$channel['channel_id']) {
            $sendJson(404, ['ok' => false, 'error' => 'Nie znaleziono intencji płatności.']);
        }
        $sendJson(200, ['ok' => true, 'intent' => $intent]);
    }

    if ($op === 'subscriptions/cancel') {
        if ($method !== 'POST') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
        $channel = RouterCrypto::verifyChannelRequest($_SERVER, $raw, $cfg['channels']);
        $body = json_decode($raw, true);
        if (!is_array($body) || empty($body['intent_id'])) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagany intent_id.']);
        }
        $updated = $store->cancelSubscription((string)$channel['channel_id'], (string)$body['intent_id']);
        $sendJson(200, ['ok' => true, 'intent' => $updated]);
    }

    if ($op === 'webhooks/stripe' && $method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
        $secret = (string)($cfg['providers']['stripe']['webhook_secret'] ?? '');
        if (!RouterCrypto::verifyStripeSignature($raw, (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) {
            $sendJson(403, ['ok' => false, 'error' => 'Nieprawidłowy podpis Stripe.']);
        }
        $ev = json_decode($raw, true);
        $obj = is_array($ev['data']['object'] ?? null) ? $ev['data']['object'] : [];
        $intentId = (string)($obj['metadata']['router_intent_id'] ?? $obj['client_reference_id'] ?? '');
        if ($intentId === '') {
            $sendJson(200, ['ok' => true, 'ignored' => true]);
        }
        $updated = $store->markSettled($intentId, 'stripe', !empty($ev['livemode']), (string)($obj['id'] ?? 'stripe'), 'stripe:' . (string)($ev['id'] ?? $intentId), $ev);
        $sendJson(200, ['ok' => true, 'intent' => $updated]);
    }

    if ($op === 'webhooks/przelewy24' && $method === 'POST') {
        $raw = (string)file_get_contents('php://input', false, null, 0, 262144);
        $payload = json_decode($raw, true);
        $crc = (string)($cfg['providers']['przelewy24']['crc'] ?? '');
        if (!is_array($payload) || !RouterCrypto::verifyP24Signature($payload, $crc)) {
            $sendJson(403, ['ok' => false, 'error' => 'Nieprawidłowy podpis P24.']);
        }
        $intentId = (string)($payload['sessionId'] ?? '');
        $updated = $store->markSettled($intentId, 'przelewy24', empty($cfg['providers']['przelewy24']['sandbox']), 'P24-' . (string)($payload['orderId'] ?? ''), 'p24:' . (string)($payload['orderId'] ?? $intentId), $payload);
        $sendJson(200, ['ok' => true, 'intent' => $updated]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API routera.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
