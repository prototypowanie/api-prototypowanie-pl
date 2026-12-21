<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/AdminAuth.php';

use Prototypowanie\PayRouter\AdminAuth;
use Prototypowanie\PayRouter\RouterConfig;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    $cfg = RouterConfig::load();
    $actor = AdminAuth::actor($cfg);
    $csrf = AdminAuth::csrfToken();
    $allowedEmail = AdminAuth::ALLOWED_ADMIN_EMAIL;

    if ($actor === null) {
        http_response_code(401);
        echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Logowanie administratora — admin.prototypowanie.pl</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(900px 500px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px; }
    .card { max-width:520px; width:100%; background:var(--card); border:1px solid var(--border); border-radius:16px; padding:28px; }
    .pill { display:inline-block; padding:4px 10px; border-radius:999px; border:1px solid var(--border); color:var(--acc); font-size:0.78rem; font-weight:700; margin-bottom:12px; }
    h1 { font-size:1.65rem; margin-bottom:10px; }
    p { color:var(--muted); line-height:1.55; margin-bottom:18px; }
    .btn { display:inline-block; padding:12px 18px; border-radius:10px; background:linear-gradient(135deg,#0284c7,#2563eb); color:#fff; text-decoration:none; font-weight:700; }
  </style>
</head>
<body>
  <div class="card">
    <div class="pill">PersonAuth OIDC + PKCE &bull; Tylko {$h($allowedEmail)}</div>
    <h1>admin.prototypowanie.pl</h1>
    <p>Panel zarządzania operatorami płatności (Stripe, Przelewy24, Tpay, PayU, PayPal, Przelew / Sandbox), regułami geo-routingu oraz intencjami <strong>api.prototypowanie.pl</strong>.</p>
    <p>Dostęp ma wyłącznie zweryfikowane konto <strong>{$h($allowedEmail)}</strong> z <strong>personauth.com</strong>.</p>
    <a class="btn" href="/api.php?op=auth/login">Zaloguj przez PersonAuth ({$h($allowedEmail)}) &rarr;</a>
  </div>
</body>
</html>
HTML;
        exit;
    }

    if (!AdminAuth::isAllowedEmail((string)$actor['email'])) {
        http_response_code(403);
        $actorEmail = $h((string)$actor['email']);
        echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Brak uprawnień — admin.prototypowanie.pl</title>
  <style>
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:#0B1020; color:#E2E8F0; display:flex; align-items:center; justify-content:center; min-height:100vh; padding:24px; }
    .card { max-width:520px; background:#121932; border:1px solid #7f1d1d; border-radius:16px; padding:28px; }
    h1 { color:#F87171; font-size:1.4rem; margin-bottom:10px; }
    p { color:#94A3B8; line-height:1.55; margin-bottom:16px; }
    .btn { display:inline-block; padding:10px 16px; border-radius:8px; background:#0284c7; color:#fff; border:none; font-weight:700; cursor:pointer; }
  </style>
</head>
<body>
  <div class="card">
    <h1>403 — Brak uprawnień administratora</h1>
    <p>Zalogowano jako <strong>{$actorEmail}</strong>. Jedynym uprawnionym kontem administratora dla tej strony jest <strong>{$h($allowedEmail)}</strong> z <strong>personauth.com</strong>.</p>
    <button class="btn" id="logoutBtn" type="button">Wyloguj i przełącz konto</button>
  </div>
  <script>
    document.getElementById('logoutBtn').addEventListener('click', function () {
      fetch('/api.php?op=auth/logout', {
        method: 'POST',
        headers: {'X-Admin-Prototypowanie': '1', 'X-CSRF': {$h(json_encode($csrf))}}
      }).then(function () { window.location.href = '/api.php?op=auth/login'; });
    });
  </script>
</body>
</html>
HTML;
        exit;
    }

    $csrfJson = json_encode($csrf, JSON_UNESCAPED_SLASHES);
    $emailSafe = $h((string)$actor['email']);

    echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Panel Administratora Płatności — admin.prototypowanie.pl</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --card2:#0d1429; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1200px 580px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); min-height:100vh; padding:24px 18px 64px; }
    .wrap { max-width:1180px; margin:0 auto; }
    header { display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap; margin-bottom:20px; }
    h1 { font-size:1.75rem; }
    h2 { font-size:1.15rem; margin-bottom:12px; }
    h3 { font-size:0.98rem; margin-bottom:8px; color:var(--acc); }
    .sub { color:var(--muted); font-size:0.9rem; }
    .userbar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .pill { display:inline-block; padding:4px 11px; border-radius:999px; border:1px solid var(--border); font-size:0.78rem; font-weight:700; }
    .pill.ok { color:var(--ok); border-color:rgba(52,211,153,.4); }
    .pill.warn { color:var(--warn); border-color:rgba(251,191,36,.4); }
    .tabs { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:18px; }
    .tab { padding:9px 15px; border-radius:10px; border:1px solid var(--border); background:var(--card2); color:var(--muted); font-weight:700; cursor:pointer; }
    .tab.active { background:#0284c7; border-color:#0284c7; color:#fff; }
    .panel { display:none; }
    .panel.active { display:block; }
    .grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:16px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:18px; margin-bottom:16px; }
    .field { margin-bottom:10px; }
    .field label { display:block; font-size:0.78rem; color:var(--muted); margin-bottom:4px; }
    .field input, .field select { width:100%; padding:8px 10px; border-radius:8px; border:1px solid var(--border); background:var(--card2); color:var(--text); font-size:0.88rem; }
    .check { display:flex; align-items:center; gap:8px; font-size:0.86rem; margin:8px 0; cursor:pointer; }
    .btn { padding:9px 15px; border-radius:9px; border:1px solid var(--border); background:var(--card2); color:var(--text); font-weight:700; cursor:pointer; font-size:0.86rem; }
    .btn.primary { background:linear-gradient(135deg,#0284c7,#2563eb); border:none; color:#fff; }
    .btn.sm { padding:4px 8px; font-size:0.76rem; }
    .status-toast { padding:11px 14px; border-radius:10px; margin-bottom:14px; display:none; font-size:0.9rem; }
    .status-toast.ok { display:block; background:rgba(52,211,153,.14); border:1px solid rgba(52,211,153,.4); color:var(--ok); }
    .status-toast.err { display:block; background:rgba(248,113,113,.14); border:1px solid rgba(248,113,113,.4); color:var(--err); }
    .order-item { display:flex; align-items:center; justify-content:space-between; padding:6px 10px; background:var(--card2); border:1px solid var(--border); border-radius:8px; margin-bottom:6px; font-size:0.84rem; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.8rem; }
    table { width:100%; border-collapse:collapse; font-size:0.84rem; }
    th, td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--border); }
    th { color:var(--muted); font-size:0.74rem; text-transform:uppercase; }
    .preview-box { background:var(--card2); border:1px solid var(--border); border-radius:10px; padding:12px; margin-top:10px; font-size:0.84rem; }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div>
        <h1>admin.prototypowanie.pl</h1>
        <p class="sub">Centralna konfiguracja operatorów płatności, geo-routingu oraz kanałów dla <strong>api.prototypowanie.pl</strong></p>
      </div>
      <div class="userbar">
        <span class="pill ok">Admin: {$emailSafe} (personauth.com)</span>
        <button class="btn" id="logoutBtn" type="button">Wyloguj</button>
      </div>
    </header>

    <div id="toast" class="status-toast"></div>

    <div class="tabs">
      <button class="tab active" data-tab="providers" type="button">Operatorzy płatności (PSP)</button>
      <button class="tab" data-tab="routing" type="button">Priorytety geo-routingu</button>
      <button class="tab" data-tab="company" type="button">Dostawcy NIP / VAT-UE</button>
      <button class="tab" data-tab="intents" type="button">Intencje płatności i kanały</button>
    </div>

    <section id="tab-providers" class="panel active">
      <div class="card">
        <p class="sub" style="margin-bottom:12px;">Istniejące klucze prywatne nigdy nie są odsyłane z serwera (wyświetlana jest tylko maska <span class="mono">••••1234</span>). Puste pole zachowuje aktualnie zapisany klucz.</p>
        <div id="providersGrid" class="grid"></div>
        <div style="margin-top:14px;">
          <button class="btn primary" id="saveProvidersBtn" type="button">Zapisz konfigurację operatorów w api.config.php</button>
        </div>
      </div>
    </section>

    <section id="tab-routing" class="panel">
      <div class="card">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
          <h2>Kolejność wyboru operatorów per region (PL / EU / GLOBAL)</h2>
          <span id="overrideBadge" class="pill">Domyślne reguły</span>
        </div>
        <div id="routingGrid" class="grid"></div>
        <div id="routingPreview" class="preview-box"></div>
        <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:14px;">
          <button class="btn primary" id="saveRoutingBtn" type="button">Zapisz priorytety geo-routingu</button>
          <button class="btn" id="resetRoutingBtn" type="button">Przywróć domyślne reguły z repo</button>
        </div>
      </div>
    </section>

    <section id="tab-company" class="panel">
      <div class="card">
        <h2>Klucze API źródeł danych firmowych (GUS BIR1 / CEIDG v3 / Biała Lista MF)</h2>
        <div id="companyGrid" class="grid"></div>
        <div style="margin-top:14px;">
          <button class="btn primary" id="saveCompanyBtn" type="button">Zapisz konfigurację źródeł NIP</button>
        </div>
      </div>
    </section>

    <section id="tab-intents" class="panel">
      <div class="card">
        <h2>Ostatnie intencje płatności (<span class="mono">routed_intents</span>)</h2>
        <div style="overflow-x:auto;">
          <table>
            <thead><tr><th>ID</th><th>Kanał</th><th>Plan / Zamówienie</th><th>Kwota</th><th>Operator</th><th>Status</th><th>Akcja</th></tr></thead>
            <tbody id="intentsBody"></tbody>
          </table>
        </div>
      </div>
      <div class="card">
        <h2>Zarejestrowane kanały płatności (<span class="mono">pay.*</span>)</h2>
        <div style="overflow-x:auto;">
          <table>
            <thead><tr><th>Channel ID</th><th>Domena</th><th>Tryby</th><th>Waluta</th></tr></thead>
            <tbody id="channelsBody"></tbody>
          </table>
        </div>
      </div>
    </section>
  </div>

  <script>
  (function () {
    var CSRF = {$csrfJson};
    var STATE = null;
    var DRAFT_REGIONS = null;

    function esc(s) {
      return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function showToast(msg, ok) {
      var el = document.getElementById('toast');
      el.className = 'status-toast ' + (ok ? 'ok' : 'err');
      el.textContent = msg;
    }

    function api(op, method, body) {
      var opts = {
        method: method || 'GET',
        headers: {'X-Admin-Prototypowanie': '1', 'X-CSRF': CSRF}
      };
      if (body !== undefined) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
      return fetch('/api.php?op=' + encodeURIComponent(op), opts).then(function (r) {
        return r.json().then(function (d) {
          if (!r.ok || !d.ok) {
            throw new Error((d && d.error) || ('HTTP ' + r.status));
          }
          return d;
        });
      });
    }

    document.querySelectorAll('.tab').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('.tab').forEach(function (b) { b.classList.remove('active'); });
        document.querySelectorAll('.panel').forEach(function (p) { p.classList.remove('active'); });
        btn.classList.add('active');
        document.getElementById('tab-' + btn.getAttribute('data-tab')).classList.add('active');
      });
    });

    document.getElementById('logoutBtn').addEventListener('click', function () {
      api('auth/logout', 'POST', {}).then(function () { window.location.reload(); });
    });

    function renderProviders() {
      var grid = document.getElementById('providersGrid');
      var html = '';
      Object.keys(STATE.providers).forEach(function (id) {
        var p = STATE.providers[id];
        var badge = p.configured
          ? '<span class="pill ok">AKTYWNY</span>'
          : '<span class="pill warn">BRAK KLUCZY</span>';
        html += '<div class="card" style="margin-bottom:0;" data-provider="' + esc(id) + '">';
        html += '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;"><h3>' + esc(id) + '</h3>' + badge + '</div>';
        html += '<p class="sub" style="margin-bottom:10px;">' + esc(p.label) + '</p>';
        Object.keys(p.fields || {}).forEach(function (ff) {
          html += '<div class="field"><label>' + esc(ff) + '</label><input type="text" data-kind="field" data-name="' + esc(ff) + '" value="' + esc(p.fields[ff]) + '"></div>';
        });
        Object.keys(p.secrets || {}).forEach(function (sf) {
          var meta = p.secrets[sf];
          var ph = meta.configured ? ('Zapisano: ' + meta.masked + ' (zostaw puste, aby zachować)') : 'Wpisz nowy klucz / sekret';
          html += '<div class="field"><label>' + esc(sf) + '</label><input type="password" autocomplete="new-password" data-kind="secret" data-name="' + esc(sf) + '" placeholder="' + esc(ph) + '"></div>';
        });
        Object.keys(p.booleans || {}).forEach(function (bf) {
          var chk = p.booleans[bf] ? ' checked' : '';
          html += '<label class="check"><input type="checkbox" data-kind="bool" data-name="' + esc(bf) + '"' + chk + '> ' + esc(bf) + '</label>';
        });
        html += '</div>';
      });
      grid.innerHTML = html;
    }

    function renderCompany() {
      var grid = document.getElementById('companyGrid');
      var html = '';
      Object.keys(STATE.company_providers).forEach(function (id) {
        var cp = STATE.company_providers[id];
        html += '<div class="card" style="margin-bottom:0;" data-company="' + esc(id) + '">';
        html += '<h3>' + esc(cp.label) + ' (' + esc(id) + ')</h3>';
        Object.keys(cp.fields || {}).forEach(function (ff) {
          html += '<div class="field"><label>' + esc(ff) + '</label><input type="text" data-kind="field" data-name="' + esc(ff) + '" value="' + esc(cp.fields[ff]) + '"></div>';
        });
        Object.keys(cp.secrets || {}).forEach(function (sf) {
          var meta = cp.secrets[sf];
          var ph = meta.configured ? ('Zapisano: ' + meta.masked) : 'Wpisz klucz API';
          html += '<div class="field"><label>' + esc(sf) + '</label><input type="password" autocomplete="new-password" data-kind="secret" data-name="' + esc(sf) + '" placeholder="' + esc(ph) + '"></div>';
        });
        Object.keys(cp.booleans || {}).forEach(function (bf) {
          var chk = cp.booleans[bf] ? ' checked' : '';
          html += '<label class="check"><input type="checkbox" data-kind="bool" data-name="' + esc(bf) + '"' + chk + '> ' + esc(bf) + '</label>';
        });
        html += '</div>';
      });
      grid.innerHTML = html;
    }

    function renderRouting() {
      var badge = document.getElementById('overrideBadge');
      badge.textContent = STATE.routing.override_active ? 'Aktywne nadpisanie admina (override JSON)' : 'Domyślne reguły z repozytorium';
      badge.className = 'pill ' + (STATE.routing.override_active ? 'warn' : 'ok');

      var grid = document.getElementById('routingGrid');
      var html = '';
      DRAFT_REGIONS.forEach(function (reg, rIdx) {
        html += '<div class="card" style="margin-bottom:0;">';
        html += '<h3>Region ' + esc(reg.id) + '</h3>';
        html += '<div class="field"><label>Domyślna waluta</label><select data-reg-currency="' + rIdx + '">';
        ['PLN', 'EUR', 'USD'].forEach(function (c) {
          html += '<option value="' + c + '"' + (reg.default_currency === c ? ' selected' : '') + '>' + c + '</option>';
        });
        html += '</select></div>';
        ['payment', 'subscription'].forEach(function (mode) {
          html += '<div style="margin-top:10px;"><div class="sub" style="margin-bottom:6px;">Priorytet: <strong>' + mode + '</strong></div>';
          (reg.provider_order[mode] || []).forEach(function (pid, pIdx, arr) {
            html += '<div class="order-item"><span class="mono">' + (pIdx + 1) + '. ' + esc(pid) + '</span><span>';
            if (pIdx > 0) html += '<button class="btn sm" data-move="' + rIdx + ':' + mode + ':' + pIdx + ':-1" type="button">&uarr;</button> ';
            if (pIdx < arr.length - 1) html += '<button class="btn sm" data-move="' + rIdx + ':' + mode + ':' + pIdx + ':1" type="button">&darr;</button>';
            html += '</span></div>';
          });
          html += '</div>';
        });
        html += '</div>';
      });
      grid.innerHTML = html;

      grid.querySelectorAll('select[data-reg-currency]').forEach(function (sel) {
        sel.addEventListener('change', function () {
          DRAFT_REGIONS[Number(sel.getAttribute('data-reg-currency'))].default_currency = sel.value;
        });
      });
      grid.querySelectorAll('button[data-move]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var parts = btn.getAttribute('data-move').split(':');
          var rIdx = Number(parts[0]), mode = parts[1], idx = Number(parts[2]), delta = Number(parts[3]);
          var arr = DRAFT_REGIONS[rIdx].provider_order[mode];
          var swap = idx + delta;
          var tmp = arr[idx];
          arr[idx] = arr[swap];
          arr[swap] = tmp;
          renderRouting();
        });
      });

      var prevHtml = '<strong>Podgląd aktywnego routingu na żywo:</strong><br>';
      Object.keys(STATE.routing.previews).forEach(function (cc) {
        var pm = STATE.routing.previews[cc];
        prevHtml += '<div class="mono" style="margin-top:4px;">' + esc(cc) + ': payment &rarr; <b>' + esc(pm.payment.selected_provider) + '</b> (VAT ' + (pm.payment.vat_bps / 100) + '%), subscription &rarr; <b>' + esc(pm.subscription.selected_provider) + '</b></div>';
      });
      document.getElementById('routingPreview').innerHTML = prevHtml;
    }

    function renderIntentsAndChannels() {
      var ib = document.getElementById('intentsBody');
      ib.innerHTML = (STATE.intents || []).map(function (it) {
        var open = it.status === 'open';
        var act = open ? '<button class="btn sm primary" data-mark-paid="' + esc(it.id) + '" type="button">Oznacz opłacone</button>' : '<span class="mono">' + esc(it.provider_reference || '-') + '</span>';
        return '<tr><td class="mono">' + esc(it.id) + '</td><td>' + esc(it.channel_id) + '</td><td>' + esc(it.plan_name) + '<br><span class="mono">' + esc(it.external_order_id) + '</span></td><td>' + (Number(it.gross_minor) / 100).toFixed(2) + ' ' + esc(it.currency) + '</td><td class="mono">' + esc(it.selected_provider) + '</td><td>' + esc(it.status) + '</td><td>' + act + '</td></tr>';
      }).join('') || '<tr><td colspan="7" class="sub">Brak zapisanych intencji.</td></tr>';

      ib.querySelectorAll('button[data-mark-paid]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-mark-paid');
          api('admin/intents/mark-paid', 'POST', {intent_id: id, provider: 'bank_transfer'})
            .then(function (res) { applyState(res.state); showToast('Oznaczono intencję ' + id + ' jako opłaconą.', true); })
            .catch(function (e) { showToast(e.message, false); });
        });
      });

      document.getElementById('channelsBody').innerHTML = (STATE.channels || []).map(function (ch) {
        return '<tr><td class="mono">' + esc(ch.channel_id) + '</td><td class="mono">' + esc(ch.domain) + '</td><td>' + esc((ch.modes || []).join(', ')) + '</td><td>' + esc(ch.currency) + '</td></tr>';
      }).join('');
    }

    function applyState(st) {
      STATE = st;
      DRAFT_REGIONS = JSON.parse(JSON.stringify(st.routing.rules.regions || []));
      renderProviders();
      renderCompany();
      renderRouting();
      renderIntentsAndChannels();
    }

    function collectGridPayload(attr) {
      var out = {};
      document.querySelectorAll('[' + attr + ']').forEach(function (card) {
        var id = card.getAttribute(attr);
        var entry = {};
        card.querySelectorAll('input').forEach(function (inp) {
          var kind = inp.getAttribute('data-kind');
          var name = inp.getAttribute('data-name');
          if (kind === 'bool') entry[name] = Boolean(inp.checked);
          else if (kind === 'secret') {
            if (inp.value.trim() !== '') entry[name] = inp.value.trim();
          } else {
            entry[name] = inp.value.trim();
          }
        });
        out[id] = entry;
      });
      return out;
    }

    document.getElementById('saveProvidersBtn').addEventListener('click', function () {
      api('admin/providers', 'POST', {providers: collectGridPayload('data-provider')})
        .then(function (res) { applyState(res.state); showToast('Zapisano konfigurację operatorów w api.config.php.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('saveCompanyBtn').addEventListener('click', function () {
      api('admin/providers', 'POST', {company_providers: collectGridPayload('data-company')})
        .then(function (res) { applyState(res.state); showToast('Zapisano konfigurację źródeł NIP / VAT-UE.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('saveRoutingBtn').addEventListener('click', function () {
      api('admin/routing', 'POST', {regions: DRAFT_REGIONS})
        .then(function (res) { applyState(res.state); showToast('Zapisano nowe priorytety geo-routingu.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('resetRoutingBtn').addEventListener('click', function () {
      api('admin/routing/reset', 'POST', {})
        .then(function (res) { applyState(res.state); showToast('Przywrócono domyślne reguły geo-routingu.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    api('admin/state', 'GET')
      .then(function (res) { applyState(res.state); })
      .catch(function (e) { showToast('Błąd ładowania stanu: ' + e.message, false); });
  })();
  </script>
</body>
</html>
HTML;
} catch (\Throwable $e) {
    http_response_code(500);
    echo 'Admin error: ' . $h($e->getMessage());
}
