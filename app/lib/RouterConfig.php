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
            : (string)($loaded['offers_db_path'] ?? (dirname($dbPath) . '/offers-registry.sqlite'));

        $companyProviders = is_array($loaded['company_providers'] ?? null) ? $loaded['company_providers'] : [];
        $companyCache = is_array($loaded['company_cache'] ?? null) ? $loaded['company_cache'] : [];

        $providers = is_array($loaded['providers'] ?? null) ? $loaded['providers'] : [];
        $shipping = is_array($loaded['shipping_providers'] ?? null) ? $loaded['shipping_providers'] : [];
        $marketplaces = is_array($loaded['marketplaces'] ?? null) ? $loaded['marketplaces'] : [];
        $overrideEnv = getenv('PROTOTYPOWANIE_ROUTING_OVERRIDE_FILE');
        $overrideFile = (is_string($overrideEnv) && $overrideEnv !== '')
            ? $overrideEnv
            : (string)($loaded['routing_rules_override_file'] ?? (dirname($file) . '/routing.rules.override.json'));
        $adminLoaded = is_array($loaded['admin'] ?? null) ? $loaded['admin'] : [];

        return [
            'config_file' => $file,
            'base_url' => rtrim((string)($loaded['base_url'] ?? 'https://api.prototypowanie.pl'), '/'),
            'db_path' => $dbPath,
            'company_db_path' => $companyDbPath,
            'offers_db_path' => $offersDbPath,
            'routing_rules_file' => $rulesFile,
            'routing_rules_override_file' => $overrideFile,
            'channels_registry_file' => $registryFile,
            'allow_loopback_urls' => (bool)($loaded['allow_loopback_urls'] ?? (getenv('PROTOTYPOWANIE_PAY_ALLOW_LOOPBACK') === '1')),
            'admin' => [
                'base_url' => rtrim((string)($adminLoaded['base_url'] ?? 'https://admin.prototypowanie.pl'), '/'),
                'personauth_issuer' => 'https://personauth.com',
                'personauth_client_id' => (string)($adminLoaded['personauth_client_id'] ?? 'admin-prototypowanie-pl'),
                'personauth_redirect_uri' => (string)($adminLoaded['personauth_redirect_uri'] ?? 'https://admin.prototypowanie.pl/auth-callback.php'),
                'allowed_email' => 'info@prototypowanie.pl',
            ],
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
            'shipping_providers' => [
                'inpost' => array_merge(['enabled' => false, 'organization_id' => '', 'api_token' => '', 'default_service' => 'inpost_locker_standard', 'sandbox' => false], (array)($shipping['inpost'] ?? [])),
                'dpd' => array_merge(['enabled' => false, 'fid' => '', 'login' => '', 'password' => '', 'sandbox' => false], (array)($shipping['dpd'] ?? [])),
                'dhl' => array_merge(['enabled' => false, 'sap_id' => '', 'username' => '', 'password' => '', 'sandbox' => false], (array)($shipping['dhl'] ?? [])),
                'ups' => array_merge(['enabled' => false, 'account_number' => '', 'client_id' => '', 'client_secret' => '', 'sandbox' => false], (array)($shipping['ups'] ?? [])),
                'fedex' => array_merge(['enabled' => false, 'account_number' => '', 'client_id' => '', 'client_secret' => '', 'sandbox' => false], (array)($shipping['fedex'] ?? [])),
                'orlen_paczka' => array_merge(['enabled' => false, 'partner_id' => '', 'partner_key' => '', 'sandbox' => false], (array)($shipping['orlen_paczka'] ?? [])),
                'poczta_polska' => array_merge(['enabled' => false, 'username' => '', 'password' => '', 'card_number' => '', 'sandbox' => false], (array)($shipping['poczta_polska'] ?? [])),
            ],
            'marketplaces' => [
                'allegro' => array_merge(['enabled' => false, 'client_id' => '', 'client_secret' => '', 'refresh_token' => '', 'sandbox' => false], (array)($marketplaces['allegro'] ?? [])),
                'ebay' => array_merge(['enabled' => false, 'client_id' => '', 'client_secret' => '', 'refresh_token' => '', 'marketplace_id' => 'EBAY_PL', 'sandbox' => false], (array)($marketplaces['ebay'] ?? [])),
                'amazon' => array_merge(['enabled' => false, 'seller_id' => '', 'marketplace_id' => 'A1C3SOZRARQ6R3', 'lwa_client_id' => '', 'lwa_client_secret' => '', 'refresh_token' => '', 'region' => 'eu-west-1', 'sandbox' => false], (array)($marketplaces['amazon'] ?? [])),
                'empik' => array_merge(['enabled' => false, 'base_url' => 'https://marketplace.empik.com', 'shop_id' => '', 'api_key' => ''], (array)($marketplaces['empik'] ?? [])),
                'kaufland' => array_merge(['enabled' => false, 'storefront' => 'pl', 'client_key' => '', 'secret_key' => ''], (array)($marketplaces['kaufland'] ?? [])),
                'etsy' => array_merge(['enabled' => false, 'shop_id' => '', 'api_key' => '', 'shared_secret' => ''], (array)($marketplaces['etsy'] ?? [])),
                'woocommerce' => array_merge(['enabled' => false, 'store_url' => '', 'consumer_key' => '', 'consumer_secret' => ''], (array)($marketplaces['woocommerce'] ?? [])),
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

    public static function shippingProviderConfigured(string $id, array $cfg): bool
    {
        $s = $cfg['shipping_providers'] ?? [];
        return match ($id) {
            'inpost' => !empty($s['inpost']['organization_id']) && !empty($s['inpost']['api_token']),
            'dpd' => !empty($s['dpd']['fid']) && !empty($s['dpd']['login']) && !empty($s['dpd']['password']),
            'dhl' => !empty($s['dhl']['sap_id']) && !empty($s['dhl']['username']) && !empty($s['dhl']['password']),
            'ups' => !empty($s['ups']['account_number']) && !empty($s['ups']['client_id']) && !empty($s['ups']['client_secret']),
            'fedex' => !empty($s['fedex']['account_number']) && !empty($s['fedex']['client_id']) && !empty($s['fedex']['client_secret']),
            'orlen_paczka' => !empty($s['orlen_paczka']['partner_id']) && !empty($s['orlen_paczka']['partner_key']),
            'poczta_polska' => !empty($s['poczta_polska']['username']) && !empty($s['poczta_polska']['password']) && !empty($s['poczta_polska']['card_number']),
            default => false,
        };
    }

    public static function marketplaceConfigured(string $id, array $cfg): bool
    {
        $m = $cfg['marketplaces'] ?? [];
        return match ($id) {
            'allegro' => !empty($m['allegro']['client_id']) && !empty($m['allegro']['client_secret']),
            'ebay' => !empty($m['ebay']['client_id']) && !empty($m['ebay']['client_secret']),
            'amazon' => !empty($m['amazon']['seller_id']) && !empty($m['amazon']['lwa_client_id']) && !empty($m['amazon']['lwa_client_secret']) && !empty($m['amazon']['refresh_token']),
            'empik' => !empty($m['empik']['base_url']) && !empty($m['empik']['api_key']),
            'kaufland' => !empty($m['kaufland']['client_key']) && !empty($m['kaufland']['secret_key']),
            'etsy' => !empty($m['etsy']['shop_id']) && !empty($m['etsy']['api_key']),
            'woocommerce' => !empty($m['woocommerce']['store_url']) && !empty($m['woocommerce']['consumer_key']) && !empty($m['woocommerce']['consumer_secret']),
            default => false,
        };
    }
}
