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
require_once $libDir . '/RouterCheckout.php';
require_once $libDir . '/CompanyCacheStore.php';
require_once $libDir . '/CompanyLookupRouter.php';
require_once $libDir . '/AdminAuth.php';
require_once $libDir . '/AdminConfigStore.php';
require_once $libDir . '/PaymentEndpointTester.php';
require_once $libDir . '/LogisticsStore.php';
require_once $libDir . '/LogisticsConnector.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\AdminConfigStore;
use Prototypowanie\PayRouter\LogisticsConnector;
use Prototypowanie\PayRouter\LogisticsStore;
use Prototypowanie\PayRouter\PaymentEndpointTester;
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

$readJsonBody = static function (): array {
    $raw = (string)file_get_contents('php://input', false, null, 0, 131072);
    if (trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new \RuntimeException('Wymagane poprawne ciało JSON.', 400);
    }
    return $decoded;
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
    $logistics = new LogisticsStore((string)$cfg['db_path']);

    if ($op === 'admin/state' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'actor' => $actor, 'state' => AdminConfigStore::publicState($cfg, $store, $logistics)]);
    }

    if ($op === 'admin/providers' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $providersIn = is_array($body['providers'] ?? null) ? $body['providers'] : [];
        $companyIn = is_array($body['company_providers'] ?? null) ? $body['company_providers'] : [];
        $nextCfg = AdminConfigStore::saveProviders($cfg, $providersIn, $companyIn);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($nextCfg, $store, $logistics)]);
    }

    if ($op === 'admin/routing' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        if (!is_array($body['regions'] ?? null)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane pole regions (tablica regionów).']);
        }
        AdminConfigStore::saveRoutingRules($cfg, $body['regions']);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($cfg, $store, $logistics)]);
    }

    if ($op === 'admin/routing/reset' && $method === 'POST') {
        AdminAuth::requireCsrf();
        AdminConfigStore::resetRoutingRules($cfg);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($cfg, $store, $logistics)]);
    }

    if ($op === 'admin/intents/mark-paid' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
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
        $sendJson(200, ['ok' => true, 'intent' => $updated, 'state' => AdminConfigStore::publicState($cfg, $store, $logistics)]);
    }

    // Payment endpoint & PSP testing
    if ($op === 'admin/tests/provider' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $provId = trim((string)($body['provider'] ?? ''));
        if ($provId === '' || $provId === 'all') {
            $results = [];
            foreach (AdminConfigStore::ALLOWED_PROVIDERS as $pid) {
                $results[$pid] = PaymentEndpointTester::probeProvider($pid, $cfg);
            }
            $sendJson(200, ['ok' => true, 'results' => $results]);
        }
        $probe = PaymentEndpointTester::probeProvider($provId, $cfg);
        $sendJson(200, ['ok' => true, 'probe' => $probe]);
    }

    if ($op === 'admin/tests/endpoint' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $testType = trim((string)($body['test_type'] ?? 'healthz'));
        $params = is_array($body['params'] ?? null) ? $body['params'] : $body;
        $report = PaymentEndpointTester::runEndpointTest($testType, $params, $cfg, $store);
        $sendJson(200, [
            'ok' => true,
            'report' => $report,
            'state' => AdminConfigStore::publicState($cfg, $store, $logistics),
        ]);
    }

    // Shipping / Carriers & Shipments
    if ($op === 'admin/shipping/providers' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $in = is_array($body['shipping_providers'] ?? null) ? $body['shipping_providers'] : [];
        $nextCfg = AdminConfigStore::saveShippingProviders($cfg, $in);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($nextCfg, $store, $logistics)]);
    }

    if ($op === 'admin/shipping/probe' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $carrierId = trim((string)($body['carrier'] ?? 'inpost'));
        $probe = LogisticsConnector::probeCarrier($carrierId, $cfg);
        $sendJson(200, ['ok' => true, 'probe' => $probe]);
    }

    if ($op === 'admin/shipments' && $method === 'GET') {
        $statusFilter = isset($_GET['status']) ? trim((string)$_GET['status']) : null;
        $carrierFilter = isset($_GET['carrier']) ? trim((string)$_GET['carrier']) : null;
        $sendJson(200, [
            'ok' => true,
            'shipments' => $logistics->listShipments(100, $statusFilter, $carrierFilter),
        ]);
    }

    if ($op === 'admin/shipments/create' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $shipment = $logistics->createShipment($body);
        $dispatchError = null;
        if (!empty($body['dispatch_live']) && (string)$shipment['carrier'] === 'inpost') {
            try {
                $res = LogisticsConnector::dispatchInPostShipment($shipment, $cfg);
                $shipment = $logistics->updateShipment((string)$shipment['id'], [
                    'status' => $res['status'],
                    'tracking_number' => $res['tracking_number'],
                    'carrier_shipment_id' => $res['carrier_shipment_id'],
                    'label_url' => $res['label_url'],
                    'raw_response' => $res['raw'],
                ]);
            } catch (\Throwable $e) {
                $dispatchError = $e->getMessage();
            }
        }
        $mpOrderId = trim((string)($body['marketplace_order_id'] ?? ''));
        if ($mpOrderId !== '') {
            $fStatus = !empty($shipment['tracking_number']) ? 'shipped' : 'ready_for_shipment';
            $logistics->linkShipmentToOrder($mpOrderId, (string)$shipment['id'], $fStatus);
        }
        $sendJson(200, [
            'ok' => true,
            'shipment' => $shipment,
            'dispatch_error' => $dispatchError,
            'state' => AdminConfigStore::publicState($cfg, $store, $logistics),
        ]);
    }

    if ($op === 'admin/shipments/update' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $id = trim((string)($body['id'] ?? ''));
        if ($id === '') {
            $sendJson(422, ['ok' => false, 'error' => 'Wymagane id przesyłki.']);
        }
        $shipment = $logistics->updateShipment($id, $body);
        if (!empty($body['dispatch_live']) && (string)$shipment['carrier'] === 'inpost') {
            $res = LogisticsConnector::dispatchInPostShipment($shipment, $cfg);
            $shipment = $logistics->updateShipment($id, [
                'status' => $res['status'],
                'tracking_number' => $res['tracking_number'],
                'carrier_shipment_id' => $res['carrier_shipment_id'],
                'label_url' => $res['label_url'],
                'raw_response' => $res['raw'],
            ]);
        }
        if (!empty($shipment['marketplace_order_id']) && !empty($shipment['tracking_number'])) {
            $logistics->linkShipmentToOrder((string)$shipment['marketplace_order_id'], $id, 'shipped');
        }
        $sendJson(200, [
            'ok' => true,
            'shipment' => $shipment,
            'state' => AdminConfigStore::publicState($cfg, $store, $logistics),
        ]);
    }

    // Marketplaces
    if ($op === 'admin/marketplaces/providers' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $in = is_array($body['marketplaces'] ?? null) ? $body['marketplaces'] : [];
        $nextCfg = AdminConfigStore::saveMarketplaces($cfg, $in);
        $sendJson(200, ['ok' => true, 'state' => AdminConfigStore::publicState($nextCfg, $store, $logistics)]);
    }

    if ($op === 'admin/marketplaces/probe' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $mpId = trim((string)($body['marketplace'] ?? 'allegro'));
        $probe = LogisticsConnector::probeMarketplace($mpId, $cfg);
        $sendJson(200, ['ok' => true, 'probe' => $probe]);
    }

    if ($op === 'admin/marketplaces/sync' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $mpId = trim((string)($body['marketplace'] ?? 'allegro'));
        $sync = LogisticsConnector::syncMarketplaceOrders($mpId, $cfg, $logistics);
        $sendJson(200, [
            'ok' => true,
            'sync' => $sync,
            'state' => AdminConfigStore::publicState($cfg, $store, $logistics),
        ]);
    }

    if ($op === 'admin/marketplaces/orders/create' && $method === 'POST') {
        AdminAuth::requireCsrf();
        $body = $readJsonBody();
        $order = $logistics->upsertMarketplaceOrder($body);
        $sendJson(200, [
            'ok' => true,
            'order' => $order,
            'state' => AdminConfigStore::publicState($cfg, $store, $logistics),
        ]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API panelu admina.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
