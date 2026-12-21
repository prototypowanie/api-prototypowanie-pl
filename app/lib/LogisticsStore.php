<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use PDO;
use RuntimeException;

/**
 * SQLite WAL store for shipments and imported marketplace orders.
 */
final class LogisticsStore
{
    public const ALLOWED_SHIPMENT_STATUSES = [
        'draft',
        'created',
        'label_ready',
        'in_transit',
        'delivered',
        'cancelled',
        'failed',
    ];

    public const ALLOWED_FULFILLMENT_STATUSES = [
        'new',
        'ready_for_shipment',
        'shipped',
        'delivered',
        'cancelled',
    ];

    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy logistyki.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS shipments (
    id TEXT PRIMARY KEY,
    intent_id TEXT NOT NULL DEFAULT '',
    marketplace_order_id TEXT NOT NULL DEFAULT '',
    external_order_id TEXT NOT NULL DEFAULT '',
    carrier TEXT NOT NULL,
    service_type TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft',
    tracking_number TEXT NOT NULL DEFAULT '',
    carrier_shipment_id TEXT NOT NULL DEFAULT '',
    target_point TEXT NOT NULL DEFAULT '',
    recipient_name TEXT NOT NULL,
    recipient_email TEXT NOT NULL DEFAULT '',
    recipient_phone TEXT NOT NULL DEFAULT '',
    recipient_street TEXT NOT NULL DEFAULT '',
    recipient_postal_code TEXT NOT NULL DEFAULT '',
    recipient_city TEXT NOT NULL DEFAULT '',
    recipient_country TEXT NOT NULL DEFAULT 'PL',
    weight_grams INTEGER NOT NULL DEFAULT 1000,
    parcel_size TEXT NOT NULL DEFAULT 'small',
    cod_minor INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'PLN',
    label_url TEXT NOT NULL DEFAULT '',
    notes TEXT NOT NULL DEFAULT '',
    raw_response_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS marketplace_orders (
    id TEXT PRIMARY KEY,
    marketplace TEXT NOT NULL,
    external_order_id TEXT NOT NULL,
    buyer_login TEXT NOT NULL DEFAULT '',
    buyer_email TEXT NOT NULL DEFAULT '',
    buyer_name TEXT NOT NULL DEFAULT '',
    buyer_phone TEXT NOT NULL DEFAULT '',
    shipping_street TEXT NOT NULL DEFAULT '',
    shipping_postal_code TEXT NOT NULL DEFAULT '',
    shipping_city TEXT NOT NULL DEFAULT '',
    shipping_country TEXT NOT NULL DEFAULT 'PL',
    pickup_point TEXT NOT NULL DEFAULT '',
    carrier_hint TEXT NOT NULL DEFAULT '',
    items_json TEXT NOT NULL DEFAULT '[]',
    total_minor INTEGER NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'PLN',
    payment_status TEXT NOT NULL DEFAULT 'paid',
    fulfillment_status TEXT NOT NULL DEFAULT 'new',
    shipment_id TEXT NOT NULL DEFAULT '',
    raw_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (marketplace, external_order_id)
);
SQL);
    }

    public function getShipment(string $id): ?array
    {
        if (preg_match('/^shp_[a-f0-9]{16,32}$/', $id) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM shipments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function listShipments(int $limit = 50, ?string $status = null, ?string $carrier = null): array
    {
        $lim = max(1, min(200, $limit));
        $where = [];
        $params = [];
        if ($status !== null && $status !== '') {
            $where[] = 'status = :st';
            $params[':st'] = $status;
        }
        if ($carrier !== null && $carrier !== '') {
            $where[] = 'carrier = :car';
            $params[':car'] = $carrier;
        }
        $sql = 'SELECT * FROM shipments';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY created_at DESC LIMIT :lim';
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function createShipment(array $input): array
    {
        $carrier = strtolower(trim((string)($input['carrier'] ?? 'inpost')));
        if (!in_array($carrier, AdminConfigStore::ALLOWED_SHIPPING_PROVIDERS, true)) {
            throw new RuntimeException('Nieznany przewoźnik: ' . $carrier, 422);
        }
        $recipientName = trim((string)($input['recipient_name'] ?? ''));
        if ($recipientName === '') {
            throw new RuntimeException('Wymagana nazwa odbiorcy przesyłki.', 422);
        }
        $status = strtolower(trim((string)($input['status'] ?? 'draft')));
        if (!in_array($status, self::ALLOWED_SHIPMENT_STATUSES, true)) {
            $status = 'draft';
        }
        $parcelSize = strtolower(trim((string)($input['parcel_size'] ?? 'small')));
        if (!in_array($parcelSize, ['small', 'medium', 'large'], true)) {
            $parcelSize = 'small';
        }
        $weight = max(50, min(100000, (int)($input['weight_grams'] ?? 1000)));
        $codMinor = max(0, (int)($input['cod_minor'] ?? 0));
        $id = 'shp_' . bin2hex(random_bytes(10));
        $now = gmdate('c');

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO shipments (
    id, intent_id, marketplace_order_id, external_order_id, carrier, service_type,
    status, tracking_number, carrier_shipment_id, target_point, recipient_name,
    recipient_email, recipient_phone, recipient_street, recipient_postal_code,
    recipient_city, recipient_country, weight_grams, parcel_size, cod_minor,
    currency, label_url, notes, raw_response_json, created_at, updated_at
) VALUES (
    :id, :iid, :moid, :ext, :car, :srv,
    :st, :trk, :csid, :tpt, :rname,
    :remail, :rphone, :rstr, :rpost,
    :rcity, :rcc, :wt, :psize, :cod,
    :curr, :lurl, :notes, :rjson, :now, :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':iid' => trim((string)($input['intent_id'] ?? '')),
            ':moid' => trim((string)($input['marketplace_order_id'] ?? '')),
            ':ext' => trim((string)($input['external_order_id'] ?? '')),
            ':car' => $carrier,
            ':srv' => trim((string)($input['service_type'] ?? 'inpost_locker_standard')),
            ':st' => $status,
            ':trk' => trim((string)($input['tracking_number'] ?? '')),
            ':csid' => trim((string)($input['carrier_shipment_id'] ?? '')),
            ':tpt' => strtoupper(trim((string)($input['target_point'] ?? ''))),
            ':rname' => substr($recipientName, 0, 200),
            ':remail' => strtolower(trim((string)($input['recipient_email'] ?? ''))),
            ':rphone' => trim((string)($input['recipient_phone'] ?? '')),
            ':rstr' => trim((string)($input['recipient_street'] ?? '')),
            ':rpost' => trim((string)($input['recipient_postal_code'] ?? '')),
            ':rcity' => trim((string)($input['recipient_city'] ?? '')),
            ':rcc' => strtoupper(trim((string)($input['recipient_country'] ?? 'PL'))) ?: 'PL',
            ':wt' => $weight,
            ':psize' => $parcelSize,
            ':cod' => $codMinor,
            ':curr' => strtoupper(trim((string)($input['currency'] ?? 'PLN'))) ?: 'PLN',
            ':lurl' => trim((string)($input['label_url'] ?? '')),
            ':notes' => trim((string)($input['notes'] ?? '')),
            ':rjson' => json_encode($input['raw_response'] ?? new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => $now,
        ]);
        return $this->getShipment($id) ?? throw new RuntimeException('Błąd odczytu przesyłki.', 500);
    }

    public function updateShipment(string $id, array $patch): array
    {
        $cur = $this->getShipment($id);
        if ($cur === null) {
            throw new RuntimeException('Nie znaleziono przesyłki.', 404);
        }
        $sets = [];
        $params = [':id' => $id, ':now' => gmdate('c')];

        if (isset($patch['status'])) {
            $st = strtolower(trim((string)$patch['status']));
            if (!in_array($st, self::ALLOWED_SHIPMENT_STATUSES, true)) {
                throw new RuntimeException('Nieprawidłowy status przesyłki.', 422);
            }
            $sets[] = 'status = :st';
            $params[':st'] = $st;
        }
        foreach (['tracking_number', 'carrier_shipment_id', 'label_url', 'notes', 'target_point'] as $col) {
            if (array_key_exists($col, $patch)) {
                $sets[] = "{$col} = :{$col}";
                $params[":{$col}"] = trim((string)$patch[$col]);
            }
        }
        if (array_key_exists('raw_response', $patch)) {
            $sets[] = 'raw_response_json = :rjson';
            $params[':rjson'] = json_encode($patch['raw_response'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        }
        if ($sets === []) {
            return $cur;
        }
        $sets[] = 'updated_at = :now';
        $sql = 'UPDATE shipments SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $this->getShipment($id) ?? $cur;
    }

    public function getMarketplaceOrder(string $id): ?array
    {
        if (preg_match('/^mpo_[a-f0-9]{16,32}$/', $id) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM marketplace_orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function listMarketplaceOrders(int $limit = 50, ?string $marketplace = null): array
    {
        $lim = max(1, min(200, $limit));
        $sql = 'SELECT * FROM marketplace_orders';
        if ($marketplace !== null && $marketplace !== '') {
            $sql .= ' WHERE marketplace = :mp';
        }
        $sql .= ' ORDER BY updated_at DESC LIMIT :lim';
        $stmt = $this->pdo->prepare($sql);
        if ($marketplace !== null && $marketplace !== '') {
            $stmt->bindValue(':mp', strtolower($marketplace), PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function upsertMarketplaceOrder(array $input): array
    {
        $mp = strtolower(trim((string)($input['marketplace'] ?? '')));
        if (!in_array($mp, AdminConfigStore::ALLOWED_MARKETPLACES, true)) {
            throw new RuntimeException('Nieznana platforma marketplace: ' . $mp, 422);
        }
        $extId = trim((string)($input['external_order_id'] ?? ''));
        if ($extId === '') {
            throw new RuntimeException('Wymagany external_order_id zamówienia marketplace.', 422);
        }
        $now = gmdate('c');
        $fulfillment = strtolower(trim((string)($input['fulfillment_status'] ?? 'new')));
        if (!in_array($fulfillment, self::ALLOWED_FULFILLMENT_STATUSES, true)) {
            $fulfillment = 'new';
        }

        $check = $this->pdo->prepare('SELECT id FROM marketplace_orders WHERE marketplace = :mp AND external_order_id = :ext LIMIT 1');
        $check->execute([':mp' => $mp, ':ext' => $extId]);
        $existingId = $check->fetchColumn();
        $id = is_string($existingId) && $existingId !== '' ? $existingId : ('mpo_' . bin2hex(random_bytes(10)));

        $itemsJson = json_encode($input['items'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        $rawJson = json_encode($input['raw'] ?? new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO marketplace_orders (
    id, marketplace, external_order_id, buyer_login, buyer_email, buyer_name, buyer_phone,
    shipping_street, shipping_postal_code, shipping_city, shipping_country,
    pickup_point, carrier_hint, items_json, total_minor, currency,
    payment_status, fulfillment_status, raw_json, created_at, updated_at
) VALUES (
    :id, :mp, :ext, :login, :email, :bname, :phone,
    :street, :post, :city, :cc,
    :point, :chint, :items, :tot, :curr,
    :pst, :fst, :raw, :now, :now
)
ON CONFLICT(marketplace, external_order_id) DO UPDATE SET
    buyer_login = excluded.buyer_login,
    buyer_email = excluded.buyer_email,
    buyer_name = excluded.buyer_name,
    buyer_phone = excluded.buyer_phone,
    shipping_street = excluded.shipping_street,
    shipping_postal_code = excluded.shipping_postal_code,
    shipping_city = excluded.shipping_city,
    shipping_country = excluded.shipping_country,
    pickup_point = excluded.pickup_point,
    carrier_hint = excluded.carrier_hint,
    items_json = excluded.items_json,
    total_minor = excluded.total_minor,
    currency = excluded.currency,
    payment_status = excluded.payment_status,
    raw_json = excluded.raw_json,
    updated_at = excluded.updated_at
SQL);
        $stmt->execute([
            ':id' => $id,
            ':mp' => $mp,
            ':ext' => $extId,
            ':login' => trim((string)($input['buyer_login'] ?? '')),
            ':email' => strtolower(trim((string)($input['buyer_email'] ?? ''))),
            ':bname' => trim((string)($input['buyer_name'] ?? '')),
            ':phone' => trim((string)($input['buyer_phone'] ?? '')),
            ':street' => trim((string)($input['shipping_street'] ?? '')),
            ':post' => trim((string)($input['shipping_postal_code'] ?? '')),
            ':city' => trim((string)($input['shipping_city'] ?? '')),
            ':cc' => strtoupper(trim((string)($input['shipping_country'] ?? 'PL'))) ?: 'PL',
            ':point' => strtoupper(trim((string)($input['pickup_point'] ?? ''))),
            ':chint' => trim((string)($input['carrier_hint'] ?? '')),
            ':items' => $itemsJson,
            ':tot' => max(0, (int)($input['total_minor'] ?? 0)),
            ':curr' => strtoupper(trim((string)($input['currency'] ?? 'PLN'))) ?: 'PLN',
            ':pst' => trim((string)($input['payment_status'] ?? 'paid')),
            ':fst' => $fulfillment,
            ':raw' => $rawJson,
            ':now' => $now,
        ]);
        return $this->getMarketplaceOrder($id) ?? throw new RuntimeException('Błąd zapisu zamówienia marketplace.', 500);
    }

    public function linkShipmentToOrder(string $orderId, string $shipmentId, string $fulfillmentStatus = 'ready_for_shipment'): ?array
    {
        $order = $this->getMarketplaceOrder($orderId);
        if ($order === null) {
            return null;
        }
        $fst = in_array($fulfillmentStatus, self::ALLOWED_FULFILLMENT_STATUSES, true) ? $fulfillmentStatus : 'ready_for_shipment';
        $stmt = $this->pdo->prepare('UPDATE marketplace_orders SET shipment_id = :sid, fulfillment_status = :fst, updated_at = :now WHERE id = :id');
        $stmt->execute([
            ':sid' => $shipmentId,
            ':fst' => $fst,
            ':now' => gmdate('c'),
            ':id' => $orderId,
        ]);
        return $this->getMarketplaceOrder($orderId);
    }
}
