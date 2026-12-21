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
    <p>Panel zarządzania operatorami płatności, testami endpointów, wysyłkami (InPost, DPD, DHL, UPS, FedEx) i integracjami marketplaces (Allegro, eBay, Amazon, Empik).</p>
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
    <footer class="footer">
      <span>admin.prototypowanie.pl &bull; <span class="mono">wellmanifest.gui/dsl/v1</span> (adopt: <span class="mono">wellmanifest/gui</span>)</span>
      <span class="mono">item_view: table (Excel) | cards | json</span>
    </footer>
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
  <title>Panel Administratora — admin.prototypowanie.pl</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --card2:#0d1429; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1200px 580px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); min-height:100vh; padding:24px 18px 64px; }
    .wrap { max-width:1240px; margin:0 auto; }
    header { display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap; margin-bottom:20px; }
    h1 { font-size:1.75rem; }
    h2 { font-size:1.15rem; margin-bottom:12px; }
    h3 { font-size:0.98rem; margin-bottom:8px; color:var(--acc); }
    .sub { color:var(--muted); font-size:0.88rem; }
    .userbar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .pill { display:inline-block; padding:4px 11px; border-radius:999px; border:1px solid var(--border); font-size:0.76rem; font-weight:700; }
    .pill.ok { color:var(--ok); border-color:rgba(52,211,153,.4); }
    .pill.warn { color:var(--warn); border-color:rgba(251,191,36,.4); }
    .pill.err { color:var(--err); border-color:rgba(248,113,113,.4); }
    .tabs { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:18px; }
    .tab { padding:9px 14px; border-radius:10px; border:1px solid var(--border); background:var(--card2); color:var(--muted); font-weight:700; cursor:pointer; font-size:0.86rem; }
    .tab.active { background:#0284c7; border-color:#0284c7; color:#fff; }
    .panel { display:none; }
    .panel.active { display:block; }
    .grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(310px, 1fr)); gap:16px; }
    .row2 { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:18px; margin-bottom:16px; }
    .field { margin-bottom:10px; }
    .field label { display:block; font-size:0.77rem; color:var(--muted); margin-bottom:4px; }
    .field input, .field select { width:100%; padding:8px 10px; border-radius:8px; border:1px solid var(--border); background:var(--card2); color:var(--text); font-size:0.86rem; }
    .check { display:flex; align-items:center; gap:8px; font-size:0.84rem; margin:8px 0; cursor:pointer; }
    .btn { padding:8px 14px; border-radius:9px; border:1px solid var(--border); background:var(--card2); color:var(--text); font-weight:700; cursor:pointer; font-size:0.84rem; text-decoration:none; display:inline-block; }
    .btn.primary { background:linear-gradient(135deg,#0284c7,#2563eb); border:none; color:#fff; }
    .btn.sm { padding:5px 9px; font-size:0.75rem; }
    .status-toast { padding:11px 14px; border-radius:10px; margin-bottom:14px; display:none; font-size:0.9rem; }
    .status-toast.ok { display:block; background:rgba(52,211,153,.14); border:1px solid rgba(52,211,153,.4); color:var(--ok); }
    .status-toast.err { display:block; background:rgba(248,113,113,.14); border:1px solid rgba(248,113,113,.4); color:var(--err); }
    .order-item { display:flex; align-items:center; justify-content:space-between; padding:6px 10px; background:var(--card2); border:1px solid var(--border); border-radius:8px; margin-bottom:6px; font-size:0.84rem; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.79rem; }
    table { width:100%; border-collapse:collapse; font-size:0.83rem; }
    th, td { text-align:left; padding:8px 9px; border-bottom:1px solid var(--border); vertical-align:top; }
    th { color:var(--muted); font-size:0.73rem; text-transform:uppercase; }
    .preview-box { background:var(--card2); border:1px solid var(--border); border-radius:10px; padding:12px; margin-top:10px; font-size:0.84rem; overflow-x:auto; }
    pre.out { background:#060a16; border:1px solid var(--border); border-radius:10px; padding:12px; margin-top:12px; font-size:0.78rem; color:#cbd5e1; white-space:pre-wrap; word-break:break-word; max-height:360px; overflow:auto; }
    /* wellmanifest/gui v1.5.0 panel toolbar + view-switch + Excel inline grid */
    .item-section-toolbar { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:14px; padding-bottom:12px; border-bottom:1px solid var(--border); }
    .panel-section-title { display:flex; align-items:center; gap:8px; font-size:1.15rem; font-weight:750; margin:0; }
    .section-view-toolbar { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .section-add-button { background:linear-gradient(135deg,#0284c7,#2563eb); color:#fff; border:none; border-radius:9px; padding:8px 14px; font-weight:700; font-size:0.85rem; cursor:pointer; }
    .item-view-switch { display:inline-flex; background:var(--card2); border:1px solid var(--border); border-radius:9px; padding:3px; gap:3px; }
    .item-view-switch button { background:transparent; border:none; color:var(--muted); padding:6px 11px; border-radius:7px; font-size:0.82rem; font-weight:650; cursor:pointer; }
    .item-view-switch button.active { background:rgba(56,189,248,.18); color:var(--text); }
    .excel-wrap { overflow-x:auto; max-height:62vh; border:1px solid var(--border); border-radius:10px; background:#090e1d; }
    .excel-grid th { position:sticky; top:0; background:#0f172f; z-index:2; white-space:nowrap; }
    .excel-grid td { padding:4px 5px; vertical-align:middle; }
    .excel-grid tr.dirty { background:rgba(251,191,36,.08); }
    .excel-cell { width:100%; background:#0b1124; color:var(--text); border:1px solid transparent; border-radius:6px; padding:6px 7px; font-size:0.83rem; font-family:inherit; }
    .excel-cell:hover { border-color:var(--border); }
    .excel-cell:focus { outline:none; border-color:var(--acc); background:#0f1936; }
    .excel-cell.changed { border-color:var(--warn); background:rgba(251,191,36,.1); }
    .excel-num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; color:var(--ok); min-width:92px; }
    .offers-cards-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(310px, 1fr)); gap:14px; }
    .offer-card { background:var(--card2); border:1px solid var(--border); border-radius:12px; padding:14px; }
    .json-gui-area { width:100%; min-height:380px; background:#060a16; color:#93c5fd; border:1px solid var(--border); border-radius:10px; padding:12px; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.8rem; line-height:1.45; }
    footer.footer { margin-top:26px; padding-top:16px; border-top:1px solid var(--border); color:var(--muted); font-size:0.8rem; display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px; }
    @media (max-width:600px) { body { overflow-x:clip; } }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div>
        <h1>admin.prototypowanie.pl</h1>
        <p class="sub">Centralne zarządzanie płatnościami, testami endpointów, wysyłkami i marketplaces dla <strong>api.prototypowanie.pl</strong></p>
      </div>
      <div class="userbar">
        <span class="pill ok">Admin: {$emailSafe} (personauth.com)</span>
        <button class="btn" id="logoutBtn" type="button">Wyloguj</button>
      </div>
    </header>

    <div id="toast" class="status-toast"></div>

    <div class="tabs">
      <button class="tab active" data-tab="offers" type="button">Oferty i ceny SaaS</button>
      <button class="tab" data-tab="providers" type="button">Operatorzy płatności</button>
      <button class="tab" data-tab="tests" type="button">Testy endpointów płatności</button>
      <button class="tab" data-tab="routing" type="button">Geo-routing</button>
      <button class="tab" data-tab="shipments" type="button">Wysyłki i kurierzy</button>
      <button class="tab" data-tab="marketplaces" type="button">Marketplaces (Allegro, eBay, Amazon...)</button>
      <button class="tab" data-tab="company" type="button">Dostawcy NIP</button>
      <button class="tab" data-tab="intents" type="button">Intencje i kanały</button>
    </div>

    <section id="tab-offers" class="panel active">
      <div class="card">
        <div class="item-section-toolbar">
          <h2 class="panel-section-title">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="9" y1="3" x2="9" y2="21"/></svg>
            Centralny Rejestr Ofert i Cen SaaS
          </h2>
          <div class="section-view-toolbar">
            <button class="section-add-button" id="toggleAddOfferBtn" type="button">+ Dodaj ofertę</button>
            <div class="item-view-switch" id="global-item-view" role="group" aria-label="Tryb widoku ofert">
              <button type="button" data-item-view="table" class="active">Tabela (Excel)</button>
              <button type="button" data-item-view="cards">Karty</button>
              <button type="button" data-item-view="json">JSON GUI</button>
            </div>
          </div>
        </div>
        <p class="sub" style="margin-bottom:12px;">Edytuj komórki bezpośrednio jak w Excelu (<span class="mono">Enter</span> / <span class="mono">&uarr;&darr;</span> nawigacja, <span class="mono">Esc</span> cofnięcie, <span class="mono">Ctrl+S</span> zapis zmienionych). Zapis aktualizuje natychmiast <span class="mono">?op=offers/channel</span> dla wszystkich kanałów <span class="mono">pay.*</span> i <span class="mono">/client/payment-form.js</span>.</p>
        <div class="row2" style="margin-bottom:12px;">
          <div class="field"><label>Szukaj kanału / domeny / planu</label><input id="offerSearch" type="search" placeholder="np. pay-onitok, pay-personauth, one, multi..."></div>
          <div class="field"><label>Filtr waluty</label><select id="offerCurrencyFilter"><option value="">Wszystkie</option><option value="PLN">PLN</option><option value="EUR">EUR</option><option value="USD">USD</option></select></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center;">
          <button class="btn primary" id="saveDirtyOffersBtn" type="button" disabled>Zapisz zmienione (0)</button>
          <button class="btn" id="revertDirtyOffersBtn" type="button" disabled>Cofnij zmiany</button>
          <button class="btn" id="exportCsvBtn" type="button">Eksport CSV (Excel)</button>
          <button class="btn" id="toggleTsvPasteBtn" type="button">Wklej z Excela (TSV)</button>
          <button class="btn" id="syncDriftBtn" type="button">Sprawdź drift ze stron SaaS</button>
          <button class="btn" id="syncApplyBtn" type="button">Sync SaaS (apply)</button>
          <button class="btn" id="exportRegistryBtn" type="button">Eksportuj SSOT JSON</button>
        </div>

        <div id="tsvPasteBox" class="preview-box" style="display:none;margin-bottom:14px;">
          <div class="sub" style="margin-bottom:6px;">Wklej wiersze skopiowane z Excela / Google Sheets (kolumny rozdzielone tabulatorem: <span class="mono">channel_id [TAB] plan_id [TAB] nazwa [TAB] cena_netto [TAB] waluta [TAB] tryb [TAB] okres</span>):</div>
          <textarea id="tsvPasteInput" rows="4" style="width:100%;background:#060a16;color:#E2E8F0;border:1px solid var(--border);border-radius:8px;padding:8px;font-family:monospace;font-size:0.8rem;" placeholder="pay-onitok-com	one	Onitok One	199.00	PLN	subscription	month"></textarea>
          <div style="display:flex;gap:8px;margin-top:8px;">
            <button class="btn primary sm" id="applyTsvBtn" type="button">Zastosuj w tabeli (oznacz jako zmienione)</button>
            <button class="btn sm" id="closeTsvBtn" type="button">Zamknij</button>
          </div>
        </div>

        <div id="offersSummary" class="mono" style="color:var(--muted);margin-bottom:10px;"></div>

        <div id="offersTableWrap" class="excel-wrap">
          <table class="excel-grid">
            <thead>
              <tr>
                <th>Kanał / Domena</th>
                <th>Plan ID</th>
                <th>Nazwa planu</th>
                <th>Cena netto</th>
                <th>Waluta</th>
                <th>Tryb</th>
                <th>Okres</th>
                <th>Akt.</th>
                <th>Status / Rew.</th>
                <th>Akcje</th>
              </tr>
            </thead>
            <tbody id="offersBody"></tbody>
          </table>
        </div>

        <div id="offersCardsWrap" class="offers-cards-grid" style="display:none;"></div>

        <div id="offersJsonWrap" style="display:none;">
          <p class="sub" style="margin-bottom:8px;">Deklaratywny edytor JSON GUI (edytujesz przefiltrowane plany i zapisujesz hurtowo do centralnego rejestru):</p>
          <textarea id="offersJsonEditor" class="json-gui-area" spellcheck="false"></textarea>
          <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;">
            <button class="btn primary" id="applyJsonGuiBtn" type="button">Zastosuj zmiany z JSON GUI</button>
            <button class="btn" id="formatJsonGuiBtn" type="button">Formatuj / waliduj JSON</button>
          </div>
        </div>
      </div>

      <div class="card" id="offerCreateCard" style="display:none;">
        <h2>Dodaj / edytuj pojedynczą ofertę w rejestrze (<span class="mono">view=add</span>)</h2>
        <div class="row2">
          <div class="field"><label>channel_id</label><input id="offChannelId" placeholder="pay-personauth-com"></div>
          <div class="field"><label>plan_id</label><input id="offPlanId" placeholder="pro"></div>
          <div class="field"><label>Nazwa planu</label><input id="offName" placeholder="PersonAuth Pro"></div>
          <div class="field"><label>Cena netto (grosze/centy)</label><input id="offNetMinor" type="number" min="0" placeholder="19900"></div>
        </div>
        <div class="row2">
          <div class="field"><label>Waluta</label><select id="offCurrency"><option value="PLN">PLN</option><option value="EUR">EUR</option><option value="USD">USD</option></select></div>
          <div class="field"><label>Tryb</label><select id="offMode"><option value="payment">payment</option><option value="subscription">subscription</option></select></div>
          <div class="field"><label>Okres</label><select id="offInterval"><option value="one_time">one_time</option><option value="month">month</option><option value="year">year</option></select></div>
          <div class="field"><label>saas_catalog_url (opcjonalnie)</label><input id="offSaasUrl" placeholder="https://pay.personauth.com/api.php?op=catalog"></div>
        </div>
        <div class="row2">
          <div class="field"><label>Opis PL (sub_pl)</label><input id="offSubPl" placeholder="Krótki opis oferty"></div>
          <div class="field" style="display:flex;align-items:end;padding-bottom:6px;"><label class="check" style="margin:0;"><input id="offActive" type="checkbox" checked> Aktywna w publicznym API</label></div>
        </div>
        <button class="btn primary" id="saveOfferBtn" type="button">Zapisz ofertę i opublikuj natychmiast w API</button>
        <div class="preview-box" style="margin-top:14px;">
          <div class="sub" style="margin-bottom:6px;">Snippety osadzenia cen live na stronie SaaS (<span class="mono">https://api.prototypowanie.pl/client/live-prices.js</span>):</div>
          <pre id="offerEmbedSnippet" class="mono" style="margin:0;white-space:pre-wrap;color:#93c5fd;">&lt;span data-offer-price="start" data-offer-format="compact"&gt;4 900 PLN&lt;/span&gt;
&lt;script src="https://api.prototypowanie.pl/client/live-prices.js" data-channel="pay-personauth-com" defer&gt;&lt;/script&gt;</pre>
        </div>
      </div>

      <div class="card">
        <h2>Historia zmian cen (<span class="mono">offer_audit_log</span>)</h2>
        <div style="overflow-x:auto;">
          <table>
            <thead><tr><th>Czas</th><th>Akcja</th><th>Kanał / Plan</th><th>Aktor</th></tr></thead>
            <tbody id="offersAuditBody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <section id="tab-providers" class="panel">
      <div class="card">
        <p class="sub" style="margin-bottom:12px;">Sekrety nie są zwracane z serwera (widoczna tylko maska <span class="mono">••••1234</span>). Puste pole zachowuje aktualny sekret.</p>
        <div id="providersGrid" class="grid"></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;">
          <button class="btn primary" id="saveProvidersBtn" type="button">Zapisz operatorów w api.config.php</button>
          <button class="btn" id="probeAllPspBtn" type="button">Testuj połączenie wszystkich PSP</button>
        </div>
      </div>
    </section>

    <section id="tab-tests" class="panel">
      <div class="card">
        <h2>Testy na żywo endpointów płatności (<span class="mono">api.prototypowanie.pl</span> &amp; kanały <span class="mono">pay.*</span>)</h2>
        <div class="grid">
          <div class="card" style="margin-bottom:0;background:var(--card2);">
            <h3>1. Szybkie testy bramy i podpisów</h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
              <button class="btn" data-run-test="healthz" type="button">Testuj /api.php?op=healthz</button>
              <button class="btn" data-run-test="webhook_stripe" type="button">Testuj podpis webhook Stripe</button>
              <button class="btn" data-run-test="webhook_p24" type="button">Testuj podpis webhook P24</button>
              <button class="btn" id="probeAllPspBtn2" type="button">Testuj wszystkie PSP</button>
            </div>
            <h3>2. Test geo-routingu VAT / PSP</h3>
            <div class="row2">
              <div class="field"><label>Kraj (ISO)</label><input id="testCountry" value="PL"></div>
              <div class="field"><label>Tryb</label><select id="testMode"><option value="payment">payment</option><option value="subscription">subscription</option></select></div>
              <div class="field"><label>Waluta</label><select id="testCurrency"><option value="">auto</option><option value="PLN">PLN</option><option value="EUR">EUR</option><option value="USD">USD</option></select></div>
              <div class="field"><label>NIP / VAT-UE</label><input id="testVatId" placeholder="np. DE123456789"></div>
            </div>
            <button class="btn primary" id="runRouteTestBtn" type="button">Testuj /api.php?op=route</button>
          </div>

          <div class="card" style="margin-bottom:0;background:var(--card2);">
            <h3>3. Test pełnej sesji HMAC (<span class="mono">intents/create</span> &rarr; <span class="mono">checkout_url</span>)</h3>
            <div class="row2">
              <div class="field"><label>Kanał (HMAC z api.config.php)</label><select id="testIntentChannel"><option value="">(pierwszy aktywny)</option></select></div>
              <div class="field"><label>Kwota netto (grosze/centy)</label><input id="testIntentAmount" type="number" value="10000"></div>
            </div>
            <button class="btn primary" id="runIntentTestBtn" type="button">Utwórz testową intencję i sprawdź checkout_url</button>
            <div id="testCheckoutLinkBox" style="margin-top:10px;"></div>

            <h3 style="margin-top:16px;">4. Test kanału <span class="mono">pay.*</span> i wyszukiwania NIP</h3>
            <div class="row2">
              <div class="field"><label>Kanał z rejestru</label><select id="testRegistryChannel"></select></div>
              <div class="field"><label>NIP do testu lookup</label><input id="testNip" value="5260250274"></div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <button class="btn" id="runChannelProbeBtn" type="button">Sondy kanału (healthz + 401)</button>
              <button class="btn" id="runCompanyTestBtn" type="button">Testuj NIP lookup</button>
            </div>
          </div>
        </div>
        <pre id="testOutput" class="out">Wybierz test powyżej, aby zobaczyć wynik JSON i czasy odpowiedzi.</pre>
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

    <section id="tab-shipments" class="panel">
      <div class="card">
        <h2>Konfiguracja przewoźników (InPost, DPD, DHL, UPS, FedEx, Orlen Paczka, Poczta Polska)</h2>
        <div id="shippingGrid" class="grid"></div>
        <div style="margin-top:14px;">
          <button class="btn primary" id="saveShippingBtn" type="button">Zapisz klucze kurierów w api.config.php</button>
        </div>
      </div>

      <div class="card">
        <h2>Nadaj / utwórz przesyłkę</h2>
        <div class="row2">
          <div class="field"><label>Przewoźnik</label><select id="shpCarrier"><option value="inpost">inpost</option><option value="dpd">dpd</option><option value="dhl">dhl</option><option value="ups">ups</option><option value="fedex">fedex</option><option value="orlen_paczka">orlen_paczka</option><option value="poczta_polska">poczta_polska</option></select></div>
          <div class="field"><label>Usługa</label><input id="shpService" value="inpost_locker_standard"></div>
          <div class="field"><label>Paczkomat / punkt odbioru</label><input id="shpPoint" placeholder="np. WAW01A"></div>
          <div class="field"><label>Gabaryt / Waga (g)</label><div style="display:flex;gap:6px;"><select id="shpSize"><option value="small">Gabaryt A (small)</option><option value="medium">Gabaryt B (medium)</option><option value="large">Gabaryt C (large)</option></select><input id="shpWeight" type="number" value="1000" style="width:100px;"></div></div>
        </div>
        <div class="row2">
          <div class="field"><label>Odbiorca (imię/firma)</label><input id="shpName" placeholder="Jan Kowalski"></div>
          <div class="field"><label>E-mail odbiorcy</label><input id="shpEmail" placeholder="klient@firma.pl"></div>
          <div class="field"><label>Telefon</label><input id="shpPhone" placeholder="+48 500 600 700"></div>
          <div class="field"><label>Nr zamówienia / Marketplace Order ID</label><div style="display:flex;gap:6px;"><input id="shpExtOrder" placeholder="ORD-123"><input id="shpMpOrderId" placeholder="mpo_..." style="width:120px;"></div></div>
        </div>
        <div class="row2">
          <div class="field"><label>Ulica i nr</label><input id="shpStreet" placeholder="ul. Prosta 10"></div>
          <div class="field"><label>Kod pocztowy</label><input id="shpPostal" placeholder="00-001"></div>
          <div class="field"><label>Miasto</label><input id="shpCity" placeholder="Warszawa"></div>
          <div class="field"><label>Kraj / Intent ID</label><div style="display:flex;gap:6px;"><input id="shpCountry" value="PL" style="width:70px;"><input id="shpIntentId" placeholder="rpay_..."></div></div>
        </div>
        <label class="check"><input id="shpDispatchLive" type="checkbox"> Wyślij od razu zlecenie do API InPost ShipX (gdy przewoźnik = inpost)</label>
        <button class="btn primary" id="createShipmentBtn" type="button">Utwórz przesyłkę</button>
      </div>

      <div class="card">
        <h2>Przesyłki (<span class="mono">shipments</span>)</h2>
        <div style="overflow-x:auto;">
          <table>
            <thead><tr><th>ID / Zamówienie</th><th>Przewoźnik / Punkt</th><th>Odbiorca i adres</th><th>Nr listu</th><th>Status</th><th>Akcja</th></tr></thead>
            <tbody id="shipmentsBody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <section id="tab-marketplaces" class="panel">
      <div class="card">
        <h2>Integracje Marketplaces (Allegro, eBay, Amazon, Empik, Kaufland, Etsy, WooCommerce)</h2>
        <div id="marketplacesGrid" class="grid"></div>
        <div style="margin-top:14px;">
          <button class="btn primary" id="saveMarketplacesBtn" type="button">Zapisz integracje marketplaces w api.config.php</button>
        </div>
      </div>

      <div class="card">
        <h2>Dodaj / testowo zaimportuj zamówienie marketplace</h2>
        <div class="row2">
          <div class="field"><label>Platforma</label><select id="mpOrdPlatform"><option value="allegro">allegro</option><option value="ebay">ebay</option><option value="amazon">amazon</option><option value="empik">empik</option><option value="kaufland">kaufland</option><option value="etsy">etsy</option><option value="woocommerce">woocommerce</option></select></div>
          <div class="field"><label>ID zamówienia zewnętrznego</label><input id="mpOrdExtId" placeholder="np. 8b7c1234-..."></div>
          <div class="field"><label>Kupujący / Firma</label><input id="mpOrdName" placeholder="Anna Nowak"></div>
          <div class="field"><label>E-mail / Telefon</label><div style="display:flex;gap:6px;"><input id="mpOrdEmail" placeholder="buyer@example.com"><input id="mpOrdPhone" placeholder="+48..."></div></div>
        </div>
        <div class="row2">
          <div class="field"><label>Ulica / Paczkomat</label><div style="display:flex;gap:6px;"><input id="mpOrdStreet" placeholder="ul. Lipowa 4"><input id="mpOrdPoint" placeholder="WAW01A" style="width:110px;"></div></div>
          <div class="field"><label>Kod / Miasto / Kraj</label><div style="display:flex;gap:6px;"><input id="mpOrdPostal" placeholder="00-001" style="width:95px;"><input id="mpOrdCity" placeholder="Warszawa"><input id="mpOrdCountry" value="PL" style="width:60px;"></div></div>
          <div class="field"><label>Kwota brutto (grosze) / Waluta</label><div style="display:flex;gap:6px;"><input id="mpOrdTotal" type="number" value="19900"><input id="mpOrdCurr" value="PLN" style="width:70px;"></div></div>
        </div>
        <button class="btn primary" id="createMpOrderBtn" type="button">Zapisz zamówienie marketplace</button>
      </div>

      <div class="card">
        <h2>Zamówienia z marketplaces (<span class="mono">marketplace_orders</span>)</h2>
        <div style="overflow-x:auto;">
          <table>
            <thead><tr><th>Platforma / Zamówienie</th><th>Kupujący i dostawa</th><th>Kwota</th><th>Status realizacji</th><th>Akcja</th></tr></thead>
            <tbody id="mpOrdersBody"></tbody>
          </table>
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
            <thead><tr><th>ID</th><th>Kanał</th><th>Plan / Zamówienie</th><th>Kwota</th><th>Operator</th><th>Status</th><th>Akcje</th></tr></thead>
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

    function activateTab(tabName) {
      document.querySelectorAll('.tab').forEach(function (b) {
        b.classList.toggle('active', b.getAttribute('data-tab') === tabName);
      });
      document.querySelectorAll('.panel').forEach(function (p) {
        p.classList.toggle('active', p.id === 'tab-' + tabName);
      });
    }

    document.querySelectorAll('.tab').forEach(function (btn) {
      btn.addEventListener('click', function () {
        activateTab(btn.getAttribute('data-tab'));
      });
    });

    document.getElementById('logoutBtn').addEventListener('click', function () {
      api('auth/logout', 'POST', {}).then(function () { window.location.reload(); });
    });

    function renderConfigCards(containerId, itemsMap, dataAttr, actionHtmlFn) {
      var grid = document.getElementById(containerId);
      var html = '';
      Object.keys(itemsMap || {}).forEach(function (id) {
        var item = itemsMap[id];
        var badge = item.configured === undefined
          ? ''
          : (item.configured ? '<span class="pill ok">AKTYWNY</span>' : '<span class="pill warn">BRAK KLUCZY</span>');
        html += '<div class="card" style="margin-bottom:0;" ' + dataAttr + '="' + esc(id) + '">';
        html += '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px;"><h3>' + esc(id) + '</h3>' + badge + '</div>';
        html += '<p class="sub" style="margin-bottom:10px;">' + esc(item.label) + '</p>';
        Object.keys(item.fields || {}).forEach(function (ff) {
          html += '<div class="field"><label>' + esc(ff) + '</label><input type="text" data-kind="field" data-name="' + esc(ff) + '" value="' + esc(item.fields[ff]) + '"></div>';
        });
        Object.keys(item.secrets || {}).forEach(function (sf) {
          var meta = item.secrets[sf];
          var ph = meta.configured ? ('Zapisano: ' + meta.masked + ' (zostaw puste, aby zachować)') : 'Wpisz nowy klucz / sekret';
          html += '<div class="field"><label>' + esc(sf) + '</label><input type="password" autocomplete="new-password" data-kind="secret" data-name="' + esc(sf) + '" placeholder="' + esc(ph) + '"></div>';
        });
        Object.keys(item.booleans || {}).forEach(function (bf) {
          var chk = item.booleans[bf] ? ' checked' : '';
          html += '<label class="check"><input type="checkbox" data-kind="bool" data-name="' + esc(bf) + '"' + chk + '> ' + esc(bf) + '</label>';
        });
        if (actionHtmlFn) {
          html += actionHtmlFn(id, item);
        }
        html += '</div>';
      });
      grid.innerHTML = html;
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

    function renderProviders() {
      renderConfigCards('providersGrid', STATE.providers, 'data-provider', function (id) {
        return '<div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">'
          + '<button class="btn sm" data-probe-psp="' + esc(id) + '" type="button">Testuj połączenie</button>'
          + '<span class="mono" id="probe-psp-' + esc(id) + '"></span></div>';
      });
      document.querySelectorAll('button[data-probe-psp]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-probe-psp');
          var out = document.getElementById('probe-psp-' + id);
          out.textContent = 'Testowanie...';
          api('admin/tests/provider', 'POST', {provider: id}).then(function (d) {
            var p = d.probe;
            out.innerHTML = '<span class="pill ' + (p.ok ? 'ok' : 'err') + '">' + (p.ok ? 'OK' : 'FAIL') + ' ' + esc(p.status_code) + ' (' + esc(p.latency_ms) + 'ms)</span>';
            showToast(id + ': ' + p.summary, p.ok);
          }).catch(function (e) { out.textContent = 'ERR'; showToast(e.message, false); });
        });
      });
    }

    function renderShipping() {
      renderConfigCards('shippingGrid', STATE.shipping_providers, 'data-shipping', function (id) {
        return '<div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">'
          + '<button class="btn sm" data-probe-shp="' + esc(id) + '" type="button">Testuj API kuriera</button>'
          + '<span class="mono" id="probe-shp-' + esc(id) + '"></span></div>';
      });
      document.querySelectorAll('button[data-probe-shp]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-probe-shp');
          var out = document.getElementById('probe-shp-' + id);
          out.textContent = 'Testowanie...';
          api('admin/shipping/probe', 'POST', {carrier: id}).then(function (d) {
            var p = d.probe;
            out.innerHTML = '<span class="pill ' + (p.ok ? 'ok' : 'err') + '">' + (p.ok ? 'OK' : 'FAIL') + ' ' + esc(p.status_code) + '</span>';
            showToast(id + ': ' + p.summary, p.ok);
          }).catch(function (e) { out.textContent = 'ERR'; showToast(e.message, false); });
        });
      });

      var sb = document.getElementById('shipmentsBody');
      sb.innerHTML = (STATE.shipments || []).map(function (s) {
        var opts = ['draft', 'created', 'label_ready', 'in_transit', 'delivered', 'cancelled'].map(function (st) {
          return '<option value="' + st + '"' + (s.status === st ? ' selected' : '') + '>' + st + '</option>';
        }).join('');
        var addr = [s.recipient_name, s.recipient_street, [s.recipient_postal_code, s.recipient_city].filter(Boolean).join(' '), s.recipient_country].filter(Boolean).join(', ');
        return '<tr><td class="mono">' + esc(s.id) + '<br>' + esc(s.external_order_id || s.marketplace_order_id || s.intent_id || '-') + '</td>'
          + '<td><strong>' + esc(s.carrier) + '</strong><br><span class="mono">' + esc(s.target_point || s.service_type) + '</span></td>'
          + '<td>' + esc(addr) + '</td>'
          + '<td><input class="mono" data-shp-trk="' + esc(s.id) + '" value="' + esc(s.tracking_number) + '" placeholder="nr listu" style="width:140px;padding:4px 6px;background:var(--card2);border:1px solid var(--border);color:var(--text);border-radius:6px;"></td>'
          + '<td><select data-shp-st="' + esc(s.id) + '" style="padding:4px 6px;background:var(--card2);border:1px solid var(--border);color:var(--text);border-radius:6px;">' + opts + '</select></td>'
          + '<td style="white-space:nowrap;"><button class="btn sm primary" data-shp-save="' + esc(s.id) + '" type="button">Zapisz</button></td></tr>';
      }).join('') || '<tr><td colspan="6" class="sub">Brak przesyłek. Utwórz pierwszą powyżej lub z zamówienia marketplace.</td></tr>';

      sb.querySelectorAll('button[data-shp-save]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-shp-save');
          var trk = document.querySelector('input[data-shp-trk="' + id + '"]').value.trim();
          var st = document.querySelector('select[data-shp-st="' + id + '"]').value;
          api('admin/shipments/update', 'POST', {id: id, tracking_number: trk, status: st})
            .then(function (d) { applyState(d.state); showToast('Zaktualizowano przesyłkę ' + id, true); })
            .catch(function (e) { showToast(e.message, false); });
        });
      });
    }

    function renderMarketplaces() {
      renderConfigCards('marketplacesGrid', STATE.marketplaces, 'data-marketplace', function (id) {
        return '<div style="margin-top:8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">'
          + '<button class="btn sm" data-probe-mp="' + esc(id) + '" type="button">Testuj API</button>'
          + '<button class="btn sm primary" data-sync-mp="' + esc(id) + '" type="button">Synchronizuj zamówienia</button>'
          + '<span class="mono" id="probe-mp-' + esc(id) + '"></span></div>';
      });
      document.querySelectorAll('button[data-probe-mp]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-probe-mp');
          var out = document.getElementById('probe-mp-' + id);
          out.textContent = 'Testowanie...';
          api('admin/marketplaces/probe', 'POST', {marketplace: id}).then(function (d) {
            var p = d.probe;
            out.innerHTML = '<span class="pill ' + (p.ok ? 'ok' : 'err') + '">' + (p.ok ? 'OK' : 'FAIL') + ' ' + esc(p.status_code) + '</span>';
            showToast(id + ': ' + p.summary, p.ok);
          }).catch(function (e) { out.textContent = 'ERR'; showToast(e.message, false); });
        });
      });
      document.querySelectorAll('button[data-sync-mp]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-sync-mp');
          api('admin/marketplaces/sync', 'POST', {marketplace: id}).then(function (d) {
            applyState(d.state);
            showToast('Zsynchronizowano ' + d.sync.synced_count + ' zamówień z ' + id, true);
          }).catch(function (e) { showToast(e.message, false); });
        });
      });

      var mb = document.getElementById('mpOrdersBody');
      mb.innerHTML = (STATE.marketplace_orders || []).map(function (o) {
        var dest = [o.buyer_name, o.pickup_point ? ('Punkt: ' + o.pickup_point) : '', o.shipping_street, [o.shipping_postal_code, o.shipping_city].filter(Boolean).join(' ')].filter(Boolean).join(', ');
        return '<tr><td><strong>' + esc(o.marketplace) + '</strong><br><span class="mono">' + esc(o.external_order_id) + '</span></td>'
          + '<td>' + esc(dest) + '<br><span class="sub">' + esc(o.buyer_email) + ' ' + esc(o.buyer_phone) + '</span></td>'
          + '<td>' + (Number(o.total_minor) / 100).toFixed(2) + ' ' + esc(o.currency) + '<br><span class="sub">' + esc(o.payment_status) + '</span></td>'
          + '<td class="mono">' + esc(o.fulfillment_status) + (o.shipment_id ? '<br>' + esc(o.shipment_id) : '') + '</td>'
          + '<td><button class="btn sm primary" data-mp-ship="' + esc(o.id) + '" type="button">Utwórz wysyłkę</button></td></tr>';
      }).join('') || '<tr><td colspan="5" class="sub">Brak zamówień marketplace. Zsynchronizuj API lub dodaj testowe powyżej.</td></tr>';

      mb.querySelectorAll('button[data-mp-ship]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var oid = btn.getAttribute('data-mp-ship');
          var ord = (STATE.marketplace_orders || []).find(function (x) { return x.id === oid; });
          if (!ord) return;
          document.getElementById('shpMpOrderId').value = ord.id;
          document.getElementById('shpExtOrder').value = ord.external_order_id || '';
          document.getElementById('shpName').value = ord.buyer_name || '';
          document.getElementById('shpEmail').value = ord.buyer_email || '';
          document.getElementById('shpPhone').value = ord.buyer_phone || '';
          document.getElementById('shpStreet').value = ord.shipping_street || '';
          document.getElementById('shpPostal').value = ord.shipping_postal_code || '';
          document.getElementById('shpCity').value = ord.shipping_city || '';
          document.getElementById('shpCountry').value = ord.shipping_country || 'PL';
          document.getElementById('shpPoint').value = ord.pickup_point || '';
          activateTab('shipments');
          showToast('Wypełniono formularz wysyłki danymi zamówienia ' + ord.external_order_id, true);
        });
      });
    }

    function renderCompany() {
      renderConfigCards('companyGrid', STATE.company_providers, 'data-company', null);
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
      var sel = document.getElementById('testRegistryChannel');
      var selInt = document.getElementById('testIntentChannel');
      if (sel && selInt) {
        var chOpts = (STATE.channels || []).map(function (ch) {
          return '<option value="' + esc(ch.channel_id) + '">' + esc(ch.channel_id) + ' (' + esc(ch.domain) + ')</option>';
        }).join('');
        sel.innerHTML = chOpts;
        selInt.innerHTML = '<option value="">(pierwszy aktywny z api.config.php)</option>' + chOpts;
      }

      var ib = document.getElementById('intentsBody');
      ib.innerHTML = (STATE.intents || []).map(function (it) {
        var open = it.status === 'open';
        var act = open ? '<button class="btn sm primary" data-mark-paid="' + esc(it.id) + '" type="button">Oznacz opłacone</button> ' : '';
        act += '<button class="btn sm" data-intent-ship="' + esc(it.id) + '" type="button">Utwórz wysyłkę</button>';
        return '<tr><td class="mono">' + esc(it.id) + '</td><td>' + esc(it.channel_id) + '</td><td>' + esc(it.plan_name) + '<br><span class="mono">' + esc(it.external_order_id) + '</span></td><td>' + (Number(it.gross_minor) / 100).toFixed(2) + ' ' + esc(it.currency) + '</td><td class="mono">' + esc(it.selected_provider) + '</td><td>' + esc(it.status) + '</td><td style="white-space:nowrap;">' + act + '</td></tr>';
      }).join('') || '<tr><td colspan="7" class="sub">Brak zapisanych intencji.</td></tr>';

      ib.querySelectorAll('button[data-mark-paid]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-mark-paid');
          api('admin/intents/mark-paid', 'POST', {intent_id: id, provider: 'bank_transfer'})
            .then(function (res) { applyState(res.state); showToast('Oznaczono intencję ' + id + ' jako opłaconą.', true); })
            .catch(function (e) { showToast(e.message, false); });
        });
      });

      ib.querySelectorAll('button[data-intent-ship]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var id = btn.getAttribute('data-intent-ship');
          var it = (STATE.intents || []).find(function (x) { return x.id === id; });
          if (!it) return;
          document.getElementById('shpIntentId').value = it.id;
          document.getElementById('shpExtOrder').value = it.external_order_id || '';
          document.getElementById('shpName').value = it.buyer_name || it.buyer_email || '';
          document.getElementById('shpEmail').value = it.buyer_email || '';
          document.getElementById('shpCountry').value = it.buyer_country || 'PL';
          activateTab('shipments');
          showToast('Wypełniono wysyłkę dla intencji ' + it.id, true);
        });
      });

      document.getElementById('channelsBody').innerHTML = (STATE.channels || []).map(function (ch) {
        return '<tr><td class="mono">' + esc(ch.channel_id) + '</td><td class="mono">' + esc(ch.domain) + '</td><td>' + esc((ch.modes || []).join(', ')) + '</td><td>' + esc(ch.currency) + '</td></tr>';
      }).join('');
    }

    var OFFER_VIEW = (new URLSearchParams(window.location.search).get('item_view') || (window.innerWidth < 860 ? 'cards' : 'table'));
    if (['table', 'cards', 'json'].indexOf(OFFER_VIEW) < 0) OFFER_VIEW = 'table';
    var DIRTY_OFFERS = {};

    function syncGuiUrl(paramsObj, push) {
      var u = new URL(window.location.href);
      Object.keys(paramsObj).forEach(function (k) {
        if (paramsObj[k] == null || paramsObj[k] === '') u.searchParams.delete(k);
        else u.searchParams.set(k, String(paramsObj[k]));
      });
      if (push) history.pushState({}, '', u.toString());
      else history.replaceState({}, '', u.toString());
    }

    function setOfferView(mode) {
      OFFER_VIEW = mode;
      document.querySelectorAll('#global-item-view button[data-item-view]').forEach(function (b) {
        b.classList.toggle('active', b.getAttribute('data-item-view') === mode);
      });
      document.getElementById('offersTableWrap').style.display = mode === 'table' ? 'block' : 'none';
      document.getElementById('offersCardsWrap').style.display = mode === 'cards' ? 'grid' : 'none';
      document.getElementById('offersJsonWrap').style.display = mode === 'json' ? 'block' : 'none';
      syncGuiUrl({ item_view: mode }, false);
    }

    function updateDirtyToolbar() {
      var cnt = Object.keys(DIRTY_OFFERS).length;
      var saveBtn = document.getElementById('saveDirtyOffersBtn');
      var revBtn = document.getElementById('revertDirtyOffersBtn');
      if (saveBtn) {
        saveBtn.textContent = 'Zapisz zmienione (' + cnt + ')';
        saveBtn.disabled = cnt === 0;
      }
      if (revBtn) revBtn.disabled = cnt === 0;
    }

    function filteredOfferChannels() {
      var list = (STATE && STATE.offers_channels) || [];
      var q = (document.getElementById('offerSearch').value || '').trim().toLowerCase();
      var cf = (document.getElementById('offerCurrencyFilter').value || '').toUpperCase();
      return list.filter(function (ch) {
        if (cf && ch.currency !== cf) return false;
        if (!q) return true;
        return (ch.channel_id + ' ' + ch.domain + ' ' + ch.brand + ' ' + (ch.plans || []).map(function (p) { return p.id + ' ' + p.name; }).join(' ')).toLowerCase().indexOf(q) >= 0;
      });
    }

    function renderOffers() {
      var list = (STATE && STATE.offers_channels) || [];
      var filtered = filteredOfferChannels();
      var flatRows = [];
      filtered.forEach(function (ch) {
        (ch.plans || []).forEach(function (p) {
          flatRows.push({ ch: ch, p: p, key: ch.channel_id + '|' + p.id });
        });
      });
      document.getElementById('offersSummary').textContent = 'Kanałów: ' + filtered.length + ' / ' + list.length + ' | Wierszy ofert: ' + flatRows.length + ' | Tryb: ' + OFFER_VIEW;

      // 1. Excel-like inline spreadsheet table
      var ob = document.getElementById('offersBody');
      ob.innerHTML = flatRows.map(function (row, idx) {
        var ch = row.ch, p = row.p, k = row.key;
        var draft = DIRTY_OFFERS[k] || {};
        var isDirty = Boolean(DIRTY_OFFERS[k]);
        var nameVal = draft.name !== undefined ? draft.name : p.name;
        var netVal = draft.net_minor !== undefined ? (Number(draft.net_minor) / 100).toFixed(2) : (Number(p.net_minor || 0) / 100).toFixed(2);
        var currVal = draft.currency !== undefined ? draft.currency : (p.currency || 'PLN');
        var modeVal = draft.mode !== undefined ? draft.mode : (p.mode || 'payment');
        var intVal = draft.interval !== undefined ? draft.interval : (p.interval || 'one_time');
        var actVal = draft.active !== undefined ? draft.active : Boolean(p.active);
        return '<tr class="excel-row' + (isDirty ? ' dirty' : '') + '" data-row-idx="' + idx + '" data-offer-key="' + esc(k) + '">'
          + '<td><strong>' + esc(ch.brand) + '</strong><div class="mono">' + esc(ch.channel_id) + '</div></td>'
          + '<td class="mono">' + esc(p.id) + '</td>'
          + '<td><input class="excel-cell" data-col="0" data-field="name" data-orig="' + esc(p.name) + '" value="' + esc(nameVal) + '"></td>'
          + '<td><input class="excel-cell excel-num" data-col="1" data-field="net_price" type="number" step="0.01" min="0" data-orig="' + (Number(p.net_minor || 0) / 100).toFixed(2) + '" value="' + esc(netVal) + '"></td>'
          + '<td><select class="excel-cell" data-col="2" data-field="currency">'
            + ['PLN', 'EUR', 'USD'].map(function (c) { return '<option value="' + c + '"' + (currVal === c ? ' selected' : '') + '>' + c + '</option>'; }).join('')
          + '</select></td>'
          + '<td><select class="excel-cell" data-col="3" data-field="mode">'
            + ['payment', 'subscription'].map(function (m) { return '<option value="' + m + '"' + (modeVal === m ? ' selected' : '') + '>' + m + '</option>'; }).join('')
          + '</select></td>'
          + '<td><select class="excel-cell" data-col="4" data-field="interval">'
            + ['one_time', 'month', 'year'].map(function (iv) { return '<option value="' + iv + '"' + (intVal === iv ? ' selected' : '') + '>' + iv + '</option>'; }).join('')
          + '</select></td>'
          + '<td style="text-align:center;"><input type="checkbox" data-col="5" data-field="active"' + (actVal ? ' checked' : '') + '></td>'
          + '<td><span class="pill ' + (ch.sync_status === 'unreachable' ? 'err' : (ch.sync_status === 'drift' || ch.sync_status === 'admin-override' ? 'warn' : 'ok')) + '">' + esc(ch.sync_status) + '</span> <span class="mono">r' + esc(p.revision) + '</span></td>'
          + '<td style="white-space:nowrap;"><button class="btn sm primary" data-save-row="' + esc(k) + '" type="button">Zapisz</button> <button class="btn sm" data-sync-offer="' + esc(ch.channel_id) + '" type="button">Sync</button></td>'
          + '</tr>';
      }).join('') || '<tr><td colspan="10" class="sub">Brak dopasowanych ofert.</td></tr>';

      function recordRowEdit(tr) {
        var k = tr.getAttribute('data-offer-key');
        var parts = k.split('|');
        var ch = list.find(function (c) { return c.channel_id === parts[0]; });
        var p = ch && (ch.plans || []).find(function (x) { return x.id === parts[1]; });
        if (!ch || !p) return;
        var nameIn = tr.querySelector('[data-field="name"]');
        var netIn = tr.querySelector('[data-field="net_price"]');
        var currIn = tr.querySelector('[data-field="currency"]');
        var modeIn = tr.querySelector('[data-field="mode"]');
        var intIn = tr.querySelector('[data-field="interval"]');
        var actIn = tr.querySelector('[data-field="active"]');
        var netMinor = Math.round(Number(netIn.value || 0) * 100);
        var changed = nameIn.value.trim() !== p.name
          || netMinor !== Number(p.net_minor || 0)
          || currIn.value !== (p.currency || 'PLN')
          || modeIn.value !== (p.mode || 'payment')
          || intIn.value !== (p.interval || 'one_time')
          || Boolean(actIn.checked) !== Boolean(p.active);
        if (changed) {
          DIRTY_OFFERS[k] = {
            channel_id: ch.channel_id,
            id: p.id,
            name: nameIn.value.trim(),
            net_minor: netMinor,
            currency: currIn.value,
            mode: modeIn.value,
            interval: intIn.value,
            sub_pl: p.sub_pl || '',
            active: Boolean(actIn.checked)
          };
          tr.classList.add('dirty');
        } else {
          delete DIRTY_OFFERS[k];
          tr.classList.remove('dirty');
        }
        updateDirtyToolbar();
      }

      ob.querySelectorAll('tr.excel-row').forEach(function (tr) {
        tr.querySelectorAll('input, select').forEach(function (el) {
          el.addEventListener('change', function () {
            el.classList.add('changed');
            recordRowEdit(tr);
          });
          el.addEventListener('keydown', function (ev) {
            var rIdx = Number(tr.getAttribute('data-row-idx'));
            var col = el.getAttribute('data-col');
            if (ev.key === 'Enter' || ev.key === 'ArrowDown') {
              ev.preventDefault();
              recordRowEdit(tr);
              var next = ob.querySelector('tr[data-row-idx="' + (rIdx + 1) + '"] [data-col="' + col + '"]');
              if (next) next.focus();
            } else if (ev.key === 'ArrowUp') {
              ev.preventDefault();
              var prev = ob.querySelector('tr[data-row-idx="' + (rIdx - 1) + '"] [data-col="' + col + '"]');
              if (prev) prev.focus();
            } else if (ev.key === 'Escape' && el.hasAttribute('data-orig')) {
              el.value = el.getAttribute('data-orig');
              el.classList.remove('changed');
              recordRowEdit(tr);
            }
          });
        });
      });

      ob.querySelectorAll('[data-save-row]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var k = btn.getAttribute('data-save-row');
          var tr = ob.querySelector('tr[data-offer-key="' + k + '"]');
          if (tr) recordRowEdit(tr);
          var parts = k.split('|');
          var draft = DIRTY_OFFERS[k];
          if (!draft) { showToast('Brak zmian w wierszu ' + k, true); return; }
          api('admin/offers/upsert', 'POST', { channel_id: parts[0], plan: draft }).then(function (res) {
            delete DIRTY_OFFERS[k];
            updateDirtyToolbar();
            applyState(res.state);
            showToast('Zapisano ' + parts[0] + '/' + parts[1] + ' (' + (draft.net_minor / 100).toFixed(2) + ' ' + draft.currency + ')', true);
          }).catch(function (e) { showToast(e.message, false); });
        });
      });

      // 2. Cards view (wellmanifest/gui tablet/mobile default)
      var cw = document.getElementById('offersCardsWrap');
      cw.innerHTML = filtered.map(function (ch) {
        var pls = (ch.plans || []).map(function (p) {
          return '<div style="display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px dashed var(--border);">'
            + '<div><strong>' + esc(p.name) + '</strong> <span class="mono">(' + esc(p.id) + ')</span></div>'
            + '<div><strong>' + (Number(p.net_minor || 0) / 100).toFixed(2) + ' ' + esc(p.currency) + '</strong></div></div>';
        }).join('') || '<div class="sub">brak planów</div>';
        return '<div class="offer-card"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">'
          + '<strong>' + esc(ch.brand) + '</strong><span class="pill ' + (ch.sync_status === 'unreachable' ? 'err' : 'ok') + '">' + esc(ch.sync_status) + '</span></div>'
          + '<div class="mono" style="margin-bottom:8px;">' + esc(ch.channel_id) + ' &bull; ' + esc(ch.domain) + '</div>'
          + pls
          + '<div style="margin-top:10px;display:flex;gap:8px;"><button class="btn sm" data-sync-offer="' + esc(ch.channel_id) + '" type="button">Sync SaaS</button></div></div>';
      }).join('') || '<div class="sub">Brak dopasowanych ofert.</div>';

      // 3. JSON GUI view
      var je = document.getElementById('offersJsonEditor');
      if (je) {
        var jsonRows = flatRows.map(function (row) {
          return {
            channel_id: row.ch.channel_id,
            plan_id: row.p.id,
            name: row.p.name,
            net_price: Number((Number(row.p.net_minor || 0) / 100).toFixed(2)),
            currency: row.p.currency || 'PLN',
            mode: row.p.mode || 'payment',
            interval: row.p.interval || 'one_time',
            active: Boolean(row.p.active)
          };
        });
        je.value = JSON.stringify({ schema: 'wellmanifest.gui/offers-grid/v1', count: jsonRows.length, offers: jsonRows }, null, 2);
      }

      document.querySelectorAll('[data-sync-offer]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var cid = btn.getAttribute('data-sync-offer');
          api('admin/offers/sync-from-saas', 'POST', {channel_id: cid, apply: true}).then(function (res) {
            applyState(res.state);
            var r0 = (res.results || [])[0] || {};
            showToast('Sync ' + cid + ': status=' + (r0.status || '-') + ', applied=' + (r0.applied || 0), Boolean(r0.ok));
          }).catch(function (e) { showToast(e.message, false); });
        });
      });

      document.getElementById('offersAuditBody').innerHTML = (STATE.offers_audit || []).map(function (a) {
        return '<tr><td class="mono">' + esc(a.created_at) + '</td><td class="mono">' + esc(a.action) + '</td><td class="mono">' + esc(a.channel_id) + (a.plan_id ? '/' + esc(a.plan_id) : '') + '</td><td>' + esc(a.actor) + '</td></tr>';
      }).join('') || '<tr><td colspan="4" class="sub">Brak wpisów audytu.</td></tr>';

      var snipEl = document.getElementById('offerEmbedSnippet');
      var selCid = (document.getElementById('offChannelId').value || '').trim() || (list[0] && list[0].channel_id) || 'pay-personauth-com';
      var selCh = list.find(function (c) { return c.channel_id === selCid; }) || list[0];
      var selPid = (document.getElementById('offPlanId').value || '').trim() || (selCh && selCh.plans && selCh.plans[0] && selCh.plans[0].id) || 'starter';
      if (snipEl && selCh) {
        snipEl.textContent = '<span data-offer-price="' + selPid + '" data-offer-format="compact">...</span>\n'
          + '<script src="https://api.prototypowanie.pl/client/live-prices.js" data-channel="' + selCh.channel_id + '" defer><\/script>';
      }
      setOfferView(OFFER_VIEW);
      updateDirtyToolbar();
    }

    function applyState(st) {
      STATE = st;
      DRAFT_REGIONS = JSON.parse(JSON.stringify(st.routing.rules.regions || []));
      renderOffers();
      renderProviders();
      renderShipping();
      renderMarketplaces();
      renderCompany();
      renderRouting();
      renderIntentsAndChannels();
    }

    function showTestOutput(obj, msg, ok) {
      document.getElementById('testOutput').textContent = JSON.stringify(obj, null, 2);
      showToast(msg, ok);
    }

    function runAllPspProbes() {
      api('admin/tests/provider', 'POST', {provider: 'all'}).then(function (d) {
        showTestOutput(d.results, 'Zakończono test wszystkich operatorów PSP.', true);
      }).catch(function (e) { showToast(e.message, false); });
    }

    document.getElementById('probeAllPspBtn').addEventListener('click', runAllPspProbes);
    document.getElementById('probeAllPspBtn2').addEventListener('click', runAllPspProbes);

    document.querySelectorAll('button[data-run-test]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var t = btn.getAttribute('data-run-test');
        var payload = {test_type: t, params: {}};
        if (t === 'webhook_stripe') payload = {test_type: 'webhook_verify_test', params: {provider: 'stripe'}};
        if (t === 'webhook_p24') payload = {test_type: 'webhook_verify_test', params: {provider: 'przelewy24'}};
        api('admin/tests/endpoint', 'POST', payload).then(function (d) {
          showTestOutput(d.report, 'Test ' + t + ': ' + (d.report.ok ? 'PASS' : 'FAIL'), d.report.ok);
        }).catch(function (e) { showToast(e.message, false); });
      });
    });

    document.getElementById('runRouteTestBtn').addEventListener('click', function () {
      api('admin/tests/endpoint', 'POST', {
        test_type: 'route',
        params: {
          country: document.getElementById('testCountry').value,
          mode: document.getElementById('testMode').value,
          currency: document.getElementById('testCurrency').value,
          vat_id: document.getElementById('testVatId').value
        }
      }).then(function (d) {
        showTestOutput(d.report, 'Test /api.php?op=route: ' + (d.report.ok ? 'PASS' : 'FAIL'), d.report.ok);
      }).catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('runIntentTestBtn').addEventListener('click', function () {
      document.getElementById('testCheckoutLinkBox').innerHTML = '';
      api('admin/tests/endpoint', 'POST', {
        test_type: 'hmac_intent_checkout',
        params: {
          channel_id: document.getElementById('testIntentChannel').value,
          amount_minor: Number(document.getElementById('testIntentAmount').value || 10000),
          country: document.getElementById('testCountry').value,
          mode: document.getElementById('testMode').value,
          currency: document.getElementById('testCurrency').value,
          vat_id: document.getElementById('testVatId').value
        }
      }).then(function (d) {
        if (d.state) applyState(d.state);
        if (d.report && d.report.checkout_url) {
          document.getElementById('testCheckoutLinkBox').innerHTML = '<a class="btn primary" target="_blank" rel="noopener" href="' + esc(d.report.checkout_url) + '">Otwórz wygenerowany checkout_url &rarr;</a>';
        }
        showTestOutput(d.report, 'Test HMAC intents/create + checkout_url: ' + (d.report.ok ? 'PASS' : 'FAIL'), d.report.ok);
      }).catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('runChannelProbeBtn').addEventListener('click', function () {
      api('admin/tests/endpoint', 'POST', {
        test_type: 'channel_probe',
        params: {channel_id: document.getElementById('testRegistryChannel').value}
      }).then(function (d) {
        showTestOutput(d.report, 'Sonda kanału: ' + (d.report.ok ? 'PASS' : 'FAIL'), d.report.ok);
      }).catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('runCompanyTestBtn').addEventListener('click', function () {
      api('admin/tests/endpoint', 'POST', {
        test_type: 'company_lookup',
        params: {nip: document.getElementById('testNip').value, country: 'PL'}
      }).then(function (d) {
        showTestOutput(d.report, 'Lookup NIP zakończony.', d.report.ok);
      }).catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('saveProvidersBtn').addEventListener('click', function () {
      api('admin/providers', 'POST', {providers: collectGridPayload('data-provider')})
        .then(function (res) { applyState(res.state); showToast('Zapisano konfigurację operatorów w api.config.php.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('saveShippingBtn').addEventListener('click', function () {
      api('admin/shipping/providers', 'POST', {shipping_providers: collectGridPayload('data-shipping')})
        .then(function (res) { applyState(res.state); showToast('Zapisano przewoźników w api.config.php.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('saveMarketplacesBtn').addEventListener('click', function () {
      api('admin/marketplaces/providers', 'POST', {marketplaces: collectGridPayload('data-marketplace')})
        .then(function (res) { applyState(res.state); showToast('Zapisano konfigurację marketplaces w api.config.php.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('createShipmentBtn').addEventListener('click', function () {
      api('admin/shipments/create', 'POST', {
        carrier: document.getElementById('shpCarrier').value,
        service_type: document.getElementById('shpService').value.trim(),
        target_point: document.getElementById('shpPoint').value.trim(),
        parcel_size: document.getElementById('shpSize').value,
        weight_grams: Number(document.getElementById('shpWeight').value || 1000),
        recipient_name: document.getElementById('shpName').value.trim(),
        recipient_email: document.getElementById('shpEmail').value.trim(),
        recipient_phone: document.getElementById('shpPhone').value.trim(),
        external_order_id: document.getElementById('shpExtOrder').value.trim(),
        marketplace_order_id: document.getElementById('shpMpOrderId').value.trim(),
        recipient_street: document.getElementById('shpStreet').value.trim(),
        recipient_postal_code: document.getElementById('shpPostal').value.trim(),
        recipient_city: document.getElementById('shpCity').value.trim(),
        recipient_country: document.getElementById('shpCountry').value.trim(),
        intent_id: document.getElementById('shpIntentId').value.trim(),
        dispatch_live: Boolean(document.getElementById('shpDispatchLive').checked)
      }).then(function (res) {
        applyState(res.state);
        showToast(res.dispatch_error ? ('Utworzono lokalnie, błąd wysyłki API: ' + res.dispatch_error) : ('Utworzono przesyłkę ' + res.shipment.id), !res.dispatch_error);
      }).catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('createMpOrderBtn').addEventListener('click', function () {
      api('admin/marketplaces/orders/create', 'POST', {
        marketplace: document.getElementById('mpOrdPlatform').value,
        external_order_id: document.getElementById('mpOrdExtId').value.trim(),
        buyer_name: document.getElementById('mpOrdName').value.trim(),
        buyer_email: document.getElementById('mpOrdEmail').value.trim(),
        buyer_phone: document.getElementById('mpOrdPhone').value.trim(),
        shipping_street: document.getElementById('mpOrdStreet').value.trim(),
        pickup_point: document.getElementById('mpOrdPoint').value.trim(),
        shipping_postal_code: document.getElementById('mpOrdPostal').value.trim(),
        shipping_city: document.getElementById('mpOrdCity').value.trim(),
        shipping_country: document.getElementById('mpOrdCountry').value.trim(),
        total_minor: Number(document.getElementById('mpOrdTotal').value || 0),
        currency: document.getElementById('mpOrdCurr').value.trim()
      }).then(function (res) {
        applyState(res.state);
        showToast('Zapisano zamówienie ' + res.order.external_order_id, true);
      }).catch(function (e) { showToast(e.message, false); });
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

    document.querySelectorAll('#global-item-view button[data-item-view]').forEach(function (b) {
      b.addEventListener('click', function () { setOfferView(b.getAttribute('data-item-view')); });
    });

    document.getElementById('toggleAddOfferBtn').addEventListener('click', function () {
      var card = document.getElementById('offerCreateCard');
      var show = card.style.display === 'none';
      card.style.display = show ? 'block' : 'none';
      syncGuiUrl({ view: show ? 'add' : '' }, false);
      if (show) document.getElementById('offChannelId').focus();
    });

    async function saveAllDirtyOffers() {
      var keys = Object.keys(DIRTY_OFFERS);
      if (!keys.length) return;
      var saved = 0;
      var lastState = null;
      for (var i = 0; i < keys.length; i++) {
        var k = keys[i];
        var d = DIRTY_OFFERS[k];
        var res = await api('admin/offers/upsert', 'POST', { channel_id: d.channel_id, plan: d });
        lastState = res.state;
        delete DIRTY_OFFERS[k];
        saved++;
      }
      updateDirtyToolbar();
      if (lastState) applyState(lastState);
      showToast('Zapisano hurtowo ' + saved + ' zmienionych ofert do centralnego rejestru.', true);
    }

    document.getElementById('saveDirtyOffersBtn').addEventListener('click', function () {
      saveAllDirtyOffers().catch(function (e) { showToast(e.message, false); });
    });
    document.getElementById('revertDirtyOffersBtn').addEventListener('click', function () {
      DIRTY_OFFERS = {};
      updateDirtyToolbar();
      renderOffers();
      showToast('Cofnięto niezapisane zmiany w tabeli.', true);
    });
    document.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 's' && Object.keys(DIRTY_OFFERS).length > 0) {
        ev.preventDefault();
        saveAllDirtyOffers().catch(function (e) { showToast(e.message, false); });
      }
    });

    document.getElementById('exportCsvBtn').addEventListener('click', function () {
      var lines = ['channel_id,domain,plan_id,name,net_price,currency,mode,interval,active'];
      filteredOfferChannels().forEach(function (ch) {
        (ch.plans || []).forEach(function (p) {
          var row = [
            ch.channel_id, ch.domain, p.id,
            '"' + String(p.name || '').replace(/"/g, '""') + '"',
            (Number(p.net_minor || 0) / 100).toFixed(2),
            p.currency || 'PLN', p.mode || 'payment', p.interval || 'one_time', p.active ? '1' : '0'
          ];
          lines.push(row.join(','));
        });
      });
      var blob = new Blob(['\\uFEFF' + lines.join('\\n')], { type: 'text/csv;charset=utf-8' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = 'prototypowanie-offers.csv';
      a.click();
      showToast('Wyeksportowano ' + (lines.length - 1) + ' wierszy do CSV (Excel).', true);
    });

    document.getElementById('toggleTsvPasteBtn').addEventListener('click', function () {
      var box = document.getElementById('tsvPasteBox');
      box.style.display = box.style.display === 'none' ? 'block' : 'none';
    });
    document.getElementById('closeTsvBtn').addEventListener('click', function () {
      document.getElementById('tsvPasteBox').style.display = 'none';
    });
    document.getElementById('applyTsvBtn').addEventListener('click', function () {
      var raw = (document.getElementById('tsvPasteInput').value || '').trim();
      if (!raw) return;
      var lines = raw.split(/\\r?\\n/);
      var count = 0;
      lines.forEach(function (ln) {
        var cols = ln.split('\\t');
        if (cols.length < 4) return;
        var cid = cols[0].trim();
        var pid = cols[1].trim();
        if (!cid || !pid || cid === 'channel_id') return;
        var netMinor = Math.round(Number(String(cols[3]).replace(',', '.').replace(/[^\d.]/g, '')) * 100);
        DIRTY_OFFERS[cid + '|' + pid] = {
          channel_id: cid,
          id: pid,
          name: cols[2].trim(),
          net_minor: netMinor,
          currency: (cols[4] || 'PLN').trim().toUpperCase(),
          mode: (cols[5] || 'payment').trim(),
          interval: (cols[6] || 'one_time').trim(),
          active: true
        };
        count++;
      });
      document.getElementById('tsvPasteBox').style.display = 'none';
      renderOffers();
      showToast('Wczytano z Excela (TSV) ' + count + ' wierszy — kliknij „Zapisz zmienione”, aby opublikować.', true);
    });

    document.getElementById('formatJsonGuiBtn').addEventListener('click', function () {
      try {
        var parsed = JSON.parse(document.getElementById('offersJsonEditor').value);
        document.getElementById('offersJsonEditor').value = JSON.stringify(parsed, null, 2);
        showToast('JSON poprawny (' + ((parsed.offers || []).length) + ' pozycji).', true);
      } catch (e) {
        showToast('Błąd składni JSON: ' + e.message, false);
      }
    });
    document.getElementById('applyJsonGuiBtn').addEventListener('click', async function () {
      try {
        var parsed = JSON.parse(document.getElementById('offersJsonEditor').value);
        var items = Array.isArray(parsed.offers) ? parsed.offers : (Array.isArray(parsed) ? parsed : []);
        if (!items.length) throw new Error('Brak tablicy offers w JSON.');
        var lastState = null;
        for (var i = 0; i < items.length; i++) {
          var it = items[i];
          var res = await api('admin/offers/upsert', 'POST', {
            channel_id: it.channel_id,
            plan: {
              id: it.plan_id || it.id,
              name: it.name,
              net_minor: it.net_minor !== undefined ? Number(it.net_minor) : Math.round(Number(it.net_price || 0) * 100),
              currency: it.currency || 'PLN',
              mode: it.mode || 'payment',
              interval: it.interval || 'one_time',
              active: it.active !== false
            }
          });
          lastState = res.state;
        }
        DIRTY_OFFERS = {};
        if (lastState) applyState(lastState);
        showToast('Zapisano ' + items.length + ' ofert z edytora JSON GUI.', true);
      } catch (e) {
        showToast('Błąd JSON GUI: ' + e.message, false);
      }
    });

    document.getElementById('offerSearch').addEventListener('input', function () {
      syncGuiUrl({ filter: document.getElementById('offerSearch').value.trim() }, false);
      if (STATE) renderOffers();
    });
    document.getElementById('offerCurrencyFilter').addEventListener('change', function () {
      syncGuiUrl({ currency: document.getElementById('offerCurrencyFilter').value }, false);
      if (STATE) renderOffers();
    });

    (function restoreUrlChrome() {
      var qs = new URLSearchParams(window.location.search);
      if (qs.get('filter')) document.getElementById('offerSearch').value = qs.get('filter');
      if (qs.get('currency')) document.getElementById('offerCurrencyFilter').value = qs.get('currency');
      if (qs.get('view') === 'add') document.getElementById('offerCreateCard').style.display = 'block';
    })();

    document.getElementById('saveOfferBtn').addEventListener('click', function () {
      var cid = document.getElementById('offChannelId').value.trim();
      var pid = document.getElementById('offPlanId').value.trim();
      var saas = document.getElementById('offSaasUrl').value.trim();
      var payload = {
        channel_id: cid,
        plan: {
          id: pid,
          name: document.getElementById('offName').value.trim(),
          net_minor: Number(document.getElementById('offNetMinor').value || 0),
          currency: document.getElementById('offCurrency').value,
          mode: document.getElementById('offMode').value,
          interval: document.getElementById('offInterval').value,
          sub_pl: document.getElementById('offSubPl').value.trim(),
          active: Boolean(document.getElementById('offActive').checked)
        }
      };
      if (saas !== '') payload.channel = {saas_catalog_url: saas};
      api('admin/offers/upsert', 'POST', payload)
        .then(function (res) { applyState(res.state); showToast('Zapisano ofertę ' + cid + '/' + pid + ' — widoczna od razu w ?op=offers/channel.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('syncDriftBtn').addEventListener('click', function () {
      api('admin/offers/sync-from-saas', 'POST', {apply: false})
        .then(function (res) { applyState(res.state); showToast('Sprawdzono drift dla ' + (res.results || []).length + ' kanałów.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('syncApplyBtn').addEventListener('click', function () {
      api('admin/offers/sync-from-saas', 'POST', {apply: true})
        .then(function (res) { applyState(res.state); showToast('Zsynchronizowano oferty z ' + (res.results || []).length + ' kanałów.', true); })
        .catch(function (e) { showToast(e.message, false); });
    });

    document.getElementById('exportRegistryBtn').addEventListener('click', function () {
      api('admin/offers/export-registry', 'GET').then(function (res) {
        showToast('Eksport SSOT OK: ' + res.channels_count + ' kanałów, sha256=' + String(res.sha256).slice(0, 12), true);
      }).catch(function (e) { showToast(e.message, false); });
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
