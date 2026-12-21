<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/GeoRouter.php';
require_once $libDir . '/CompanyCacheStore.php';
require_once $libDir . '/CompanyLookupRouter.php';

use Prototypowanie\PayRouter\CompanyCacheStore;
use Prototypowanie\PayRouter\CompanyLookupRouter;
use Prototypowanie\PayRouter\GeoRouter;
use Prototypowanie\PayRouter\RouterConfig;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    $cfg = RouterConfig::load();
    $rules = GeoRouter::loadRules($cfg);
    $channels = RouterConfig::registry($cfg);
    $companyCache = new CompanyCacheStore((string)$cfg['company_db_path']);
    $companyProviders = CompanyLookupRouter::providerStatuses($cfg, $companyCache);

    $companyRows = '';
    foreach ($companyProviders as $cp) {
        $cpId = $h((string)($cp['id'] ?? ''));
        $cpState = !empty($cp['enabled']) && !empty($cp['configured']) ? 'READY' : (!empty($cp['enabled']) ? 'NO_KEY' : 'DISABLED');
        $cpQuota = ((int)($cp['daily_limit'] ?? 0) > 0) ? ((int)$cp['day_count'] . ' / ' . (int)$cp['daily_limit']) : 'unlimited';
        $cpCircuit = !empty($cp['circuit_open']) ? 'OPEN' : 'CLOSED';
        $companyRows .= "<tr><td class=\"mono\">{$cpId}</td><td>{$cpState}</td><td class=\"mono\">{$cpQuota}</td><td class=\"mono\">{$cpCircuit}</td></tr>";
    }

    $regionRows = '';
    foreach ($rules['regions'] as $r) {
        $id = $h((string)($r['id'] ?? ''));
        $entity = $h((string)($r['billing_entity']['legal_name'] ?? ''));
        $curr = $h((string)($r['default_currency'] ?? ''));
        $vat = $h((string)($r['vat_rule'] ?? ''));
        $payOrder = $h(implode(' → ', (array)($r['provider_order']['payment'] ?? [])));
        $subOrder = $h(implode(' → ', (array)($r['provider_order']['subscription'] ?? [])));
        $regionRows .= "<tr><td><strong>{$id}</strong></td><td>{$entity}</td><td>{$curr}</td><td>{$vat}</td><td class=\"mono\">{$payOrder}</td><td class=\"mono\">{$subOrder}</td></tr>";
    }

    $channelRows = '';
    foreach ($channels as $ch) {
        $dom = $h((string)$ch['domain']);
        $repo = $h((string)$ch['org'] . '/' . (string)$ch['repo']);
        $modes = $h(implode(', ', (array)($ch['modes'] ?? [])));
        $curr = $h((string)($ch['currency'] ?? 'PLN'));
        $cid = $h((string)($ch['personauth_client_id'] ?? ''));
        $channelRows .= "<tr><td class=\"mono\">https://{$dom}</td><td class=\"mono\">{$repo}</td><td>{$modes}</td><td>{$curr}</td><td class=\"mono\">{$cid}</td></tr>";
    }

    echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>api.prototypowanie.pl — Centralny Geo-Router Płatności i Subskrypcji</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1100px 550px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); line-height:1.55; padding:32px 20px 60px; }
    .wrap { max-width:1140px; margin:0 auto; }
    a { color:var(--acc); text-decoration:none; } a:hover { text-decoration:underline; }
    .pill { display:inline-block; padding:4px 12px; border-radius:999px; border:1px solid var(--border); color:var(--ok); font-size:0.8rem; font-weight:700; margin-bottom:10px; }
    h1 { font-size:2rem; margin-bottom:8px; }
    h2 { font-size:1.2rem; margin:26px 0 10px; }
    .sub { color:var(--muted); margin-bottom:18px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:22px; overflow-x:auto; margin-bottom:20px; }
    table { width:100%; border-collapse:collapse; font-size:0.88rem; }
    th, td { text-align:left; padding:10px 12px; border-bottom:1px solid var(--border); }
    th { color:var(--muted); font-size:0.76rem; text-transform:uppercase; }
    tr:last-child td { border-bottom:none; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.8rem; }
    .links { display:flex; gap:14px; flex-wrap:wrap; margin-bottom:20px; }
    .btn { display:inline-block; padding:8px 14px; border-radius:8px; border:1px solid var(--border); background:#0d1429; color:var(--text); font-size:0.88rem; font-weight:600; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="pill">prototypowanie.pay-router/v1 &bull; Geo-Routing + Channel HMAC + PSP Dispatch</div>
    <h1>api.prototypowanie.pl</h1>
    <p class="sub">Centralna brama API płatności i subskrypcji dla <strong>prototypowanie.pl</strong> (Polska) z automatycznym doborem operatora na podstawie lokalizacji nabywcy i reguł podatkowych.</p>
    <div class="links">
      <a class="btn" href="/api.php?op=healthz">/api.php?op=healthz</a>
      <a class="btn" href="/api.php?op=openapi">/api.php?op=openapi</a>
      <a class="btn" href="/api.php?op=channels">/api.php?op=channels</a>
      <a class="btn" href="/api.php?op=company/providers">/api.php?op=company/providers</a>
      <a class="btn" href="/api.php?op=route&amp;country=PL&amp;mode=subscription">/api.php?op=route (PL)</a>
      <a class="btn" href="/api.php?op=route&amp;country=DE&amp;mode=subscription&amp;vat_id=DE123456789">/api.php?op=route (DE)</a>
    </div>

    <div class="card">
      <h2>Centralny router danych firmowych (NIP / VAT-UE / KRS)</h2>
      <table>
        <thead><tr><th>Provider</th><th>Status</th><th>Limit dzienny</th><th>Circuit Breaker</th></tr></thead>
        <tbody>{$companyRows}</tbody>
      </table>
    </div>

    <div class="card">
      <h2>Macierz geo-routingu operatorów i podmiotów (<span class="mono">routing.rules.json</span>)</h2>
      <table>
        <thead><tr><th>Region</th><th>Podmiot rozliczeniowy</th><th>Waluta</th><th>Stawka VAT</th><th>Priorytet (jednorazowe)</th><th>Priorytet (subskrypcja)</th></tr></thead>
        <tbody>{$regionRows}</tbody>
      </table>
    </div>

    <div class="card">
      <h2>Zarejestrowane kanały płatności (<span class="mono">pay-[domena]-com</span>)</h2>
      <table>
        <thead><tr><th>Kanał HTTPS</th><th>Repozytorium GitHub</th><th>Tryby</th><th>Waluta</th><th>PersonAuth client_id</th></tr></thead>
        <tbody>{$channelRows}</tbody>
      </table>
    </div>
  </div>
</body>
</html>
HTML;
} catch (\Throwable $e) {
    http_response_code(500);
    echo 'Router error: ' . $h($e->getMessage());
}
