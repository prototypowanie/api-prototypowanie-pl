<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/OfferRegistryStore.php';
require_once $libDir . '/AdminAuth.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\OfferRegistryStore;
use Prototypowanie\PayRouter\RouterConfig;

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
        $sendJson(200, ['ok' => true, 'service' => 'admin-prototypowanie-pl', 'schema' => 'prototypowanie.offer-admin/v1']);
    }

    if ($op === 'auth/login' && $method === 'GET') {
        AdminAuth::beginLogin($cfg);
    }

    if ($op === 'auth/logout' && $method === 'POST') {
        AdminAuth::requireCsrf();
        AdminAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    $actor = AdminAuth::requireAdmin($cfg);
    $offers = new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));

    if ($op === 'offers/list' && $method === 'GET') {
        $chFilter = trim((string)($_GET['channel'] ?? ''));
        $items = $offers->listChannels($chFilter !== '' ? $chFilter : null, true);
        $sendJson(200, [
            'ok' => true,
            'actor' => $actor['email'],
            'channels_count' => count($items),
            'channels' => $items,
        ]);
    }

    if ($op === 'offers/audit' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'items' => $offers->auditLog((int)($_GET['limit'] ?? 50))]);
    }

    if ($op === 'offers/export' && $method === 'GET') {
        $sendJson(200, ['ok' => true] + $offers->exportCanonicalRegistry($cfg));
    }

    if ($method !== 'POST') {
        $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda POST.']);
    }
    if (empty($cfg['allow_loopback_urls']) || getenv('PROTOTYPOWANIE_ADMIN_TEST_ACTOR_EMAIL') === false) {
        AdminAuth::requireCsrf();
    }

    $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
    }

    if ($op === 'offers/upsert') {
        $cid = trim((string)($body['channel_id'] ?? ''));
        if (!empty($body['channel']) && is_array($body['channel'])) {
            $offers->upsertChannelMeta($cid, $body['channel'], $actor['email']);
        }
        $plan = null;
        if (!empty($body['plan']) && is_array($body['plan'])) {
            $plan = $offers->upsertPlan($cid, $body['plan'], $actor['email'], 'admin');
        }
        $sendJson(200, ['ok' => true, 'channel' => $offers->getChannel($cid, true), 'plan' => $plan]);
    }

    if ($op === 'offers/delete') {
        $plan = $offers->deletePlan((string)($body['channel_id'] ?? ''), (string)($body['plan_id'] ?? ''), $actor['email']);
        $sendJson(200, ['ok' => true, 'plan' => $plan]);
    }

    if ($op === 'offers/sync-from-saas') {
        $cid = trim((string)($body['channel_id'] ?? ''));
        $apply = !empty($body['apply']);
        if ($cid !== '') {
            $res = $offers->syncFromSaas($cid, $cfg, $actor['email'], $apply);
            $sendJson(200, ['ok' => true, 'results' => [$res]]);
        }
        $results = [];
        foreach ($offers->listChannels(null, false) as $c) {
            if (!empty($c['saas_catalog_url'])) {
                $results[] = $offers->syncFromSaas($c['channel_id'], $cfg, $actor['email'], $apply);
            }
        }
        $sendJson(200, ['ok' => true, 'results' => $results]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja admin API.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
