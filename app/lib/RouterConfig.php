<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

/**
 * Runtime configuration loader for the central Payment API & Geo-Router (api.prototypowanie.pl).
 */
final class RouterConfig
{
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/prototypowanie.pl/api-prototypowanie-private/api.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/prototypowanie.pl/api-prototypowanie-private/router.sqlite';
    public const DEFAULT_COMPANY_DB_FILE = '/var/www/vhosts/prototypowanie.pl/api-prototypowanie-private/company-cache.sqlite';
    public const DEFAULT_OFFERS_DB_FILE = '/var/www/vhosts/prototypowanie.pl/api-prototypowanie-private/offers.sqlite';

    public static function load(): array
    {
        $envCfg = getenv('PROTOTYPOWANIE_PAY_API_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $envDb = getenv('PROTOTYPOWANIE_PAY_API_DB');
        $dbPath = (is_string($envDb) && $envDb !== '')
            ? $envDb
            : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);

        $rootDir = dirname(__DIR__, 2);
        $rulesFile = (string)($loaded['routing_rules_file'] ?? ($rootDir . '/config/routing.rules.json'));
        if (!is_file($rulesFile) && is_file(dirname(__DIR__) . '/config/routing.rules.json')) {
            $rulesFile = dirname(__DIR__) . '/config/routing.rules.json';
        }
        $registryFile = (string)($loaded['channels_registry_file'] ?? ($rootDir . '/config/channels.registry.json'));
        if (!is_file($registryFile) && is_file(dirname(__DIR__) . '/config/channels.registry.json')) {
            $registryFile = dirname(__DIR__) . '/config/channels.registry.json';
        }

        $envCompanyDb = getenv('PROTOTYPOWANIE_COMPANY_CACHE_DB');
        $companyDbPath = (is_string($envCompanyDb) && $envCompanyDb !== '')
            ? $envCompanyDb
            : (string)($loaded['company_db_path'] ?? (dirname($dbPath) . '/company-cache.sqlite'));

        $envOffersDb = getenv('PROTOTYPOWANIE_OFFERS_DB');
        $offersDbPath = (is_string($envOffersDb) && $envOffersDb !== '')
            ? $envOffersDb
            : (string)($loaded['offers_db_path'] ?? (dirname($dbPath) . '/offers.sqlite'));

        $adminAllowed = $loaded['admin_allowed_emails'] ?? ['info@prototypowanie.pl', 'tom@sapletta.com'];
        if (!is_array($adminAllowed)) {
            $adminAllowed = ['info@prototypowanie.pl', 'tom@sapletta.com'];
        }

        $companyProviders = is_array($loaded['company_providers'] ?? null) ? $loaded['company_providers'] : [];
        $companyCache = is_array($loaded['company_cache'] ?? null) ? $loaded['company_cache'] : [];

        $providers = is_array($loaded['providers'] ?? null) ? $loaded['providers'] : [];
        return [
            'base_url' => rtrim((string)($loaded['base_url'] ?? 'https://api.prototypowanie.pl'), '/'),
            'admin_base_url' => rtrim((string)($loaded['admin_base_url'] ?? 'https://admin.prototypowanie.pl'), '/'),
            'admin_token' => (string)($loaded['admin_token'] ?? (string)(getenv('PROTOTYPOWANIE_ADMIN_TOKEN') ?: '')),
            'admin_allowed_emails' => array_values(array_map('strtolower', array_map('strval', $adminAllowed))),
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? 'https://personauth.com'), '/'),
            'admin_personauth_client_id' => (string)($loaded['admin_personauth_client_id'] ?? 'admin-prototypowanie-pl'),
            'admin_personauth_redirect_uri' => (string)($loaded['admin_personauth_redirect_uri'] ?? (rtrim((string)($loaded['admin_base_url'] ?? 'https://admin.prototypowanie.pl'), '/') . '/auth-callback.php')),
            'db_path' => $dbPath,
            'company_db_path' => $companyDbPath,
            'offers_db_path' => $offersDbPath,
            'routing_rules_file' => $rulesFile,
            'channels_registry_file' => $registryFile,
            'allow_loopback_urls' => (bool)($loaded['allow_loopback_urls'] ?? (getenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK') === '1')),
            'channels' => is_array($loaded['channels'] ?? null) ? $loaded['channels'] : [],
            'company_providers' => [
                'mf_wykaz' => array_merge(['enabled' => true, 'daily_limit' => 90, 'base_url' => 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/'], (array)($companyProviders['mf_wykaz'] ?? [])),
                'gus_bir1' => array_merge(['enabled' => false, 'api_key' => '', 'sandbox' => false, 'endpoint' => 'https://wyszukiwarkaregon.stat.gov.pl/wsBIR/UslugaBIRzewnPubl.svc'], (array)($companyProviders['gus_bir1'] ?? [])),
                'ceidg_v3' => array_merge(['enabled' => false, 'token' => '', 'base_url' => 'https://dane.biznes.gov.pl/api/ceidg/v3/firmy'], (array)($companyProviders['ceidg_v3'] ?? [])),
                'eu_vies' => array_merge(['enabled' => true, 'base_url' => 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/'], (array)($companyProviders['eu_vies'] ?? [])),
                'krs_api' => array_merge(['enabled' => true, 'base_url' => 'https://api-krs.ms.gov.pl/api/krs/OdpisAktualny/'], (array)($companyProviders['krs_api'] ?? [])),
            ],
            'company_cache' => array_merge([
                'fresh_ttl_sec' => 86400,
                'stale_ttl_sec' => 2592000,
                'negative_ttl_sec' => 1800,
                'circuit_fail_threshold' => 3,
                'circuit_cooldown_sec' => 300,
            ], $companyCache),
            'providers' => [
                'przelewy24' => array_merge(['merchant_id' => '', 'pos_id' => '', 'crc' => '', 'api_key' => '', 'sandbox' => false], (array)($providers['przelewy24'] ?? [])),
                'tpay' => array_merge(['client_id' => '', 'client_secret' => '', 'security_code' => '', 'sandbox' => false], (array)($providers['tpay'] ?? [])),
                'payu' => array_merge(['pos_id' => '', 'second_key' => '', 'client_id' => '', 'client_secret' => '', 'sandbox' => false], (array)($providers['payu'] ?? [])),
                'stripe' => array_merge(['secret_key' => '', 'publishable_key' => '', 'webhook_secret' => ''], (array)($providers['stripe'] ?? [])),
                'paypal' => array_merge(['client_id' => '', 'client_secret' => '', 'sandbox' => false], (array)($providers['paypal'] ?? [])),
                'bank_transfer' => array_merge(['enabled' => true, 'recipient' => 'Softreck / Prototypowanie', 'bank_name' => '', 'iban' => ''], (array)($providers['bank_transfer'] ?? [])),
                'sandbox' => array_merge(['enabled' => true], (array)($providers['sandbox'] ?? [])),
            ],
        ];
    }

    public static function registry(array $cfg): array
    {
        $file = (string)($cfg['channels_registry_file'] ?? '');
        if ($file !== '' && is_file($file)) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data['channels'] ?? null)) {
                return $data['channels'];
            }
        }
        return [];
    }

    public static function providerConfigured(string $id, array $cfg): bool
    {
        $p = $cfg['providers'] ?? [];
        return match ($id) {
            'przelewy24' => !empty($p['przelewy24']['merchant_id']) && !empty($p['przelewy24']['pos_id']) && !empty($p['przelewy24']['crc']) && !empty($p['przelewy24']['api_key']),
            'tpay' => !empty($p['tpay']['client_id']) && !empty($p['tpay']['client_secret']),
            'payu' => !empty($p['payu']['pos_id']) && !empty($p['payu']['second_key']) && !empty($p['payu']['client_id']) && !empty($p['payu']['client_secret']),
            'stripe' => !empty($p['stripe']['secret_key']) && !empty($p['stripe']['webhook_secret']),
            'paypal' => !empty($p['paypal']['client_id']) && !empty($p['paypal']['client_secret']),
            'bank_transfer' => !empty($p['bank_transfer']['enabled']),
            'sandbox' => !empty($p['sandbox']['enabled']),
            default => false,
        };
    }
}
