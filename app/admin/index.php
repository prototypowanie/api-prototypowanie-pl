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

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$cfg = RouterConfig::load();
$actor = AdminAuth::actor($cfg);
$csrf = AdminAuth::csrfToken();
$apiBase = htmlspecialchars((string)$cfg['base_url'], ENT_QUOTES, 'UTF-8');
$csrfJson = json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';
$isAuthJson = $actor !== null ? 'true' : 'false';
$actorEmail = $actor !== null ? htmlspecialchars((string)$actor['email'], ENT_QUOTES, 'UTF-8') : '';

$channelsJson = '[]';
if ($actor !== null) {
    $offers = new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));
    $channelsJson = json_encode($offers->listChannels(null, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
}
?>
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>admin.prototypowanie.pl — Centralny Rejestr Ofert i Cen SaaS</title>
  <link rel="stylesheet" href="<?= $apiBase ?>/client/payment-form.css">
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1100px 550px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); line-height:1.5; min-height:100vh; }
    header { background:#0f162d; border-bottom:1px solid var(--border); padding:14px 22px; display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; }
    .brand { font-weight:800; font-size:1.1rem; } .brand span { color:var(--acc); }
    main { max-width:1280px; margin:0 auto; padding:26px 20px 60px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:20px; margin-bottom:20px; overflow-x:auto; }
    .bar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
    input, select { background:#0b1020; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:8px 10px; font-size:0.9rem; }
    .btn { display:inline-flex; align-items:center; padding:8px 14px; border-radius:8px; font-weight:600; font-size:0.86rem; border:1px solid var(--border); background:#0e152b; color:var(--text); cursor:pointer; text-decoration:none; }
    .btn-primary { background:linear-gradient(135deg, var(--acc), #2563eb); border-color:transparent; color:#fff; }
    .btn-sm { padding:5px 10px; font-size:0.8rem; }
    table { width:100%; border-collapse:collapse; font-size:0.86rem; }
    th, td { text-align:left; padding:9px 10px; border-bottom:1px solid var(--border); vertical-align:top; }
    th { color:var(--muted); font-size:0.75rem; text-transform:uppercase; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.8rem; }
    .tag { display:inline-block; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; }
    .tag.synced { background:rgba(52,211,153,.15); color:var(--ok); }
    .tag.drift, .tag.admin-override { background:rgba(251,191,36,.15); color:var(--warn); }
    .tag.unreachable { background:rgba(248,113,113,.15); color:var(--err); }
    .tag.seeded { background:rgba(56,189,248,.15); color:var(--acc); }
    .notice { padding:10px 14px; border-radius:10px; margin-bottom:14px; font-size:0.88rem; border:1px solid var(--border); background:#0d1429; }
    .grid-edit { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:12px; }
  </style>
</head>
<body>
  <header>
    <div class="brand">admin.<span>prototypowanie.pl</span> &middot; Rejestr Ofert i Cen SaaS</div>
    <div>
      <?php if ($actor !== null): ?>
        <span class="mono" style="margin-right:10px;color:var(--ok);"><?= $actorEmail ?></span>
        <button id="logoutBtn" class="btn btn-sm" type="button">Wyloguj</button>
      <?php else: ?>
        <a class="btn btn-primary btn-sm" href="/api.php?op=auth/login">Zaloguj przez PersonAuth</a>
      <?php endif; ?>
    </div>
  </header>
  <main>
    <?php if ($actor === null): ?>
      <div class="card">
        <h1 style="margin-bottom:10px;">Centralny rejestr cen i ofert prototypowanie.pl</h1>
        <p style="color:var(--muted);margin-bottom:16px;">Zaloguj się kontem właściciela przez PersonAuth (OIDC + PKCE), aby zarządzać ofertami wszystkich kanałów SaaS, sprawdzać rozbieżności cen i synchronizować rejestr z jednego miejsca.</p>
        <a class="btn btn-primary" href="/api.php?op=auth/login">Zaloguj się przez PersonAuth &rarr;</a>
      </div>
    <?php else: ?>
      <div id="statusMsg" class="notice" style="display:none;"></div>

      <div class="card">
        <div class="bar">
          <input id="searchInput" type="search" placeholder="Szukaj kanału, domeny, planu..." style="min-width:260px;">
          <select id="currFilter">
            <option value="">Wszystkie waluty</option>
            <option value="PLN">PLN</option>
            <option value="EUR">EUR</option>
            <option value="USD">USD</option>
          </select>
          <button id="syncCheckBtn" class="btn" type="button">Sprawdź drift ze stron SaaS</button>
          <button id="syncApplyBtn" class="btn btn-primary" type="button">Synchronizuj ceny ze stron SaaS (apply)</button>
          <button id="exportBtn" class="btn" type="button">Eksportuj SSOT JSON</button>
        </div>
        <div id="summaryLine" class="mono" style="color:var(--muted);margin-bottom:10px;"></div>
        <table>
          <thead>
            <tr>
              <th>Kanał / Domena</th>
              <th>Źródło cen SaaS</th>
              <th>Plany i ceny netto</th>
              <th>Status sync</th>
              <th>Akcje</th>
            </tr>
          </thead>
          <tbody id="offersBody"></tbody>
        </table>
      </div>

      <div class="card">
        <h2 style="margin-bottom:12px;">Edytuj / dodaj ofertę w rejestrze</h2>
        <form id="editForm">
          <div class="grid-edit">
            <input id="e_channel" placeholder="channel_id (np. pay-onitok-com)" required>
            <input id="e_plan_id" placeholder="plan_id (np. start)" required>
            <input id="e_name" placeholder="Nazwa oferty" required>
            <input id="e_net" type="number" min="0" placeholder="Cena netto (grosze/centy)" required>
            <input id="e_currency" value="PLN" placeholder="Waluta (PLN/EUR)" required>
            <select id="e_mode">
              <option value="payment">payment (jednorazowa)</option>
              <option value="subscription">subscription (cykliczna)</option>
            </select>
            <select id="e_interval">
              <option value="one_time">one_time</option>
              <option value="month">month</option>
              <option value="year">year</option>
            </select>
            <input id="e_saas_url" placeholder="saas_catalog_url (opcjonalnie)">
          </div>
          <button class="btn btn-primary" type="submit">Zapisz w centralnym rejestrze</button>
        </form>
      </div>

      <div class="card">
        <div class="bar">
          <h2>Podgląd cienkiego klienta (payment-form.js)</h2>
          <select id="previewChannel"></select>
        </div>
        <div id="thinClientPreview"></div>
      </div>
    <?php endif; ?>
  </main>

  <script src="<?= $apiBase ?>/client/payment-form.js"></script>
  <script>
    (function () {
      var IS_AUTH = <?= $isAuthJson ?>;
      var CSRF = <?= $csrfJson ?>;
      var CHANNELS = <?= $channelsJson ?>;
      var logoutBtn = document.getElementById('logoutBtn');
      if (logoutBtn) {
        logoutBtn.addEventListener('click', async function () {
          await fetch('/api.php?op=auth/logout', { method: 'POST', headers: { 'X-CSRF': CSRF } });
          window.location.href = '/';
        });
      }
      if (!IS_AUTH) return;

      var statusMsg = document.getElementById('statusMsg');
      var searchInput = document.getElementById('searchInput');
      var currFilter = document.getElementById('currFilter');
      var offersBody = document.getElementById('offersBody');
      var summaryLine = document.getElementById('summaryLine');
      var previewSel = document.getElementById('previewChannel');

      function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }
      function fmt(minor, curr) {
        return (Number(minor || 0) / 100).toLocaleString('pl-PL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + (curr || 'PLN');
      }
      function showStatus(text) {
        statusMsg.textContent = text;
        statusMsg.style.display = 'block';
      }

      function renderTable() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var cf = (currFilter.value || '').toUpperCase();
        var filtered = CHANNELS.filter(function (ch) {
          if (cf && ch.currency !== cf) return false;
          if (!q) return true;
          return (ch.channel_id + ' ' + ch.domain + ' ' + ch.brand + ' ' + (ch.plans || []).map(function (p) { return p.id + ' ' + p.name; }).join(' ')).toLowerCase().indexOf(q) >= 0;
        });
        var totalPlans = filtered.reduce(function (acc, c) { return acc + (c.plans || []).length; }, 0);
        summaryLine.textContent = 'Kanałów: ' + filtered.length + ' / ' + CHANNELS.length + ' | Ofert/planów: ' + totalPlans;

        offersBody.innerHTML = filtered.map(function (ch) {
          var plansHtml = (ch.plans || []).map(function (p) {
            return '<div style="margin-bottom:4px;"><strong>' + esc(p.name) + '</strong> <span class="mono">(' + esc(p.id) + ')</span> &mdash; <strong>'
              + esc(fmt(p.net_minor, p.currency)) + '</strong> <small>[' + esc(p.mode) + '/' + esc(p.interval) + ' r' + esc(p.revision) + ']</small> '
              + '<button class="btn btn-sm" type="button" data-edit="' + esc(ch.channel_id) + '|' + esc(p.id) + '">Edytuj</button></div>';
          }).join('') || '<span class="mono">brak planów</span>';
          return '<tr>'
            + '<td><strong>' + esc(ch.brand) + '</strong><div class="mono">' + esc(ch.channel_id) + '</div><div class="mono">' + esc(ch.domain) + '</div></td>'
            + '<td class="mono">' + esc(ch.saas_catalog_url || '—') + '</td>'
            + '<td>' + plansHtml + '</td>'
            + '<td><span class="tag ' + esc(ch.sync_status) + '">' + esc(ch.sync_status) + '</span>'
            + (ch.last_synced_at ? ('<div class="mono" style="margin-top:4px;">' + esc(ch.last_synced_at) + '</div>') : '') + '</td>'
            + '<td><button class="btn btn-sm" type="button" data-sync="' + esc(ch.channel_id) + '">Sync SaaS</button></td>'
            + '</tr>';
        }).join('');

        offersBody.querySelectorAll('[data-edit]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var parts = btn.getAttribute('data-edit').split('|');
            var ch = CHANNELS.find(function (c) { return c.channel_id === parts[0]; });
            var pl = ch && (ch.plans || []).find(function (p) { return p.id === parts[1]; });
            if (!ch || !pl) return;
            document.getElementById('e_channel').value = ch.channel_id;
            document.getElementById('e_plan_id').value = pl.id;
            document.getElementById('e_name').value = pl.name;
            document.getElementById('e_net').value = String(pl.net_minor);
            document.getElementById('e_currency').value = pl.currency;
            document.getElementById('e_mode').value = pl.mode;
            document.getElementById('e_interval').value = pl.interval;
            document.getElementById('e_saas_url').value = ch.saas_catalog_url || '';
            document.getElementById('e_net').focus();
          });
        });

        offersBody.querySelectorAll('[data-sync]').forEach(function (btn) {
          btn.addEventListener('click', async function () {
            var cid = btn.getAttribute('data-sync');
            showStatus('Synchronizuję ' + cid + ' ze stroną SaaS...');
            var res = await fetch('/api.php?op=offers/sync-from-saas', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
              body: JSON.stringify({ channel_id: cid, apply: true })
            });
            var data = await res.json();
            showStatus('Sync ' + cid + ': ' + JSON.stringify(data.results || data));
            await reloadAll();
          });
        });
      }

      function renderPreviewOptions() {
        previewSel.innerHTML = CHANNELS.map(function (c) {
          return '<option value="' + esc(c.channel_id) + '">' + esc(c.brand + ' (' + c.channel_id + ')') + '</option>';
        }).join('');
        mountPreview();
      }

      function mountPreview() {
        var cid = previewSel.value;
        var ch = CHANNELS.find(function (c) { return c.channel_id === cid; });
        if (!ch || !window.PrototypowaniePaymentForm) return;
        window.PrototypowaniePaymentForm.mount('#thinClientPreview', {
          plans: ch.plans || [],
          lookupUrl: '<?= $apiBase ?>/api.php?op=company/lookup',
          submitLabel: 'Podgląd (bez wysyłania płatności)'
        });
      }

      async function reloadAll() {
        var res = await fetch('/api.php?op=offers/list');
        var data = await res.json();
        if (data && data.ok) {
          CHANNELS = data.channels || [];
          renderTable();
          renderPreviewOptions();
        }
      }

      searchInput.addEventListener('input', renderTable);
      currFilter.addEventListener('change', renderTable);
      previewSel.addEventListener('change', mountPreview);

      document.getElementById('editForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var cid = document.getElementById('e_channel').value.trim();
        var payload = {
          channel_id: cid,
          channel: { saas_catalog_url: document.getElementById('e_saas_url').value.trim() },
          plan: {
            id: document.getElementById('e_plan_id').value.trim(),
            name: document.getElementById('e_name').value.trim(),
            net_minor: Number(document.getElementById('e_net').value || 0),
            currency: document.getElementById('e_currency').value.trim().toUpperCase(),
            mode: document.getElementById('e_mode').value,
            interval: document.getElementById('e_interval').value
          }
        };
        var res = await fetch('/api.php?op=offers/upsert', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
          body: JSON.stringify(payload)
        });
        var data = await res.json();
        if (!res.ok || !data.ok) {
          showStatus('Błąd zapisu: ' + (data.error || res.status));
          return;
        }
        showStatus('Zapisano plan ' + payload.plan.id + ' dla ' + cid + ' (rewizja r' + data.plan.revision + ').');
        await reloadAll();
      });

      async function runBulkSync(apply) {
        showStatus(apply ? 'Synchronizuję wszystkie kanały ze stronami SaaS (apply)...' : 'Sprawdzam drift cen we wszystkich kanałach...');
        var res = await fetch('/api.php?op=offers/sync-from-saas', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF': CSRF },
          body: JSON.stringify({ apply: apply })
        });
        var data = await res.json();
        var items = data.results || [];
        var synced = items.filter(function (r) { return r.status === 'synced'; }).length;
        var drift = items.filter(function (r) { return r.status === 'drift'; }).length;
        var err = items.filter(function (r) { return !r.ok; }).length;
        showStatus('Wynik: synced=' + synced + ', drift=' + drift + ', unreachable=' + err + ' (łącznie ' + items.length + ').');
        await reloadAll();
      }

      document.getElementById('syncCheckBtn').addEventListener('click', function () { runBulkSync(false); });
      document.getElementById('syncApplyBtn').addEventListener('click', function () { runBulkSync(true); });
      document.getElementById('exportBtn').addEventListener('click', async function () {
        var res = await fetch('/api.php?op=offers/export');
        var data = await res.json();
        if (!data.ok) return;
        var blob = new Blob([JSON.stringify(data.registry, null, 2)], { type: 'application/json' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'channels.registry.json';
        a.click();
        showStatus('Wyeksportowano SSOT: ' + data.channels_count + ' kanałów, ' + data.plans_count + ' planów (SHA-256: ' + data.sha256.slice(0, 12) + '...).');
      });

      renderTable();
      renderPreviewOptions();
    })();
  </script>
</body>
</html>
