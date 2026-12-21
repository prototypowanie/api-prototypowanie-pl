<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * PersonAuth OIDC + PKCE S256 authentication gate for admin.prototypowanie.pl.
 */
final class AdminAuth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('proto_admin_sid');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
        return $_SESSION['csrf'];
    }

    public static function requireCsrf(): void
    {
        $expected = self::csrfToken();
        $provided = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        if ($provided === '' || !hash_equals($expected, $provided)) {
            throw new RuntimeException('Nieprawidłowy token CSRF.', 403);
        }
    }

    public static function actor(array $cfg): ?array
    {
        $testEmail = getenv('PROTOTYPOWANIE_ADMIN_TEST_ACTOR_EMAIL');
        if (!empty($cfg['allow_loopback_urls']) && is_string($testEmail) && $testEmail !== '') {
            $email = strtolower(trim($testEmail));
            if (self::isAllowedEmail($email, $cfg)) {
                return ['sub' => 'test-admin', 'email' => $email];
            }
            return null;
        }
        self::startSession();
        $user = $_SESSION['admin_actor'] ?? null;
        if (!is_array($user) || empty($user['email'])) {
            return null;
        }
        $email = strtolower((string)$user['email']);
        if (!self::isAllowedEmail($email, $cfg)) {
            return null;
        }
        return ['sub' => (string)($user['sub'] ?? $email), 'email' => $email];
    }

    public static function requireAdmin(array $cfg): array
    {
        $actor = self::actor($cfg);
        if ($actor === null) {
            throw new RuntimeException('Wymagane logowanie administratora (PersonAuth).', 401);
        }
        return $actor;
    }

    public static function isAllowedEmail(string $email, array $cfg): bool
    {
        $allowed = (array)($cfg['admin_allowed_emails'] ?? []);
        return in_array(strtolower(trim($email)), $allowed, true);
    }

    public static function beginLogin(array $cfg): never
    {
        self::startSession();
        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $_SESSION['oauth_state'] = $state;
        $_SESSION['pkce_verifier'] = $verifier;

        $issuer = rtrim((string)$cfg['personauth_issuer'], '/');
        $params = http_build_query([
            'response_type' => 'code',
            'client_id' => (string)$cfg['admin_personauth_client_id'],
            'redirect_uri' => (string)$cfg['admin_personauth_redirect_uri'],
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
        header('Location: ' . $issuer . '/oauth/authorize?' . $params, true, 302);
        exit;
    }

    public static function handleCallback(array $cfg, array $query): void
    {
        self::startSession();
        $code = trim((string)($query['code'] ?? ''));
        $state = trim((string)($query['state'] ?? ''));
        $expectedState = (string)($_SESSION['oauth_state'] ?? '');
        $verifier = (string)($_SESSION['pkce_verifier'] ?? '');
        unset($_SESSION['oauth_state'], $_SESSION['pkce_verifier']);

        if ($code === '' || $state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
            throw new RuntimeException('Nieprawidłowy stan OAuth (state mismatch).', 400);
        }
        $issuer = rtrim((string)$cfg['personauth_issuer'], '/');
        $tokenResp = self::httpPostForm($issuer . '/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => (string)$cfg['admin_personauth_client_id'],
            'redirect_uri' => (string)$cfg['admin_personauth_redirect_uri'],
            'code_verifier' => $verifier,
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('PersonAuth nie zwrócił access_token.', 401);
        }
        $userinfo = self::httpGetBearer($issuer . '/oauth/userinfo', $accessToken);
        $email = strtolower(trim((string)($userinfo['email'] ?? '')));
        if ($email === '' || !self::isAllowedEmail($email, $cfg)) {
            throw new RuntimeException('Brak uprawnień administratora dla konta: ' . ($email ?: 'unknown'), 403);
        }
        session_regenerate_id(true);
        $_SESSION['admin_actor'] = [
            'sub' => (string)($userinfo['sub'] ?? $email),
            'email' => $email,
        ];
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    private static function httpPostForm(string $url, array $fields): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Brak obsługi cURL.', 500);
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($dec) ? $dec : [];
    }

    private static function httpGetBearer(string $url, string $token): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Brak obsługi cURL.', 500);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($dec) ? $dec : [];
    }
}
