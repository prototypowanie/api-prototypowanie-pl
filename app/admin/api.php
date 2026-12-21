<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/GeoRouter.php';
require_once $libDir . '/RouterStore.php';
require_once $libDir . '/AdminAuth.php';
require_once $libDir . '/AdminConfigStore.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\AdminConfigStore;
use Prototypowanie\PayRouter\RouterConfig;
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
            'service' => 'admin-prototypowanie-pl',
            'issuer' => AdminAuth::REQUIRED_ISSUER,
            'allowed_email' => AdminAuth::ALLOWED_ADMIN_EMAIL,
            'auth_required' => true,
        ]);
    }
    if ($op === 'auth/login' && $method === 'GET') {
        AdminAuth::beginLogin($cfg);
    }
    if ($op === 'auth/callback' && $method === 'GET') {
        AdminAuth::handleCallback($cfg, $_GET);
        header('Location: /', true, 302);
        exit;
    }
    if ($op === 'session' && $method === 'GET') {
        $actor = AdminAuth::actor($cfg);
        $allowed = $actor !== null && AdminAuth::isAllowedEmail((string)$actor['email']);
        $sendJson(200, [
            'ok' => true,
            'authenticated' => $actor !== null,
            'authorized' => $allowed,
            'email' => $actor['email'] ?? null,
            'allowed_email' => AdminAuth::ALLOWED_ADMIN_EMAIL,
            'csrf' => AdminAuth::csrfToken(),
        ]);
    }
    if ($op === 'auth/logout' && $method === 'POST') {
        AdminAuth::requireCsrf();
        AdminAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    $actor = AdminAuth::requireAdmin($cfg);
    $store = new RouterStore((string)$cfg['db_path']);

    if ($op === 'admin/state' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'actor' => $actor, 'state' => AdminConfigStore::publicState($cfg, $store)]);
    }

    if ($op === 'admin/providers' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $providersIn = is_array($body['providers'] ?? null) ? $body['providers'] : [];
        $companyIn = is_array($body['company_providers'] ?? null) ? $body['company_providers'] : [];
        $nextCfg = AdminConfigStore::saveProviders($cfg, $providersIn, $companyIn);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($nextCfg, $store)]);
    }

    if ($op === 'admin/routing' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $body = json_decode($raw, true);
        if (!is_array($body) || !is_array($body['regions'] ?? null)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane pole regions (tablica regionów).']);
        }
        AdminConfigStore::saveRoutingRules($cfg, $body['regions']);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($cfg, $store)]);
    }

    if ($op === 'admin/routing/reset' && $method === 'POST') {
        AdminAuth::requireCsrf();
        AdminConfigStore::resetRoutingRules($cfg);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($cfg, $store)]);
    }

    if ($op === 'admin/intents/mark-paid' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 16384);
        $body = json_decode($raw, true);
        $intentId = trim((string)($body['intent_id'] ?? ''));
        $provider = trim((string)($body['provider'] ?? 'bank_transfer'));
        $ref = trim((string)($body['provider_reference'] ?? 'ADMIN-MANUAL')) ?: 'ADMIN-MANUAL';
        if ($intentId === '') {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagany intent_id.']);
        }
        $updated = $store->markSettled(
            $intentId,
            $provider,
            $provider !== 'sandbox',
            $ref,
            'admin:' . (string)$actor['email'] . ':' . gmdate('c') . ':' . bin2hex(random_bytes(4)),
            ['settled_by' => (string)$actor['email'], 'note' => (string)($body['note'] ?? '')]
        );
        $sendJson(200, ['ok' => true, 'intent' => $updated, 'state' => AdminConfigStore::publicState($cfg, $store)]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API panelu admina.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
