<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PROTOTYPOWANIE_ROUTER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/api-prototypowanie-app/lib')
    ? dirname(__DIR__) . '/api-prototypowanie-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/RouterConfig.php';
require_once $libDir . '/RouterStore.php';
require_once $libDir . '/RouterCheckout.php';

use Prototypowanie\PayRouter\RouterCheckout;
use Prototypowanie\PayRouter\RouterConfig;
use Prototypowanie\PayRouter\RouterStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    $cfg = RouterConfig::load();
    $id = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
    $token = trim((string)($_GET['t'] ?? $_POST['t'] ?? ''));
    if ($id === '' || $token === '') {
        http_response_code(400);
        echo 'Brak wymaganych parametrów checkout (id, t).';
        exit;
    }

    $store = new RouterStore((string)$cfg['db_path']);
    $intent = $store->getIntent($id);
    if ($intent === null) {
        http_response_code(404);
        echo 'Nie znaleziono intencji płatności.';
        exit;
    }
    if (!RouterCheckout::verifyCheckoutToken($intent, $token, $cfg)) {
        http_response_code(403);
        echo 'Nieprawidłowy podpis sesji płatności.';
        exit;
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('prototypowanie_checkout_csrf');
        session_set_cookie_params([
            'lifetime' => 1800,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    if (empty($_SESSION['checkout_csrf']) || !is_string($_SESSION['checkout_csrf'])) {
        $_SESSION['checkout_csrf'] = bin2hex(random_bytes(20));
    }
    $csrf = (string)$_SESSION['checkout_csrf'];

    $sandboxEnabled = !empty($cfg['providers']['sandbox']['enabled']);
    $bank = (array)($cfg['providers']['bank_transfer'] ?? []);
    $bankEnabled = !empty($bank['enabled']);
    $notice = '';
    $errMsg = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $action = (string)($_POST['action'] ?? '');
        $sentCsrf = (string)($_POST['csrf'] ?? '');
        if ($sentCsrf === '' || !hash_equals($csrf, $sentCsrf)) {
            http_response_code(403);
            $errMsg = 'Nieprawidłowy token formularza.';
        } elseif ($action === 'sandbox_pay') {
            if (!$sandboxEnabled) {
                http_response_code(403);
                $errMsg = 'Tryb sandbox jest wyłączony.';
            } else {
                $intent = $store->markSettled(
                    (string)$intent['id'],
                    'sandbox',
                    false,
                    'SBX-' . strtoupper(bin2hex(random_bytes(5))),
                    'sandbox:' . (string)$intent['id'],
                    ['source' => 'hosted_checkout_sandbox', 'at' => gmdate('c')]
                );
                $returnUrl = trim((string)($intent['return_url'] ?? ''));
                if ($returnUrl !== '') {
                    header('Location: ' . $returnUrl, true, 302);
                    exit;
                }
                $notice = 'Płatność testowa (sandbox) została zatwierdzona.';
            }
        }
    }

    $fmtMoney = static function (int $minor, string $currency): string {
        return number_format($minor / 100, 2, ',', ' ') . ' ' . strtoupper($currency);
    };

    $status = (string)($intent['status'] ?? 'open');
    $isSettled = in_array($status, ['paid', 'active'], true);
    $currency = (string)($intent['currency'] ?? 'PLN');
    $netFmt = $h($fmtMoney((int)$intent['amount_minor'], $currency));
    $vatFmt = $h($fmtMoney((int)$intent['vat_minor'], $currency));
    $grossFmt = $h($fmtMoney((int)$intent['gross_minor'], $currency));
    $planName = $h((string)$intent['plan_name']);
    $extOrder = $h((string)$intent['external_order_id']);
    $channelDom = $h((string)($intent['channel_domain'] ?: $intent['channel_id']));
    $buyerEmail = $h((string)$intent['buyer_email']);
    $buyerName = $h((string)($intent['buyer_name'] ?? ''));
    $buyerAddress = $h((string)($intent['buyer_address'] ?? ''));
    $buyerVatId = $h((string)($intent['buyer_vat_id'] ?? ''));
    $provider = $h((string)$intent['selected_provider']);
    $returnUrl = trim((string)($intent['return_url'] ?? ''));
    $cancelUrl = trim((string)($intent['cancel_url'] ?? ''));

    $recipient = $h((string)($bank['recipient'] ?? 'Softreck / Prototypowanie'));
    $bankName = $h((string)($bank['bank_name'] ?? ''));
    $iban = $h((string)($bank['iban'] ?? ''));

    $statusBadge = $isSettled
        ? '<span class="badge ok">OPŁACONE / AKTYWNE (' . $h($status) . ')</span>'
        : '<span class="badge open">OCZEKUJE NA PŁATNOŚĆ (' . $h($status) . ')</span>';

    $bankBlock = '';
    if (!$isSettled && $bankEnabled) {
        $ibanRow = $iban !== ''
            ? "<div class=\"kv\"><span>Numer konta (IBAN)</span><strong class=\"mono\">{$iban}</strong></div>"
            : '<div class="muted">Numer IBAN nie został jeszcze skonfigurowany w panelu admina (admin.prototypowanie.pl).</div>';
        $bankRow = $bankName !== '' ? "<div class=\"kv\"><span>Bank</span><span>{$bankName}</span></div>" : '';
        $bankBlock = <<<HTML
        <div class="box">
          <h2>Przelew tradycyjny / Proforma</h2>
          <div class="kv"><span>Odbiorca</span><strong>{$recipient}</strong></div>
          {$bankRow}
          {$ibanRow}
          <div class="kv"><span>Tytuł przelewu</span><strong class="mono">{$extOrder}</strong></div>
          <div class="kv"><span>Kwota brutto</span><strong>{$grossFmt}</strong></div>
        </div>
HTML;
    }

    $sandboxBlock = '';
    if (!$isSettled && $sandboxEnabled) {
        $sandboxBlock = <<<HTML
        <div class="box sandbox">
          <h2>Tryb testowy (Sandbox)</h2>
          <p class="muted">Żaden operator online (Stripe / Przelewy24 / Tpay / PayU) nie ma jeszcze aktywnych kluczy produkcyjnych lub wybrano tryb testowy. Możesz zasymulować pomyślną płatność i wrócić do kanału.</p>
          <form method="post">
            <input type="hidden" name="csrf" value="{$h($csrf)}">
            <input type="hidden" name="id" value="{$h($id)}">
            <input type="hidden" name="t" value="{$h($token)}">
            <input type="hidden" name="action" value="sandbox_pay">
            <button type="submit" class="btn primary">Zatwierdź płatność testową (Sandbox) &rarr;</button>
          </form>
        </div>
HTML;
    }

    $backLinks = '<div class="actions">';
    if ($returnUrl !== '' && $isSettled) {
        $backLinks .= '<a class="btn primary" href="' . $h($returnUrl) . '">Wróć do ' . $channelDom . ' &rarr;</a>';
    }
    if ($cancelUrl !== '' && !$isSettled) {
        $backLinks .= '<a class="btn ghost" href="' . $h($cancelUrl) . '">Anuluj i wróć do ' . $channelDom . '</a>';
    }
    $backLinks .= '</div>';

    $noticeHtml = $notice !== '' ? "<div class=\"msg ok\">{$h($notice)}</div>" : '';
    $errHtml = $errMsg !== '' ? "<div class=\"msg err\">{$h($errMsg)}</div>" : '';
    $buyerNameHtml = $buyerName !== '' ? "<div class=\"kv\"><span>Nazwa / Firma</span><span>{$buyerName}</span></div>" : '';
    $buyerVatHtml = $buyerVatId !== '' ? "<div class=\"kv\"><span>NIP / VAT</span><span class=\"mono\">{$buyerVatId}</span></div>" : '';
    $buyerAddrHtml = $buyerAddress !== '' ? "<div class=\"kv\"><span>Adres</span><span>{$buyerAddress}</span></div>" : '';

    echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Checkout {$planName} — prototypowanie.pl</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(900px 500px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); min-height:100vh; padding:28px 16px 48px; }
    .wrap { max-width:680px; margin:0 auto; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:16px; padding:24px; margin-bottom:16px; }
    .top { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
    h1 { font-size:1.5rem; }
    h2 { font-size:1.05rem; margin-bottom:10px; }
    .badge { display:inline-block; padding:4px 10px; border-radius:999px; font-size:0.78rem; font-weight:700; }
    .badge.ok { background:rgba(52,211,153,.14); color:var(--ok); border:1px solid rgba(52,211,153,.4); }
    .badge.open { background:rgba(251,191,36,.12); color:var(--warn); border:1px solid rgba(251,191,36,.4); }
    .kv { display:flex; justify-content:space-between; gap:16px; padding:7px 0; border-bottom:1px solid rgba(37,51,92,.6); font-size:0.92rem; }
    .kv:last-child { border-bottom:none; }
    .kv span { color:var(--muted); }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; }
    .muted { color:var(--muted); font-size:0.88rem; margin:8px 0 12px; line-height:1.5; }
    .box { background:#0d1429; border:1px solid var(--border); border-radius:12px; padding:16px; margin-top:14px; }
    .box.sandbox { border-color:rgba(56,189,248,.45); }
    .btn { display:inline-block; padding:11px 18px; border-radius:10px; border:1px solid var(--border); font-weight:700; font-size:0.95rem; cursor:pointer; text-decoration:none; }
    .btn.primary { background:linear-gradient(135deg,#0284c7,#2563eb); color:#fff; border:none; }
    .btn.ghost { background:transparent; color:var(--muted); }
    .actions { display:flex; gap:12px; flex-wrap:wrap; margin-top:16px; }
    .msg { padding:12px 14px; border-radius:10px; margin-bottom:14px; font-size:0.92rem; }
    .msg.ok { background:rgba(52,211,153,.14); border:1px solid rgba(52,211,153,.4); color:var(--ok); }
    .msg.err { background:rgba(248,113,113,.14); border:1px solid rgba(248,113,113,.4); color:var(--err); }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <div class="top">
        <div>
          <div class="muted" style="margin:0 0 4px;">Kanał: <strong>{$channelDom}</strong> &bull; Operator: <span class="mono">{$provider}</span></div>
          <h1>{$planName}</h1>
        </div>
        {$statusBadge}
      </div>
      {$noticeHtml}
      {$errHtml}
      <div class="kv"><span>Nr zamówienia</span><strong class="mono">{$extOrder}</strong></div>
      <div class="kv"><span>Nabywca (e-mail)</span><span>{$buyerEmail}</span></div>
      {$buyerNameHtml}
      {$buyerVatHtml}
      {$buyerAddrHtml}
      <div class="kv"><span>Netto</span><span>{$netFmt}</span></div>
      <div class="kv"><span>VAT</span><span>{$vatFmt}</span></div>
      <div class="kv"><span>Do zapłaty (brutto)</span><strong style="font-size:1.1rem;color:var(--acc);">{$grossFmt}</strong></div>
      {$bankBlock}
      {$sandboxBlock}
      {$backLinks}
    </div>
  </div>
</body>
</html>
HTML;
} catch (\Throwable $e) {
    http_response_code(500);
    echo 'Checkout error: ' . $h($e->getMessage());
}
