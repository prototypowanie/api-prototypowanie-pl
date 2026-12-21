<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * PersonAuth OIDC + PKCE S256 admin gate strictly locked to info@prototypowanie.pl.
 */
final class AdminAuth
{
    public const ALLOWED_ADMIN_EMAIL = 'info@prototypowanie.pl';
    public const REQUIRED_ISSUER = 'https://personauth.com';

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('prototypowanie_admin_session');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['admin_csrf']) || !is_string($_SESSION['admin_csrf'])) {
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['admin_csrf'];
    }

    public static function isAllowedEmail(string $email): bool
    {
        return strtolower(trim($email)) === self::ALLOWED_ADMIN_EMAIL;
    }

    public static function actor(array $cfg): ?array
    {
        if (PHP_SAPI === 'cli-server' && !empty($cfg['allow_loopback_urls'])) {
            $testEmail = getenv('PROTOTYPOWANIE_ADMIN_TEST_EMAIL');
            if (is_string($testEmail) && trim($testEmail) !== '') {
                self::startSession();
                $norm = strtolower(trim($testEmail));
                return [
                    'sub' => 'pa_test_' . substr(hash('sha256', $norm), 0, 16),
                    'email' => $norm,
                    'iss' => self::REQUIRED_ISSUER,
                    'exp' => time() + 3600,
                ];
            }
        }
        self::startSession();
        $u = $_SESSION['admin_user'] ?? null;
        if (!is_array($u)
            || empty($u['sub'])
            || empty($u['email'])
            || ($u['iss'] ?? '') !== self::REQUIRED_ISSUER
            || ((int)($u['exp'] ?? 0)) < time()) {
            unset($_SESSION['admin_user']);
            return null;
        }
        return $u;
    }

    public static function requireAdmin(array $cfg): array
    {
        $actor = self::actor($cfg);
        if ($actor === null) {
            throw new RuntimeException('Panel administracyjny wymaga logowania przez PersonAuth (wyłącznie info@prototypowanie.pl).', 401);
        }
        if (!self::isAllowedEmail((string)$actor['email'])) {
            throw new RuntimeException('Brak uprawnień administratora. Dozwolone jest wyłącznie konto info@prototypowanie.pl z personauth.com.', 403);
        }
        return $actor;
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        if (($_SERVER['HTTP_X_ADMIN_PROTOTYPOWANIE'] ?? '') !== '1') {
            throw new RuntimeException('Brak wymaganego nagłówka X-Admin-Prototypowanie: 1.', 403);
        }
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['admin_csrf'] ?? '');
        if ($sent === '' || $expected === '' || !hash_equals($expected, $sent)) {
            throw new RuntimeException('Nieprawidłowy token CSRF panelu admina.', 403);
        }
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {
            throw new RuntimeException('Błąd konfiguracji lub brak rozszerzenia cURL dla PersonAuth.', 500);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować żądania PersonAuth.', 502);
        }
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($form !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        if (!is_string($body) || $status >= 400 || $status === 0) {
            throw new RuntimeException('Błąd komunikacji z PersonAuth (' . ($status ?: $err) . ').', 502);
        }
        if ($url === $issuer . '/oauth/revoke') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowa odpowiedź JSON z PersonAuth.', 502);
        }
        return $decoded;
    }

    public static function beginLogin(array $cfg): never
    {
        self::startSession();
        $adminCfg = (array)($cfg['admin'] ?? []);
        $issuer = self::REQUIRED_ISSUER;
        $clientId = (string)($adminCfg['personauth_client_id'] ?? 'admin-prototypowanie-pl');
        $redirectUri = (string)($adminCfg['personauth_redirect_uri'] ?? 'https://admin.prototypowanie.pl/auth-callback.php');
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $_SESSION['admin_oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'exp' => time() + 300,
        ];
        $authUrl = $issuer . '/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }

    public static function handleCallback(array $cfg, array $query): array
    {
        self::startSession();
        $adminCfg = (array)($cfg['admin'] ?? []);
        $issuer = self::REQUIRED_ISSUER;
        $clientId = (string)($adminCfg['personauth_client_id'] ?? 'admin-prototypowanie-pl');
        $redirectUri = (string)($adminCfg['personauth_redirect_uri'] ?? 'https://admin.prototypowanie.pl/auth-callback.php');

        $flow = $_SESSION['admin_oauth_flow'] ?? null;
        unset($_SESSION['admin_oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {
            throw new RuntimeException('Sesja logowania PersonAuth wygasła.', 403);
        }
        $state = (string)($query['state'] ?? '');
        if ($state === '' || !hash_equals((string)$flow['state'], $state)) {
            throw new RuntimeException('Nieprawidłowy parametr state.', 403);
        }
        if (!empty($query['error'])) {
            throw new RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $issuer);
        if ($code === '' || strlen($code) > 2048 || $iss !== $issuer) {
            throw new RuntimeException('Nieprawidłowy kod autoryzacji lub wystawca.', 403);
        }

        $tokenResp = self::fetchJson($issuer . '/oauth/token', $issuer, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Brak tokenu dostępu PersonAuth.', 502);
        }

        try {
            $info = self::fetchJson($issuer . '/oauth/userinfo', $issuer, null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $issuer
                || ($info['client_id'] ?? '') !== $clientId
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || empty($info['sub'])) {
                throw new RuntimeException('Wymagane zweryfikowane konto PersonAuth.', 403);
            }
            if (!self::isAllowedEmail($email)) {
                unset($_SESSION['admin_user']);
                throw new RuntimeException(
                    'Konto ' . $email . ' nie ma uprawnień administratora. Dozwolony jest wyłącznie email ' . self::ALLOWED_ADMIN_EMAIL . ' z personauth.com.',
                    403
                );
            }
            session_regenerate_id(true);
            $actor = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'iss' => $issuer,
                'exp' => time() + 3600,
            ];
            $_SESSION['admin_user'] = $actor;
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
            return $actor;
        } finally {
            try {
                self::fetchJson($issuer . '/oauth/revoke', $issuer, ['client_id' => $clientId, 'token' => $accessToken]);
            } catch (\Throwable) {
            }
        }
    }

    public static function logout(): void
    {
        self::startSession();
        unset($_SESSION['admin_user'], $_SESSION['admin_oauth_flow']);
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
    }
}
