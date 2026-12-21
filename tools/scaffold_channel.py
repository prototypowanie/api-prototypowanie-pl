#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
"""Generate standardized pay-[domena]-com payment channel repositories from channels.registry.json."""

from __future__ import annotations

import argparse
import json
import os
import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
REGISTRY_PATH = ROOT / "config" / "channels.registry.json"


def write_text(path: Path, content: str, executable: bool = False) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(content, encoding="utf-8")
    if executable:
        os.chmod(path, 0o755)


def php_str(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def generate_channel(ch: dict, target_dir: Path, router_url: str, issuer: str) -> None:
    org = ch["org"]
    repo = ch["repo"]
    domain = ch["domain"]
    parent_domain = ch["parent_domain"]
    plesk_host = str(ch.get("plesk_host") or "plesk")
    brand = ch["brand"]
    channel_id = ch["channel_id"]
    client_id = ch["personauth_client_id"]
    plans_json = json.dumps(ch["plans"], ensure_ascii=False, indent=2)
    domain_slug = domain.replace(".", "-")
    private_dir = f"/var/www/vhosts/{parent_domain}/{channel_id}-private"
    app_lib_dir = f"/var/www/vhosts/{parent_domain}/{channel_id}-app/lib"
    httpdocs_dir = f"/var/www/vhosts/{parent_domain}/{domain}"

    # 1. ChannelConfig.php
    write_text(
        target_dir / "app/lib/ChannelConfig.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\\Channel;

/**
 * Configuration loader for payment channel {domain}.
 */
final class ChannelConfig
{{
    public const CHANNEL_ID = {php_str(channel_id)};
    public const DOMAIN = {php_str(domain)};
    public const PARENT_DOMAIN = {php_str(parent_domain)};
    public const BRAND = {php_str(brand)};
    public const DEFAULT_CONFIG_FILE = {php_str(private_dir + '/channel.config.php')};
    public const DEFAULT_DB_FILE = {php_str(private_dir + '/channel.sqlite')};

    public static function load(): array
    {{
        $envCfg = getenv('PAY_CHANNEL_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {{
            $loaded = [];
        }}
        $envDb = getenv('PAY_CHANNEL_DB');
        $dbPath = (is_string($envDb) && $envDb !== '') ? $envDb : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);
        $envRouter = getenv('PAY_ROUTER_API_URL');
        $routerUrl = (is_string($envRouter) && $envRouter !== '')
            ? $envRouter
            : (string)($loaded['router_api_url'] ?? {php_str(router_url)});

        return [
            'channel_id' => self::CHANNEL_ID,
            'domain' => self::DOMAIN,
            'parent_domain' => self::PARENT_DOMAIN,
            'brand' => self::BRAND,
            'base_url' => rtrim((string)($loaded['base_url'] ?? ('https://' . self::DOMAIN)), '/'),
            'router_api_url' => rtrim($routerUrl, '/'),
            'channel_secret' => (string)($loaded['channel_secret'] ?? (string)(getenv('PAY_CHANNEL_SECRET') ?: '')),
            'db_path' => $dbPath,
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? {php_str(issuer)}), '/'),
            'personauth_client_id' => (string)($loaded['personauth_client_id'] ?? {php_str(client_id)}),
            'personauth_redirect_uri' => (string)($loaded['personauth_redirect_uri'] ?? ('https://' . self::DOMAIN . '/auth-callback.php')),
            'allow_loopback' => (bool)($loaded['allow_loopback'] ?? (getenv('PAY_CHANNEL_ALLOW_LOOPBACK') === '1')),
        ];
    }}

    public static function plans(): array
    {{
        $json = <<<'JSON'
{plans_json}
JSON;
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }}
}}
""",
    )

    # 2. ChannelAuth.php (strict PersonAuth OIDC + PKCE login gate)
    write_text(
        target_dir / "app/lib/ChannelAuth.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\\Channel;

use RuntimeException;

/**
 * Mandatory PersonAuth OIDC + PKCE S256 login gate for {domain}.
 */
final class ChannelAuth
{{
    public static function startSession(): void
    {{
        if (session_status() === PHP_SESSION_ACTIVE) {{
            return;
        }}
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('pay_{channel_id.replace("-", "_")}');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {{
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }}
    }}

    public static function csrfToken(): string
    {{
        self::startSession();
        return (string)$_SESSION['csrf'];
    }}

    public static function actor(array $cfg): ?array
    {{
        if (PHP_SAPI === 'cli-server' && !empty($cfg['allow_loopback'])) {{
            $testEmail = getenv('PAY_CHANNEL_TEST_ACTOR_EMAIL');
            if (is_string($testEmail) && filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {{
                self::startSession();
                return [
                    'sub' => 'pa_test_' . substr(hash('sha256', $testEmail), 0, 16),
                    'email' => strtolower(trim($testEmail)),
                    'exp' => time() + 3600,
                ];
            }}
        }}
        self::startSession();
        $u = $_SESSION['channel_user'] ?? null;
        if (!is_array($u) || empty($u['sub']) || empty($u['email']) || ((int)($u['exp'] ?? 0)) < time()) {{
            unset($_SESSION['channel_user']);
            return null;
        }}
        return $u;
    }}

    public static function requireUser(array $cfg): array
    {{
        $actor = self::actor($cfg);
        if ($actor === null) {{
            throw new RuntimeException('Kanał płatności dostępny wyłącznie dla zalogowanych użytkowników PersonAuth.', 401);
        }}
        return $actor;
    }}

    public static function requireCsrf(): void
    {{
        self::startSession();
        if (($_SERVER['HTTP_X_PAY_CHANNEL'] ?? '') !== '1') {{
            throw new RuntimeException('Brak wymaganego nagłówka X-Pay-Channel: 1.', 403);
        }}
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['csrf'] ?? '');
        if ($sent === '' || $expected === '' || !hash_equals($expected, $sent)) {{
            throw new RuntimeException('Nieprawidłowy token CSRF.', 403);
        }}
    }}

    private static function b64url(string $bin): string
    {{
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }}

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {{
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {{
            throw new RuntimeException('Błąd konfiguracji klienta PersonAuth.', 503);
        }}
        $ch = curl_init($url);
        if ($ch === false) {{
            throw new RuntimeException('Nie można zainicjalizować cURL.', 503);
        }}
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {{
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }}
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($form !== null) {{
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }}
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || !in_array($code, [200, 204], true)) {{
            throw new RuntimeException('Dostawca PersonAuth zwrócił błąd HTTP ' . $code . '.', 502);
        }}
        if ($url === $issuer . '/oauth/revoke') {{
            return [];
        }}
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {{
            throw new RuntimeException('Nieprawidłowy JSON z PersonAuth.', 502);
        }}
        return $decoded;
    }}

    public static function beginLogin(array $cfg, string $plan = ''): never
    {{
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $_SESSION['oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'plan' => preg_match('/^[a-z0-9-]{{1,40}}$/', $plan) === 1 ? $plan : '',
            'exp' => time() + 300,
        ];
        $authUrl = $issuer . '/oauth/authorize?' . http_build_query([
            'client_id' => $cfg['personauth_client_id'],
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }}

    public static function handleCallback(array $cfg, array $query): string
    {{
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $clientId = (string)$cfg['personauth_client_id'];
        $flow = $_SESSION['oauth_flow'] ?? null;
        unset($_SESSION['oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {{
            throw new RuntimeException('Sesja logowania wygasła.', 403);
        }}
        $state = (string)($query['state'] ?? '');
        if ($state === '' || !hash_equals((string)$flow['state'], $state)) {{
            throw new RuntimeException('Nieprawidłowy parametr state.', 403);
        }}
        if (!empty($query['error'])) {{
            throw new RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }}
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $issuer);
        if ($code === '' || strlen($code) > 2048 || $iss !== $issuer) {{
            throw new RuntimeException('Nieprawidłowy kod autoryzacji.', 403);
        }}
        $tokenResp = self::fetchJson($issuer . '/oauth/token', $issuer, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {{
            throw new RuntimeException('Brak tokenu dostępu PersonAuth.', 502);
        }}
        try {{
            $info = self::fetchJson($issuer . '/oauth/userinfo', $issuer, null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $issuer
                || ($info['client_id'] ?? '') !== $clientId
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || empty($info['sub'])) {{
                throw new RuntimeException('Wymagane zweryfikowane konto PersonAuth.', 403);
            }}
            session_regenerate_id(true);
            $_SESSION['channel_user'] = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'exp' => time() + 3600,
            ];
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }} finally {{
            try {{
                self::fetchJson($issuer . '/oauth/revoke', $issuer, ['client_id' => $clientId, 'token' => $accessToken]);
            }} catch (\\Throwable) {{
            }}
        }}
        return (string)($flow['plan'] ?? '');
    }}

    public static function logout(): void
    {{
        self::startSession();
        unset($_SESSION['channel_user'], $_SESSION['oauth_flow']);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }}
}}
""",
    )

    # 3. ChannelRouterClient.php
    write_text(
        target_dir / "app/lib/ChannelRouterClient.php",
        """<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\\Channel;

/**
 * Client forwarding geo-routing and payment/subscription intents to api.prototypowanie.pl.
 */
final class ChannelRouterClient
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public static function sign(string $ts, string $raw, string $secret): string
    {
        return hash_hmac('sha256', $ts . '.' . $raw, $secret);
    }

    public static function localGeoFallback(string $country, string $mode, string $currency, string $vatId): array
    {
        $cc = strtoupper(trim($country)) ?: 'PL';
        $normMode = $mode === 'subscription' ? 'subscription' : 'payment';
        $cleanVat = strtoupper((string)preg_replace('/[\\s-]+/', '', trim($vatId)));
        if ($cc === 'PL') {
            $region = 'PL';
            $vatBps = 2300;
            $vatRule = 'PL VAT 23%';
            $order = $normMode === 'subscription'
                ? ['stripe', 'przelewy24', 'tpay', 'payu', 'bank_transfer', 'sandbox']
                : ['przelewy24', 'tpay', 'payu', 'stripe', 'bank_transfer', 'sandbox'];
        } elseif (in_array($cc, self::EU_COUNTRIES, true)) {
            $region = 'EU';
            $hasVat = preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1;
            $vatBps = $hasVat ? 0 : 2300;
            $vatRule = $hasVat ? 'EU Reverse Charge 0% (VAT-UE)' : 'EU bez aktywnego VAT-UE (23%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        } else {
            $region = 'GLOBAL';
            $vatBps = 0;
            $vatRule = 'Eksport usług poza UE (0%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        }
        return [
            'routing_version' => 'prototypowanie.pay-router/local-fallback',
            'routing_source' => 'local-geo-fallback',
            'country' => $cc,
            'region' => $region,
            'mode' => $normMode,
            'billing_entity' => [
                'id' => $region === 'PL' ? 'prototypowanie-pl' : ($region === 'EU' ? 'prototypowanie-pl-eu' : 'prototypowanie-pl-global'),
                'legal_name' => 'prototypowanie.pl',
                'country' => 'PL',
            ],
            'currency' => strtoupper($currency ?: 'PLN'),
            'vat_bps' => $vatBps,
            'vat_rule' => $vatRule,
            'provider_order' => $order,
            'selected_provider' => 'bank_transfer',
        ];
    }

    public static function resolveAndCreateIntent(array $cfg, array $payload): array
    {
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        $secret = (string)($cfg['channel_secret'] ?? '');
        $cc = (string)($payload['buyer_country'] ?? 'PL');
        $mode = (string)($payload['mode'] ?? 'payment');
        $curr = (string)($payload['currency'] ?? 'PLN');
        $vatId = (string)($payload['buyer_vat_id'] ?? '');

        if ($routerUrl !== '' && $secret !== '' && extension_loaded('curl')) {
            $url = $routerUrl . '/api.php?op=intents/create';
            $parts = parse_url($url);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            if ($isLoop || ($parts['scheme'] ?? '') === 'https') {
                $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
                $ts = (string)time();
                $sig = self::sign($ts, $raw, $secret);
                $ch = curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $raw,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT => 6,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                        CURLOPT_HTTPHEADER => [
                            'Content-Type: application/json; charset=utf-8',
                            'X-Channel-Id: ' . (string)$cfg['channel_id'],
                            'X-Router-Timestamp: ' . $ts,
                            'X-Router-Signature: ' . $sig,
                        ],
                    ]);
                    $resp = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = is_string($resp) ? json_decode($resp, true) : null;
                    if (is_array($decoded) && $code >= 200 && $code < 300 && !empty($decoded['ok'])) {
                        return [
                            'routing_source' => 'api.prototypowanie.pl',
                            'route' => (array)$decoded['route'],
                            'intent' => (array)$decoded['intent'],
                        ];
                    }
                }
            }
        }

        $route = self::localGeoFallback($cc, $mode, $curr, $vatId);
        return [
            'routing_source' => 'local-geo-fallback',
            'route' => $route,
            'intent' => null,
        ];
    }

    public static function lookupCompany(array $cfg, string $nip, string $country = 'PL'): array
    {
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        $secret = (string)($cfg['channel_secret'] ?? '');
        if ($routerUrl === '' || $secret === '' || !extension_loaded('curl')) {
            throw new \\RuntimeException('Brak skonfigurowanego połączenia z centralnym routerem api.prototypowanie.pl.', 503);
        }
        $url = $routerUrl . '/api.php?op=company/lookup';
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            throw new \\RuntimeException('Wymagany adres HTTPS routera firm.', 503);
        }
        $raw = json_encode([
            'nip' => trim($nip),
            'country' => strtoupper(trim($country)) ?: 'PL',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string)time();
        $sig = self::sign($ts, $raw, $secret);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \\RuntimeException('Nie można zainicjalizować zapytania cURL.', 503);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Channel-Id: ' . (string)$cfg['channel_id'],
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['ok'])) {
            return $decoded;
        }
        return ['ok' => false, 'status' => $code, 'error' => $err];
    }

    public static function fetchLivePlans(array $cfg): array
    {
        $fallback = ChannelConfig::plans();
        $fallbackSha = hash('sha256', json_encode($fallback, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
        $routerUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        if ($routerUrl === '' || !extension_loaded('curl')) {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        $url = $routerUrl . '/api.php?op=offers/channel&channel=' . rawurlencode((string)$cfg['channel_id']);
        $parts = parse_url($url);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        $livePlans = is_array($decoded['channel']['plans'] ?? null) ? $decoded['channel']['plans'] : [];
        if ($code === 200 && !empty($decoded['ok']) && $livePlans !== []) {
            $sha = (string)($decoded['channel']['plans_sha256'] ?? hash('sha256', json_encode($livePlans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]'));
            return ['source' => 'api.prototypowanie.pl', 'plans' => $livePlans, 'plans_sha256' => $sha];
        }
        return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => $fallbackSha];
    }
}
""",
    )

    # 4. ChannelStore.php
    write_text(
        target_dir / "app/lib/ChannelStore.php",
        """<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\\Channel;

use PDO;
use RuntimeException;

/**
 * SQLite store for authenticated customer payment and subscription orders per channel.
 */
final class ChannelStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy kanału.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS channel_orders (
    id TEXT PRIMARY KEY,
    customer_sub TEXT NOT NULL,
    customer_email TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    mode TEXT NOT NULL,
    billing_interval TEXT NOT NULL,
    currency TEXT NOT NULL,
    net_minor INTEGER NOT NULL,
    vat_bps INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    buyer_country TEXT NOT NULL,
    buyer_vat_id TEXT NOT NULL DEFAULT '',
    router_intent_id TEXT NOT NULL DEFAULT '',
    routing_source TEXT NOT NULL DEFAULT '',
    selected_provider TEXT NOT NULL DEFAULT '',
    geo_route_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL,
    created_at TEXT NOT NULL
);
SQL);
    }

    public function createOrder(array $actor, array $plan, array $input, array $routed): array
    {
        $route = (array)($routed['route'] ?? []);
        $intent = is_array($routed['intent'] ?? null) ? $routed['intent'] : [];
        $net = (int)$plan['net_minor'];
        $vatBps = (int)($route['vat_bps'] ?? 2300);
        $vat = (int)round($net * ($vatBps / 10000));
        $gross = $net + $vat;
        $id = trim((string)($input['external_order_id'] ?? ('ch_' . bin2hex(random_bytes(10)))));
        $now = gmdate('c');

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO channel_orders (
    id, customer_sub, customer_email, plan_id, plan_name, mode, billing_interval,
    currency, net_minor, vat_bps, vat_minor, gross_minor, buyer_country, buyer_vat_id,
    router_intent_id, routing_source, selected_provider, geo_route_json, status, created_at
) VALUES (
    :id, :sub, :email, :pid, :pname, :mode, :ival,
    :curr, :net, :vbps, :vat, :gross, :cc, :vatid,
    :riid, :rsrc, :prov, :rjson, 'routed', :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':sub' => (string)$actor['sub'],
            ':email' => (string)$actor['email'],
            ':pid' => (string)$plan['id'],
            ':pname' => (string)$plan['name'],
            ':mode' => (string)$plan['mode'],
            ':ival' => (string)$plan['interval'],
            ':curr' => (string)($plan['currency'] ?? $route['currency'] ?? 'PLN'),
            ':net' => $net,
            ':vbps' => $vatBps,
            ':vat' => $vat,
            ':gross' => $gross,
            ':cc' => (string)($route['country'] ?? 'PL'),
            ':vatid' => trim((string)($input['buyer_vat_id'] ?? '')),
            ':riid' => (string)($intent['id'] ?? ''),
            ':rsrc' => (string)($routed['routing_source'] ?? 'local-geo-fallback'),
            ':prov' => (string)($route['selected_provider'] ?? 'bank_transfer'),
            ':rjson' => json_encode($route, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => $now,
        ]);
        $q = $this->pdo->prepare('SELECT * FROM channel_orders WHERE id = :id LIMIT 1');
        $q->execute([':id' => $id]);
        return $q->fetch() ?: throw new RuntimeException('Błąd zapisu zamówienia kanału.', 500);
    }

    public function listByCustomer(string $email): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM channel_orders WHERE lower(customer_email) = lower(:e) ORDER BY created_at DESC');
        $stmt->execute([':e' => $email]);
        return $stmt->fetchAll() ?: [];
    }
}
""",
    )

    # 5. ChannelRenderer.php
    write_text(
        target_dir / "app/lib/ChannelRenderer.php",
        """<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\\Channel;

/**
 * Auth-gated HTML UI for a pay-[domena]-com payment & subscription channel.
 */
final class ChannelRenderer
{
    public static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function renderLoginGate(array $cfg): string
    {
        $brand = self::h((string)$cfg['brand']);
        $domain = self::h((string)$cfg['domain']);
        $parent = self::h((string)$cfg['parent_domain']);
        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$brand} Pay — Logowanie wymagane</title>
  <style>
    body { margin:0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:#0B1020; color:#E2E8F0; display:grid; place-items:center; min-height:100vh; padding:20px; }
    .box { max-width:520px; width:100%; background:#121932; border:1px solid #25335c; border-radius:16px; padding:28px; }
    .pill { display:inline-block; padding:4px 10px; border-radius:999px; border:1px solid #25335c; color:#FBBF24; font-size:0.78rem; font-weight:700; margin-bottom:12px; }
    h1 { font-size:1.5rem; margin:0 0 10px; }
    p { color:#94A3B8; font-size:0.94rem; line-height:1.55; margin:0 0 18px; }
    .btn { display:inline-flex; padding:11px 18px; border-radius:10px; background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; text-decoration:none; font-weight:600; }
    .back { display:inline-block; margin-top:14px; color:#38BDF8; font-size:0.88rem; text-decoration:none; }
  </style>
</head>
<body>
  <div class="box">
    <div class="pill">PersonAuth Required &bull; HTTP 401</div>
    <h1>Kanał płatności {$brand} (<span style="color:#38BDF8;">{$domain}</span>)</h1>
    <p>Ten kanał płatności i subskrypcji jest dostępny wyłącznie dla zalogowanych użytkowników. Zaloguj się przez PersonAuth (OTP e-mail), aby zarządzać subskrypcją i przekazać płatność do centralnego routera <strong>api.prototypowanie.pl</strong>.</p>
    <a class="btn" href="/api.php?op=auth/login">Zaloguj się przez PersonAuth &rarr;</a><br>
    <a class="back" href="https://{$parent}">&larr; Wróć do {$parent}</a>
  </div>
</body>
</html>
HTML;
    }

    public static function renderPortal(array $cfg, array $actor, array $plans, array $orders, string $csrf): string
    {
        $brand = self::h((string)$cfg['brand']);
        $domain = self::h((string)$cfg['domain']);
        $email = self::h((string)$actor['email']);
        $routerUrl = self::h((string)$cfg['router_api_url']);
        $plansJson = json_encode($plans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $ordersJson = json_encode($orders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $csrfJson = json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';

        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$brand} Pay — Kanał płatności i subskrypcji</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:var(--bg); color:var(--text); line-height:1.55; padding:24px 18px 54px; }
    .wrap { max-width:980px; margin:0 auto; }
    header { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding-bottom:18px; border-bottom:1px solid var(--border); margin-bottom:24px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:22px; margin-bottom:20px; }
    h1 { font-size:1.55rem; } h2 { font-size:1.15rem; margin-bottom:10px; }
    .sub { color:var(--muted); font-size:0.9rem; margin-bottom:12px; }
    label { display:block; font-size:0.84rem; color:var(--muted); margin:10px 0 4px; }
    input, select { width:100%; background:#0B1020; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:9px 11px; }
    .row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
    @media (max-width:720px) { .row2 { grid-template-columns:1fr; } }
    .vat-row { display:flex; gap:8px; align-items:stretch; }
    .vat-row input { flex:1; min-width:0; }
    .status-note { margin-top:8px; padding:8px 10px; border-radius:8px; font-size:0.82rem; border:1px solid var(--border); background:#0B1020; color:var(--muted); }
    .status-note.ok { color:var(--ok); border-color:rgba(52,211,153,.4); }
    .status-note.err { color:#fecaca; border-color:rgba(248,113,113,.4); }
    .status-note.loading { color:var(--acc); border-color:rgba(56,189,248,.4); }
    .btn { display:inline-flex; align-items:center; justify-content:center; padding:10px 16px; border-radius:9px; border:1px solid transparent; background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; font-weight:600; cursor:pointer; margin-top:14px; }
    .btn-sm { margin-top:0; padding:8px 12px; font-size:0.84rem; white-space:nowrap; }
    .btn-ghost { background:#0d1429; border-color:var(--border); color:var(--text); }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.82rem; }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div><strong>{$domain}</strong> &bull; Kanał płatności {$brand} <span class="mono" style="color:var(--ok);">({$email})</span></div>
      <div class="mono">Router: {$routerUrl}</div>
    </header>
    <div class="card">
      <h1>Wybierz plan / subskrypcję</h1>
      <p class="sub">Kanał przekazuje intencję płatności z Twoim krajem rozliczeniowym do centralnego routera <strong>api.prototypowanie.pl</strong>.</p>
      <form id="chForm">
        <label>Plan</label><select id="planSel"></select>
        <div class="row2">
          <div>
            <label for="vatIn">NIP / VAT-UE (autouzupełnianie)</label>
            <div class="vat-row">
              <input id="vatIn" placeholder="np. 5252344078, IE6388047V, DE123456789">
              <button id="lookupVatBtn" class="btn btn-ghost btn-sm" type="button">Pobierz dane firmy</button>
            </div>
          </div>
          <div>
            <label for="ccSel">Kraj rozliczeniowy (operator wg lokalizacji)</label>
            <select id="ccSel">
              <option value="PL">PL — Polska (VAT 23%)</option>
              <option value="DE">DE — Niemcy (UE)</option>
              <option value="CZ">CZ — Czechy (UE)</option>
              <option value="SK">SK — Słowacja (UE)</option>
              <option value="LT">LT — Litwa (UE)</option>
              <option value="NL">NL — Holandia (UE)</option>
              <option value="FR">FR — Francja (UE)</option>
              <option value="IE">IE — Irlandia (UE)</option>
              <option value="AT">AT — Austria (UE)</option>
              <option value="BE">BE — Belgia (UE)</option>
              <option value="BG">BG — Bułgaria (UE)</option>
              <option value="HR">HR — Chorwacja (UE)</option>
              <option value="CY">CY — Cypr (UE)</option>
              <option value="DK">DK — Dania (UE)</option>
              <option value="EE">EE — Estonia (UE)</option>
              <option value="FI">FI — Finlandia (UE)</option>
              <option value="GR">GR — Grecja (UE)</option>
              <option value="ES">ES — Hiszpania (UE)</option>
              <option value="LU">LU — Luksemburg (UE)</option>
              <option value="LV">LV — Łotwa (UE)</option>
              <option value="MT">MT — Malta (UE)</option>
              <option value="PT">PT — Portugalia (UE)</option>
              <option value="RO">RO — Rumunia (UE)</option>
              <option value="SI">SI — Słowenia (UE)</option>
              <option value="SE">SE — Szwecja (UE)</option>
              <option value="HU">HU — Węgry (UE)</option>
              <option value="IT">IT — Włochy (UE)</option>
              <option value="GB">GB — Wielka Brytania (Eksport 0%)</option>
              <option value="CH">CH — Szwajcaria (Eksport 0%)</option>
              <option value="NO">NO — Norwegia (Eksport 0%)</option>
              <option value="US">US — USA (Global 0%)</option>
            </select>
          </div>
        </div>
        <div id="vatStatus" class="status-note" aria-live="polite">Wpisz NIP lub VAT-UE, aby pobrać dane firmy z centralnego routera api.prototypowanie.pl.</div>
        <label for="nameIn">Nazwa firmy / nabywcy</label><input id="nameIn" placeholder="Firma Sp. z o.o.">
        <label for="addrIn">Adres rozliczeniowy</label><input id="addrIn" placeholder="ul. Przykładowa 1, 00-001 Warszawa">
        <button class="btn" type="submit">Utwórz przekierowaną sesję płatności</button>
      </form>
      <pre id="chOut" class="mono" style="margin-top:12px;"></pre>
    </div>
    <div class="card">
      <h2>Moje przekierowane płatności i subskrypcje</h2>
      <div id="ordersBox"></div>
    </div>
  </div>
  <script>
    (function () {
      var PLANS = {$plansJson};
      var ORDERS = {$ordersJson};
      var CSRF = {$csrfJson};
      var sel = document.getElementById('planSel');
      var vatIn = document.getElementById('vatIn');
      var ccSel = document.getElementById('ccSel');
      var nameIn = document.getElementById('nameIn');
      var addrIn = document.getElementById('addrIn');
      var lookupBtn = document.getElementById('lookupVatBtn');
      var vatStatus = document.getElementById('vatStatus');
      var vatTimer = null;
      var lastKey = '';

      sel.innerHTML = PLANS.map(function (p) {
        return '<option value="' + p.id + '">' + p.name + ' (' + (p.net_minor/100).toFixed(2) + ' ' + p.currency + ' / ' + p.interval + ')</option>';
      }).join('');
      function setVatStatus(cls, text) {
        if (!vatStatus) return;
        vatStatus.className = 'status-note' + (cls ? (' ' + cls) : '');
        vatStatus.textContent = text;
      }
      function cleanVat(v) {
        return String(v || '').trim().replace(/^(NIP|VAT)\\s*:\\s*/i, '').replace(/[\\s.-]+/g, '').toUpperCase();
      }
      function readyVat(v) {
        return /^\\d{10}$/.test(v) || /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(v);
      }
      async function runLookup(force) {
        var c = cleanVat(vatIn.value);
        if (!c) return;
        if (!force && !readyVat(c)) return;
        var cc = (ccSel.value || 'PL').toUpperCase();
        var key = c + '|' + cc;
        if (!force && key === lastKey) return;
        lastKey = key;
        if (lookupBtn) lookupBtn.disabled = true;
        setVatStatus('loading', 'Sprawdzam dane firmy w routerze api.prototypowanie.pl...');
        try {
          var res = await fetch('/api.php?op=company/lookup&nip=' + encodeURIComponent(c) + '&country=' + encodeURIComponent(cc), { headers: { 'X-Pay-Channel': '1' } });
          var data = await res.json();
          if (!res.ok || !data || !data.ok) throw new Error((data && data.error) || ('Błąd HTTP ' + res.status));
          var comp = data.company || {};
          if (comp.country && ccSel.querySelector('option[value="' + comp.country + '"]')) ccSel.value = comp.country;
          if (comp.name) nameIn.value = comp.name;
          if (comp.address) addrIn.value = comp.address;
          var pref = (comp.country === 'PL' && comp.nip) ? comp.nip : (comp.vat_id || comp.nip || c);
          if (cleanVat(vatIn.value) === c) vatIn.value = pref;
          setVatStatus('ok', 'Pobrano: ' + (comp.name || pref) + (comp.source ? ' [' + comp.source + ']' : ''));
        } catch (e) {
          setVatStatus('err', e.message || 'Nie udało się pobrać danych firmy.');
        } finally {
          if (lookupBtn) lookupBtn.disabled = false;
        }
      }
      vatIn.addEventListener('input', function () {
        clearTimeout(vatTimer);
        var c = cleanVat(vatIn.value);
        if (readyVat(c)) vatTimer = setTimeout(function () { runLookup(false); }, 550);
      });
      vatIn.addEventListener('blur', function () {
        if (readyVat(cleanVat(vatIn.value))) runLookup(false);
      });
      vatIn.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); runLookup(true); }
      });
      if (lookupBtn) lookupBtn.addEventListener('click', function () { runLookup(true); });
      function renderOrders() {
        var box = document.getElementById('ordersBox');
        if (!ORDERS.length) { box.innerHTML = '<p class="sub">Brak zamówień w tym kanale.</p>'; return; }
        box.innerHTML = ORDERS.map(function (o) {
          return '<div style="padding:10px 0;border-bottom:1px dashed var(--border);">'
            + '<strong>' + o.plan_name + '</strong> &middot; ' + (o.gross_minor/100).toFixed(2) + ' ' + o.currency
            + ' &middot; <span class="mono">provider=' + o.selected_provider + ' (' + o.routing_source + ')</span></div>';
        }).join('');
      }
      renderOrders();
      document.getElementById('chForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var res = await fetch('/api.php?op=orders/create', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Pay-Channel': '1', 'X-CSRF': CSRF },
          body: JSON.stringify({
            plan_id: sel.value,
            buyer_country: ccSel.value,
            buyer_vat_id: vatIn.value,
            buyer_name: nameIn.value,
            buyer_address: addrIn.value
          })
        });
        var data = await res.json();
        document.getElementById('chOut').textContent = JSON.stringify(data, null, 2);
        if (data.ok && data.order) { ORDERS.unshift(data.order); renderOrders(); }
      });
    })();
  </script>
</body>
</html>
HTML;
    }
}
""",
    )

    # 6. Public entrypoints
    write_text(
        target_dir / "app/public/index.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')})
    ? dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')}
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';
require_once $libDir . '/ChannelStore.php';
require_once $libDir . '/ChannelRouterClient.php';
require_once $libDir . '/ChannelRenderer.php';

use Onitok\\Channel\\ChannelAuth;
use Onitok\\Channel\\ChannelRenderer;
use Onitok\\Channel\\ChannelRouterClient;
use Onitok\\Channel\\ChannelConfig;
use Onitok\\Channel\\ChannelStore;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$cfg = ChannelConfig::load();
$actor = ChannelAuth::actor($cfg);
if ($actor === null) {{
    http_response_code(401);
    echo ChannelRenderer::renderLoginGate($cfg);
    exit;
}}
$store = new ChannelStore((string)$cfg['db_path']);
$liveCatalog = ChannelRouterClient::fetchLivePlans($cfg);
echo ChannelRenderer::renderPortal($cfg, $actor, $liveCatalog['plans'], $store->listByCustomer((string)$actor['email']), ChannelAuth::csrfToken());
""",
    )

    write_text(
        target_dir / "app/public/auth-callback.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')})
    ? dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')}
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';

use Onitok\\Channel\\ChannelAuth;
use Onitok\\Channel\\ChannelConfig;

try {{
    $cfg = ChannelConfig::load();
    ChannelAuth::handleCallback($cfg, $_GET);
    header('Location: /', true, 302);
    exit;
}} catch (\\Throwable $e) {{
    http_response_code(403);
    echo 'Auth error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}}
""",
    )

    write_text(
        target_dir / "app/public/api.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')})
    ? dirname(__DIR__) . {php_str('/' + channel_id + '-app/lib')}
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';
require_once $libDir . '/ChannelRouterClient.php';
require_once $libDir . '/ChannelStore.php';

use Onitok\\Channel\\ChannelAuth;
use Onitok\\Channel\\ChannelConfig;
use Onitok\\Channel\\ChannelRouterClient;
use Onitok\\Channel\\ChannelStore;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}};

try {{
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = ChannelConfig::load();

    if ($op === 'healthz' && $method === 'GET') {{
        $sendJson(200, [
            'ok' => true,
            'service' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'auth_required' => true,
            'router_api_url' => $cfg['router_api_url'],
        ]);
    }}
    if ($op === 'catalog' && $method === 'GET') {{
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendJson(200, [
            'ok' => true,
            'channel_id' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'source' => $live['source'],
            'plans_sha256' => $live['plans_sha256'],
            'plans' => $live['plans'],
        ]);
    }}
    if ($op === 'auth/login' && $method === 'GET') {{
        ChannelAuth::beginLogin($cfg, (string)($_GET['plan'] ?? ''));
    }}
    if ($op === 'auth/callback' && $method === 'GET') {{
        ChannelAuth::handleCallback($cfg, $_GET);
        header('Location: /', true, 302);
        exit;
    }}
    if ($op === 'session' && $method === 'GET') {{
        $actor = ChannelAuth::actor($cfg);
        $sendJson(200, ['ok' => true, 'authenticated' => $actor !== null, 'email' => $actor['email'] ?? null, 'csrf' => ChannelAuth::csrfToken()]);
    }}
    if ($op === 'auth/logout' && $method === 'POST') {{
        ChannelAuth::requireCsrf();
        ChannelAuth::logout();
        $sendJson(200, ['ok' => true]);
    }}

    $actor = ChannelAuth::requireUser($cfg);

    if ($op === 'plans' && $method === 'GET') {{
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendJson(200, ['ok' => true, 'source' => $live['source'], 'plans' => $live['plans']]);
    }}
    if ($op === 'company/lookup') {{
        $body = [];
        if ($method === 'POST') {{
            $raw = (string)file_get_contents('php://input', false, null, 0, 8192);
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        }} elseif ($method !== 'GET') {{
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }}
        $nip = trim((string)($body['nip'] ?? $body['vat'] ?? $_GET['nip'] ?? $_GET['vat'] ?? ''));
        $cc = trim((string)($body['country'] ?? $_GET['country'] ?? 'PL'));
        $sendJson(200, ChannelRouterClient::lookupCompany($cfg, $nip, $cc));
    }}
    if ($op === 'route') {{
        $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, 16384) : '';
        $body = $method === 'POST' ? (json_decode($raw, true) ?: []) : $_GET;
        $route = ChannelRouterClient::localGeoFallback(
            (string)($body['country'] ?? 'PL'),
            (string)($body['mode'] ?? 'subscription'),
            (string)($body['currency'] ?? 'PLN'),
            (string)($body['vat_id'] ?? '')
        );
        $sendJson(200, ['ok' => true, 'route' => $route]);
    }}

    $store = new ChannelStore((string)$cfg['db_path']);

    if ($op === 'orders' && $method === 'GET') {{
        $sendJson(200, ['ok' => true, 'items' => $store->listByCustomer((string)$actor['email'])]);
    }}
    if ($op === 'orders/create' && $method === 'POST') {{
        ChannelAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
        $body = json_decode($raw, true);
        if (!is_array($body)) {{
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }}
        $planId = trim((string)($body['plan_id'] ?? ''));
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $selected = null;
        foreach ($live['plans'] as $p) {{
            if ($p['id'] === $planId) {{
                $selected = $p;
                break;
            }}
        }}
        if ($selected === null) {{
            $sendJson(422, ['ok' => false, 'error' => 'Nieznany plan.']);
        }}
        $extId = 'ch_' . bin2hex(random_bytes(10));
        $cc = strtoupper(trim((string)($body['buyer_country'] ?? 'PL'))) ?: 'PL';
        $vatId = trim((string)($body['buyer_vat_id'] ?? ''));
        $previewRoute = ChannelRouterClient::localGeoFallback($cc, (string)$selected['mode'], (string)$selected['currency'], $vatId);
        $net = (int)$selected['net_minor'];
        $vat = (int)round($net * (((int)$previewRoute['vat_bps']) / 10000));
        $routed = ChannelRouterClient::resolveAndCreateIntent($cfg, [
            'external_order_id' => $extId,
            'mode' => $selected['mode'],
            'billing_interval' => $selected['interval'],
            'plan_id' => $selected['id'],
            'plan_name' => $selected['name'],
            'currency' => $selected['currency'],
            'amount_minor' => $net,
            'vat_minor' => $vat,
            'gross_minor' => $net + $vat,
            'buyer_email' => $actor['email'],
            'buyer_country' => $cc,
            'buyer_vat_id' => $vatId,
            'buyer_name' => trim((string)($body['buyer_name'] ?? '')),
            'buyer_address' => trim((string)($body['buyer_address'] ?? '')),
            'return_url' => rtrim((string)$cfg['base_url'], '/') . '/?paid=1&order=' . rawurlencode($extId),
            'cancel_url' => rtrim((string)$cfg['base_url'], '/') . '/?cancelled=1&order=' . rawurlencode($extId),
        ]);
        $order = $store->createOrder($actor, $selected, $body + ['external_order_id' => $extId], $routed);
        $checkoutUrl = trim((string)($routed['intent']['checkout_url'] ?? $routed['checkout_url'] ?? ''));
        $sendJson(200, ['ok' => true, 'checkout_url' => ($checkoutUrl !== '' ? $checkoutUrl : null), 'order' => $order, 'routing' => $routed]);
    }}

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API kanału.']);
}} catch (\\Throwable $e) {{
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}}
""",
    )

    # 7. tests/test_channel.php
    router_repo = str(ROOT)
    write_text(
        target_dir / "tests/test_channel.php",
        f"""<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/ChannelConfig.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRouterClient.php';
require_once dirname(__DIR__) . '/app/lib/ChannelStore.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRenderer.php';

use Onitok\\Channel\\ChannelConfig;
use Onitok\\Channel\\ChannelRenderer;
use Onitok\\Channel\\ChannelRouterClient;
use Onitok\\Channel\\ChannelStore;

function assertCh(bool $cond, string $msg): void
{{
    if (!$cond) {{
        fwrite(STDERR, "FAIL: {{$msg}}\\n");
        exit(1);
    }}
}}

$routerRepo = {php_str(router_repo)};
$tmp = sys_get_temp_dir() . '/{repo}-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {{
    // 1. Auth gate renderer test (XSS + PersonAuth CTA)
    $cfg = ChannelConfig::load();
    $gateHtml = ChannelRenderer::renderLoginGate($cfg);
    assertCh(str_contains($gateHtml, '/api.php?op=auth/login'), 'login gate links to PersonAuth');
    $portalHtml = ChannelRenderer::renderPortal($cfg, ['email' => 'buyer@example.pl'], ChannelConfig::plans(), [], 'csrf');
    assertCh(str_contains($portalHtml, 'id="lookupVatBtn"') && str_contains($portalHtml, 'id="vatStatus"') && str_contains($portalHtml, 'id="nameIn"') && str_contains($portalHtml, 'id="addrIn"') && str_contains($portalHtml, 'IE — Irlandia'), 'portal UI includes VAT autocomplete and full EU countries');

    // 2. Geo fallback routing rules (PL / DE VAT-UE / US)
    $pl = ChannelRouterClient::localGeoFallback('PL', 'subscription', 'PLN', '5250001009');
    $de = ChannelRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
    $us = ChannelRouterClient::localGeoFallback('US', 'payment', 'USD', '');
    assertCh($pl['region'] === 'PL' && $pl['vat_bps'] === 2300 && $pl['provider_order'][0] === 'stripe', 'PL sub routes via stripe/P24 with 23%');
    assertCh($de['region'] === 'EU' && $de['vat_bps'] === 0, 'DE VAT-UE 0% Reverse Charge');
    assertCh($us['region'] === 'GLOBAL' && $us['vat_bps'] === 0, 'US export 0%');

    // 3. Spin up local api.prototypowanie.pl + this channel server and verify 401 gate + live routing
    $secret = 'ch_secret_' . bin2hex(random_bytes(6));
    $routerCfgFile = $tmp . '/router.config.php';
    $routerDbFile = $tmp . '/router.sqlite';
    $chCfgFile = $tmp . '/channel.config.php';
    $chDbFile = $tmp . '/channel.sqlite';
    $routerPort = 18981;
    $chPort = 18982;

    file_put_contents($routerCfgFile, "<?php\\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{{$routerPort}}",
        'db_path' => $routerDbFile,
        'routing_rules_file' => $routerRepo . '/config/routing.rules.json',
        'channels_registry_file' => $routerRepo . '/config/channels.registry.json',
        'company_db_path' => $tmp . '/router-company.sqlite',
        'channels' => [ChannelConfig::CHANNEL_ID => ['secret' => $secret, 'domain' => ChannelConfig::DOMAIN]],
        'providers' => ['bank_transfer' => ['enabled' => true], 'sandbox' => ['enabled' => true]],
    ], true) . ";\\n");

    file_put_contents($chCfgFile, "<?php\\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{{$chPort}}",
        'router_api_url' => "http://127.0.0.1:{{$routerPort}}",
        'channel_secret' => $secret,
        'db_path' => $chDbFile,
        'allow_loopback' => true,
    ], true) . ";\\n");

    $pidR = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_ROUTER_LIB_DIR=%s PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($routerRepo . '/app/lib'), escapeshellarg($routerCfgFile), escapeshellarg($routerDbFile), $routerPort, escapeshellarg($routerRepo . '/app/public')
    )));
    $pidC = (int)trim((string)shell_exec(sprintf(
        'PAY_CHANNEL_LIB_DIR=%s PAY_CHANNEL_CONFIG=%s PAY_CHANNEL_DB=%s PAY_CHANNEL_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg(dirname(__DIR__) . '/app/lib'), escapeshellarg($chCfgFile), escapeshellarg($chDbFile), $chPort, escapeshellarg(dirname(__DIR__) . '/app/public')
    )));

    try {{
        $ready = false;
        for ($i = 0; $i < 30; $i++) {{
            usleep(100000);
            $hr = @file_get_contents("http://127.0.0.1:{{$routerPort}}/api.php?op=healthz");
            $hc = @file_get_contents("http://127.0.0.1:{{$chPort}}/api.php?op=healthz");
            if (is_string($hr) && str_contains($hr, 'api-prototypowanie-pl') && is_string($hc) && str_contains($hc, ChannelConfig::CHANNEL_ID)) {{
                $ready = true;
                break;
            }}
        }}
        assertCh($ready, 'router and channel servers started');

        $ctx401 = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents("http://127.0.0.1:{{$chPort}}/", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET / returns 401');

        @file_get_contents("http://127.0.0.1:{{$chPort}}/api.php?op=plans", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=plans returns 401');

        @file_get_contents("http://127.0.0.1:{{$chPort}}/api.php?op=company/lookup&nip=5252344078", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=company/lookup returns 401');

        @file_get_contents("http://127.0.0.1:{{$chPort}}/api.php?op=auth/login", false, $ctx401);
        $loc = '';
        foreach ($http_response_header ?? [] as $hdr) {{
            if (stripos($hdr, 'Location:') === 0) {{
                $loc = trim(substr($hdr, 9));
            }}
        }}
        assertCh(str_contains($loc, 'https://personauth.com/oauth/authorize') && str_contains($loc, 'client_id=' . ChannelConfig::CHANNEL_ID), 'auth/login redirects to PersonAuth with channel client_id');

        putenv("PAY_CHANNEL_CONFIG={{$chCfgFile}}");
        putenv("PAY_CHANNEL_DB={{$chDbFile}}");
        $loadedCfg = ChannelConfig::load();
        $plans = ChannelConfig::plans();
        $routed = ChannelRouterClient::resolveAndCreateIntent($loadedCfg, [
            'external_order_id' => 'ch_test_001',
            'mode' => $plans[0]['mode'],
            'billing_interval' => $plans[0]['interval'],
            'plan_id' => $plans[0]['id'],
            'plan_name' => $plans[0]['name'],
            'currency' => $plans[0]['currency'],
            'amount_minor' => (int)$plans[0]['net_minor'],
            'vat_minor' => (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'gross_minor' => (int)$plans[0]['net_minor'] + (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'buyer_email' => 'customer@example.pl',
            'buyer_country' => 'PL',
        ]);
        assertCh($routed['routing_source'] === 'api.prototypowanie.pl' && !empty($routed['intent']['id']), 'channel routed intent to api.prototypowanie.pl');

        $badNipErr = 0;
        try {{
            ChannelRouterClient::lookupCompany($loadedCfg, '1234567890', 'PL');
        }} catch (\\RuntimeException $e) {{
            $badNipErr = $e->getCode();
        }}
        assertCh($badNipErr === 422, 'invalid NIP rejected with 422 from central router');
    }} finally {{
        if ($pidC > 0) shell_exec("kill {{$pidC}} 2>/dev/null || true");
        if ($pidR > 0) shell_exec("kill {{$pidR}} 2>/dev/null || true");
    }}

    echo "PASS {org}/{repo} auth-only gate, PersonAuth client, and api.prototypowanie.pl routing\\n";
}} finally {{
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}}
""",
    )

    # 8. deploy/publish-plesk.sh
    write_text(
        target_dir / "deploy/publish-plesk.sh",
        f"""#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${{PLESK_HOST:-{plesk_host}}}"
VHOST_ROOT="${{VHOST_ROOT:-/var/www/vhosts/{parent_domain}}}"
HTTPDOCS_DIR="{httpdocs_dir}"
APP_LIB_DIR="{app_lib_dir}"
PRIVATE_DIR="{private_dir}"
RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

ssh -o BatchMode=yes "${{PLESK_HOST}}" "mkdir -p ${{APP_LIB_DIR}} ${{HTTPDOCS_DIR}} ${{PRIVATE_DIR}} && chmod 700 ${{PRIVATE_DIR}}"
rsync "${{RSYNC_OPTS[@]}}" "${{ROOT_DIR}}/app/lib/" "${{PLESK_HOST}}:${{APP_LIB_DIR}}/"
rsync "${{RSYNC_OPTS[@]}}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${{ROOT_DIR}}/app/public/" "${{PLESK_HOST}}:${{HTTPDOCS_DIR}}/"

ssh -o BatchMode=yes "${{PLESK_HOST}}" bash -s -- "${{VHOST_ROOT}}" "${{APP_LIB_DIR}}" "${{HTTPDOCS_DIR}}" "${{PRIVATE_DIR}}" <<'EOF'
set -euo pipefail
VHOST_ROOT="$1"
APP_LIB_DIR="$2"
HTTPDOCS_DIR="$3"
PRIVATE_DIR="$4"
rm -f "${{HTTPDOCS_DIR}}/index.html"
OWNER_USER="$(stat -c '%U' "${{VHOST_ROOT}}/httpdocs" 2>/dev/null || stat -c '%U' "${{HTTPDOCS_DIR}}" 2>/dev/null || true)"
if [ -n "$OWNER_USER" ] && [ "$OWNER_USER" != "root" ]; then
  chown -R "${{OWNER_USER}}:psacln" "${{APP_LIB_DIR}}" "${{PRIVATE_DIR}}"
  chown -R "${{OWNER_USER}}:psacln" "${{HTTPDOCS_DIR}}"/*.php
fi
chmod 700 "${{PRIVATE_DIR}}"
[ -f "${{PRIVATE_DIR}}/channel.config.php" ] && chmod 600 "${{PRIVATE_DIR}}/channel.config.php"
[ -f "${{PRIVATE_DIR}}/channel.sqlite" ] && chmod 600 "${{PRIVATE_DIR}}/channel.sqlite"* || true
PHP_BIN=/opt/plesk/php/8.3/bin/php
for f in "${{APP_LIB_DIR}}"/*.php "${{HTTPDOCS_DIR}}"/*.php; do "$PHP_BIN" -l "$f"; done
EOF
RESOLVED_IP="$(dig +short @1.1.1.1 A "{domain}" | tail -n1 || true)"
CURL_RESOLVE=()
if [ -n "$RESOLVED_IP" ]; then
  CURL_RESOLVE=(--resolve "{domain}:443:$RESOLVED_IP")
fi
curl -4 "${{CURL_RESOLVE[@]}}" -fsS "https://{domain}/api.php?op=healthz" >/dev/null
UNAUTH_CODE="$(curl -4 "${{CURL_RESOLVE[@]}}" -s -o /dev/null -w '%{{http_code}}' "https://{domain}/")"
if [ "$UNAUTH_CODE" != "401" ]; then
  echo "Unexpected unauthenticated HTTP status for https://{domain}/: $UNAUTH_CODE (expected 401)" >&2
  exit 1
fi
echo "Synced and verified https://{domain}/ (auth gate HTTP $UNAUTH_CODE)."
""",
        executable=True,
    )

    # 9. SSOT, governance, Makefile, README, AGENTS, docs, errors
    write_text(
        target_dir / "README.md",
        f"""# {org}/{repo} (`https://{domain}/`)

Kanał płatności i subskrypcji dla **{brand}** ([{parent_domain}](https://{parent_domain})), dostępny wyłącznie dla zalogowanych użytkowników (**PersonAuth OIDC + PKCE**, `client_id: {client_id}`), przekierowujący rozliczenia przez centralny geo-router [`api.prototypowanie.pl`](https://github.com/prototypowanie/api-prototypowanie-pl).

## Testy i standardy

```bash
make validate   # walidacja ssot/project.ssot.json + składni PHP
make test       # test bramki 401, PersonAuth redirect, geo-routingu oraz przekierowania do api.prototypowanie.pl
make check      # make test + wellman check
```

## Dokumentacja

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
""",
    )
    write_text(
        target_dir / "AGENTS.md",
        f"""# AGENTS.md — {org}/{repo}

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Authentication via PersonAuth (`{client_id}`) is mandatory (`HTTP 401` when unauthenticated).
- Keep channel HMAC secrets strictly outside Git in `{private_dir}/channel.config.php`.
- Run `make test` and `wellman check` before claiming done.
""",
    )
    write_text(
        target_dir / "Makefile",
        """.PHONY: validate test publish check

validate:
\tPYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
\tfor f in app/lib/*.php app/public/*.php; do php -l "$$f"; done

test: validate
\tphp tests/test_channel.php

publish:
\tbash deploy/publish-plesk.sh

check: test
\twellman check
""",
    )
    write_text(
        target_dir / ".gitignore",
        "*.sqlite\n*.sqlite-wal\n*.sqlite-shm\nchannel.config.php\n.DS_Store\n",
    )
    write_text(
        target_dir / "docs/README.md",
        f"""# Dokumentacja `{org}/{repo}`

- [README](../README.md) — opis kanału płatności `{domain}` i integracji z `api.prototypowanie.pl`.
- [Katalog błędów](../errors/README.md) — błędy autoryzacji PersonAuth (`401`/`403`) i routera płatności.
- [SSOT projektu](../ssot/project.ssot.json) — manifest `wellmanifest.project-ssot/v1`.
""",
    )
    write_text(
        target_dir / "errors/README.md",
        f"""# Katalog błędów `{org}/{repo}`

| Kod HTTP | Znaczenie | Działanie |
| --- | --- | --- |
| `401` Auth | Niezalogowany dostęp do kanału `{domain}` | Zaloguj się przez `/api.php?op=auth/login` (PersonAuth) |
| `403` CSRF | Brak nagłówka `X-Pay-Channel: 1` lub niezgodny `X-CSRF` | Odśwież sesję kanału |
| `502` Router | Router `api.prototypowanie.pl` niedostępny lub brak sekretu HMAC | Kanał działa w lokalnym trybie fallback geo-routingu; sprawdź `channel_secret` |
""",
    )
    ssot_org = f"org-{org.lower()}" if org and org[0].isdigit() else org.lower()
    ssot = {
        "schema": "wellmanifest.project-ssot/v1",
        "id": f"{ssot_org}.{repo.lower()}",
        "name": f"{brand} Payment Channel ({domain})",
        "version": "0.1.0",
        "purpose": f"Authenticated-only payment and subscription channel for {parent_domain} routing intents to https://api.prototypowanie.pl.",
        "placement": {
            "home": "subactor",
            "shape": "runtime_service",
            "runtimeOwner": "subactor",
            "adopt": [
                "wellmanifest/project-ssot",
                "wellmanifest/saas-lifecycle",
                "wellmanifest/auth-lifecycle",
                "wellmanifest/new-project",
                "wellmanifest/docs",
                "wellmanifest/logs",
            ],
        },
        "owners": [{"kind": "repository", "id": f"github:{org}/{repo}"}],
        "policy": {
            "kind": "project_policy",
            "descriptionIsProjection": True,
            "readmeAuthority": "generated_from_document",
            "unknownPolicy": "reject",
            "effectModel": "propose-only",
            "analyzerTreatAsDebtUntilInterview": False,
            "adoptDoesNotImplyHome": True,
            "forbid": [
                "treat_readme_as_authority",
                "treat_analyzer_as_debt",
                "infer_home_from_adopt",
                "runtime_service_in_wellmanifest",
                "crawl_live_repository",
                "copy_adopted_standard",
            ],
            "actions": [
                {"do": "use_document_as_ssot"},
                {"do": "map_adopted_standard"},
                {"do": "record_evidence_digest"},
            ],
        },
        "adopted": [
            {"standard": "wellmanifest.project-ssot", "relation": "maps-to"},
            {"standard": "wellmanifest.saas-lifecycle", "relation": "maps-to"},
            {"standard": "wellmanifest.auth-lifecycle", "relation": "maps-to"},
            {"standard": "wellmanifest.new-project", "relation": "maps-to"},
            {"standard": "wellmanifest.docs", "relation": "maps-to"},
            {"standard": "wellmanifest.logs", "relation": "maps-to"},
        ],
        "evidence": [
            {"id": "governance", "kind": "governance-manifest", "path": ".governance/manifest.json", "precedence": 80, "role": "authority"},
            {"id": "channel-api", "kind": "other", "path": "app/public/api.php", "precedence": 20, "role": "evidence"},
        ],
        "relations": [],
        "packaging": {"kind": "other", "path": "app/public/index.php"},
        "questions": [],
        "conflicts": [],
    }
    write_text(target_dir / "ssot/project.ssot.json", json.dumps(ssot, ensure_ascii=False, indent=2) + "\n")

    # Copy LICENSE & .governance from router repo
    shutil.copy2(ROOT / "LICENSE", target_dir / "LICENSE")
    gov_dst = target_dir / ".governance"
    if gov_dst.exists():
        shutil.rmtree(gov_dst)
    shutil.copytree(ROOT / ".governance", gov_dst)
    docs_json = json.loads((gov_dst / "docs.json").read_text(encoding="utf-8"))
    docs_json["repository"] = f"{org}/{repo}"
    (gov_dst / "docs.json").write_text(json.dumps(docs_json, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--channel", help="Channel ID or 'all-scaffold'")
    parser.add_argument("--github-root", default="/home/tom/github")
    args = parser.parse_args()

    reg = json.loads(REGISTRY_PATH.read_text(encoding="utf-8"))
    router_url = reg["router_api_url"]
    issuer = reg["personauth_issuer"]
    for ch in reg["channels"]:
        if ch.get("managed") != "scaffold":
            continue
        if args.channel and args.channel not in ("all-scaffold", ch["channel_id"]):
            continue
        target = Path(args.github_root) / ch["org"] / ch["repo"]
        generate_channel(ch, target, router_url, issuer)
        print(f"GENERATED {ch['org']}/{ch['repo']} -> {target}")


if __name__ == "__main__":
    main()
