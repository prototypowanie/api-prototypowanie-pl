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

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    $cfg = RouterConfig::load();
    AdminAuth::handleCallback($cfg, $_GET);
    header('Location: /', true, 302);
    exit;
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 403;
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $msg = $h($e->getMessage());
    $allowed = $h(AdminAuth::ALLOWED_ADMIN_EMAIL);
    echo <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Brak dostępu — admin.prototypowanie.pl</title>
  <style>
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:#0B1020; color:#E2E8F0; display:flex; align-items:center; justify-content:center; min-height:100vh; padding:20px; }
    .card { max-width:520px; background:#121932; border:1px solid #25335c; border-radius:14px; padding:24px; }
    h1 { color:#F87171; font-size:1.3rem; margin-bottom:10px; }
    p { color:#94A3B8; line-height:1.55; margin-bottom:16px; }
    .btn { display:inline-block; padding:10px 16px; border-radius:8px; background:#0284c7; color:#fff; text-decoration:none; font-weight:700; }
  </style>
</head>
<body>
  <div class="card">
    <h1>Odmowa dostępu do admin.prototypowanie.pl</h1>
    <p>{$msg}</p>
    <p>Panel akceptuje wyłącznie logowanie kontem <strong>{$allowed}</strong> przez <strong>personauth.com</strong>.</p>
    <a class="btn" href="/api.php?op=auth/login">Zaloguj ponownie przez PersonAuth</a>
  </div>
</body>
</html>
HTML;
}
