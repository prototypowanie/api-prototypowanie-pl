<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * Masked secret & atomic runtime configuration manager for admin.prototypowanie.pl.
 */
final class AdminConfigStore
{
    public const ALLOWED_PROVIDERS = ['przelewy24', 'tpay', 'payu', 'stripe', 'paypal', 'bank_transfer', 'sandbox'];
    public const ALLOWED_SHIPPING_PROVIDERS = ['inpost', 'dpd', 'dhl', 'ups', 'fedex', 'orlen_paczka', 'poczta_polska'];
    public const ALLOWED_MARKETPLACES = ['allegro', 'ebay', 'amazon', 'empik', 'kaufland', 'etsy', 'woocommerce'];
    public const ALLOWED_CURRENCIES = ['PLN', 'EUR', 'USD'];

    private const PROVIDER_SCHEMA = [
        'stripe' => [
            'label' => 'Stripe (karty, subskrypcje, Apple/Google Pay)',
            'secrets' => ['secret_key', 'webhook_secret'],
            'fields' => ['publishable_key'],
            'booleans' => [],
        ],
        'przelewy24' => [
            'label' => 'Przelewy24 (BLIK, szybkie przelewy PL)',
            'secrets' => ['crc', 'api_key'],
            'fields' => ['merchant_id', 'pos_id'],
            'booleans' => ['sandbox'],
        ],
        'tpay' => [
            'label' => 'Tpay (BLIK, przelewy PL)',
            'secrets' => ['client_secret', 'security_code'],
            'fields' => ['client_id'],
            'booleans' => ['sandbox'],
        ],
        'payu' => [
            'label' => 'PayU (BLIK, karty, przelewy PL)',
            'secrets' => ['second_key', 'client_secret'],
            'fields' => ['pos_id', 'client_id'],
            'booleans' => ['sandbox'],
        ],
        'paypal' => [
            'label' => 'PayPal (EU / Global)',
            'secrets' => ['client_secret'],
            'fields' => ['client_id'],
            'booleans' => ['sandbox'],
        ],
        'bank_transfer' => [
            'label' => 'Przelew tradycyjny / Proforma (IBAN)',
            'secrets' => [],
            'fields' => ['recipient', 'bank_name', 'iban'],
            'booleans' => ['enabled'],
        ],
        'sandbox' => [
            'label' => 'Tryb testowy Sandbox (natychmiastowe potwierdzenie na checkout.php)',
            'secrets' => [],
            'fields' => [],
            'booleans' => ['enabled'],
        ],
    ];

    private const COMPANY_SCHEMA = [
        'mf_wykaz' => ['label' => 'MF Biała Lista VAT', 'secrets' => [], 'fields' => ['daily_limit'], 'booleans' => ['enabled']],
        'gus_bir1' => ['label' => 'GUS REGON BIR1', 'secrets' => ['api_key'], 'fields' => [], 'booleans' => ['enabled', 'sandbox']],
        'ceidg_v3' => ['label' => 'CEIDG v3 (JDG)', 'secrets' => ['token'], 'fields' => [], 'booleans' => ['enabled']],
        'eu_vies' => ['label' => 'UE VIES REST', 'secrets' => [], 'fields' => [], 'booleans' => ['enabled']],
        'krs_api' => ['label' => 'KRS Odpis Aktualny', 'secrets' => [], 'fields' => [], 'booleans' => ['enabled']],
    ];

    private const SHIPPING_SCHEMA = [
        'inpost' => ['label' => 'InPost ShipX (Paczkomaty + Kurier)', 'secrets' => ['api_token'], 'fields' => ['organization_id', 'default_service'], 'booleans' => ['enabled', 'sandbox']],
        'dpd' => ['label' => 'DPD Polska WebServices', 'secrets' => ['password'], 'fields' => ['fid', 'login'], 'booleans' => ['enabled', 'sandbox']],
        'dhl' => ['label' => 'DHL Parcel PL', 'secrets' => ['password'], 'fields' => ['sap_id', 'username'], 'booleans' => ['enabled', 'sandbox']],
        'ups' => ['label' => 'UPS Developer API', 'secrets' => ['client_secret'], 'fields' => ['account_number', 'client_id'], 'booleans' => ['enabled', 'sandbox']],
        'fedex' => ['label' => 'FedEx Ship API', 'secrets' => ['client_secret'], 'fields' => ['account_number', 'client_id'], 'booleans' => ['enabled', 'sandbox']],
        'orlen_paczka' => ['label' => 'ORLEN Paczka', 'secrets' => ['partner_key'], 'fields' => ['partner_id'], 'booleans' => ['enabled', 'sandbox']],
        'poczta_polska' => ['label' => 'Poczta Polska Elektroniczny Nadawca', 'secrets' => ['password'], 'fields' => ['username', 'card_number'], 'booleans' => ['enabled', 'sandbox']],
    ];

    private const MARKETPLACE_SCHEMA = [
        'allegro' => ['label' => 'Allegro REST API', 'secrets' => ['client_secret', 'refresh_token'], 'fields' => ['client_id'], 'booleans' => ['enabled', 'sandbox']],
        'ebay' => ['label' => 'eBay Fulfillment / OAuth2', 'secrets' => ['client_secret', 'refresh_token'], 'fields' => ['client_id', 'marketplace_id'], 'booleans' => ['enabled', 'sandbox']],
        'amazon' => ['label' => 'Amazon SP-API (LWA)', 'secrets' => ['lwa_client_secret', 'refresh_token'], 'fields' => ['seller_id', 'marketplace_id', 'lwa_client_id', 'region'], 'booleans' => ['enabled', 'sandbox']],
        'empik' => ['label' => 'Empik Place (Mirakl API)', 'secrets' => ['api_key'], 'fields' => ['base_url', 'shop_id'], 'booleans' => ['enabled']],
        'kaufland' => ['label' => 'Kaufland Global Marketplace', 'secrets' => ['secret_key'], 'fields' => ['storefront', 'client_key'], 'booleans' => ['enabled']],
        'etsy' => ['label' => 'Etsy Open API v3', 'secrets' => ['api_key', 'shared_secret'], 'fields' => ['shop_id'], 'booleans' => ['enabled']],
        'woocommerce' => ['label' => 'WooCommerce REST v3', 'secrets' => ['consumer_key', 'consumer_secret'], 'fields' => ['store_url'], 'booleans' => ['enabled']],
    ];

    public static function maskSecret(string $val): array
    {
        $trimmed = trim($val);
        $len = strlen($trimmed);
        if ($len === 0) {
            return ['configured' => false, 'masked' => ''];
        }
        $masked = $len >= 8 ? ('••••' . substr($trimmed, -4)) : '••••';
        return ['configured' => true, 'masked' => $masked];
    }

    private static function buildMaskedSection(array $schema, array $sectionCfg, ?callable $configuredFn = null): array
    {
        $out = [];
        foreach ($schema as $id => $meta) {
            $cur = (array)($sectionCfg[$id] ?? []);
            $secrets = [];
            foreach ($meta['secrets'] as $sf) {
                $secrets[$sf] = self::maskSecret((string)($cur[$sf] ?? ''));
            }
            $fields = [];
            foreach ($meta['fields'] as $ff) {
                $fields[$ff] = (string)($cur[$ff] ?? '');
            }
            $booleans = [];
            foreach ($meta['booleans'] as $bf) {
                $booleans[$bf] = !empty($cur[$bf]);
            }
            $row = [
                'id' => $id,
                'label' => $meta['label'],
                'secrets' => $secrets,
                'fields' => $fields,
                'booleans' => $booleans,
            ];
            if ($configuredFn !== null) {
                $row['configured'] = (bool)$configuredFn($id);
            }
            $out[$id] = $row;
        }
        return $out;
    }

    public static function publicState(
        array $cfg,
        RouterStore $store,
        ?LogisticsStore $logistics = null,
        ?OfferRegistryStore $offers = null
    ): array {
        $logStore = $logistics ?? new LogisticsStore((string)$cfg['db_path']);
        $offersStore = $offers ?? new OfferRegistryStore((string)$cfg['offers_db_path'], RouterConfig::registry($cfg));
        $providersOut = self::buildMaskedSection(
            self::PROVIDER_SCHEMA,
            (array)($cfg['providers'] ?? []),
            static fn(string $id): bool => RouterConfig::providerConfigured($id, $cfg)
        );
        $companyOut = self::buildMaskedSection(
            self::COMPANY_SCHEMA,
            (array)($cfg['company_providers'] ?? [])
        );
        $shippingOut = self::buildMaskedSection(
            self::SHIPPING_SCHEMA,
            (array)($cfg['shipping_providers'] ?? []),
            static fn(string $id): bool => RouterConfig::shippingProviderConfigured($id, $cfg)
        );
        $marketplacesOut = self::buildMaskedSection(
            self::MARKETPLACE_SCHEMA,
            (array)($cfg['marketplaces'] ?? []),
            static fn(string $id): bool => RouterConfig::marketplaceConfigured($id, $cfg)
        );

        $rules = GeoRouter::loadRules($cfg);
        $overrideFile = (string)($cfg['routing_rules_override_file'] ?? '');
        $previews = [];
        foreach (['PL', 'DE', 'US'] as $cc) {
            foreach (['payment', 'subscription'] as $mode) {
                $previews[$cc][$mode] = GeoRouter::resolve($cc, $mode, '', ($cc === 'DE' ? 'DE123456789' : ''), $cfg);
            }
        }

        $channels = [];
        foreach (RouterConfig::registry($cfg) as $ch) {
            $channels[] = [
                'channel_id' => (string)($ch['channel_id'] ?? ''),
                'domain' => (string)($ch['domain'] ?? ''),
                'modes' => (array)($ch['modes'] ?? []),
                'currency' => (string)($ch['currency'] ?? 'PLN'),
            ];
        }

        return [
            'admin_email' => AdminAuth::ALLOWED_ADMIN_EMAIL,
            'config_file_writable' => self::isConfigWritable((string)($cfg['config_file'] ?? '')),
            'providers' => $providersOut,
            'company_providers' => $companyOut,
            'shipping_providers' => $shippingOut,
            'marketplaces' => $marketplacesOut,
            'routing' => [
                'override_active' => $overrideFile !== '' && is_file($overrideFile),
                'rules' => $rules,
                'previews' => $previews,
            ],
            'channels' => $channels,
            'intents' => $store->listRecentIntents(50),
            'shipments' => $logStore->listShipments(50),
            'marketplace_orders' => $logStore->listMarketplaceOrders(50),
            'offers_channels' => $offersStore->listChannels(null, true),
            'offers_audit' => $offersStore->auditLog(30),
        ];
    }

    private static function isConfigWritable(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        if (is_file($path)) {
            return is_writable($path);
        }
        return is_dir(dirname($path)) && is_writable(dirname($path));
    }

    public static function saveProviders(array $cfg, array $providersInput, array $companyInput = []): array
    {
        $file = (string)($cfg['config_file'] ?? '');
        if ($file === '') {
            throw new RuntimeException('Brak ścieżki pliku konfiguracyjnego api.config.php.', 500);
        }
        $rawCfg = is_file($file) ? (require $file) : [];
        if (!is_array($rawCfg)) {
            throw new RuntimeException('Uszkodzony plik api.config.php.', 500);
        }

        $existingProviders = is_array($rawCfg['providers'] ?? null) ? $rawCfg['providers'] : [];
        foreach (self::PROVIDER_SCHEMA as $id => $meta) {
            if (!isset($providersInput[$id]) || !is_array($providersInput[$id])) {
                continue;
            }
            $in = $providersInput[$id];
            $cur = is_array($existingProviders[$id] ?? null) ? $existingProviders[$id] : [];
            $next = $cur;
            foreach ($meta['fields'] as $ff) {
                if (array_key_exists($ff, $in)) {
                    $next[$ff] = trim((string)$in[$ff]);
                }
            }
            foreach ($meta['booleans'] as $bf) {
                if (array_key_exists($bf, $in)) {
                    $next[$bf] = (bool)$in[$bf];
                }
            }
            foreach ($meta['secrets'] as $sf) {
                if (!empty($in['clear_' . $sf])) {
                    $next[$sf] = '';
                } elseif (array_key_exists($sf, $in)) {
                    $val = trim((string)$in[$sf]);
                    if ($val !== '') {
                        $next[$sf] = $val;
                    }
                }
            }
            $existingProviders[$id] = $next;
        }
        $rawCfg['providers'] = $existingProviders;

        $existingCompany = is_array($rawCfg['company_providers'] ?? null) ? $rawCfg['company_providers'] : [];
        foreach (self::COMPANY_SCHEMA as $id => $meta) {
            if (!isset($companyInput[$id]) || !is_array($companyInput[$id])) {
                continue;
            }
            $in = $companyInput[$id];
            $cur = is_array($existingCompany[$id] ?? null) ? $existingCompany[$id] : [];
            $next = $cur;
            foreach ($meta['fields'] as $ff) {
                if (array_key_exists($ff, $in)) {
                    if ($ff === 'daily_limit') {
                        $next[$ff] = max(1, min(10000, (int)$in[$ff]));
                    } else {
                        $next[$ff] = trim((string)$in[$ff]);
                    }
                }
            }
            foreach ($meta['booleans'] as $bf) {
                if (array_key_exists($bf, $in)) {
                    $next[$bf] = (bool)$in[$bf];
                }
            }
            foreach ($meta['secrets'] as $sf) {
                if (!empty($in['clear_' . $sf])) {
                    $next[$sf] = '';
                } elseif (array_key_exists($sf, $in)) {
                    $val = trim((string)$in[$sf]);
                    if ($val !== '') {
                        $next[$sf] = $val;
                    }
                }
            }
            $existingCompany[$id] = $next;
        }
        if ($companyInput !== [] || isset($rawCfg['company_providers'])) {
            $rawCfg['company_providers'] = $existingCompany;
        }

        $rendered = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($rawCfg, true) . ";\n";
        self::atomicWriteWithBackup($file, $rendered);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        return RouterConfig::load();
    }

    public static function saveShippingProviders(array $cfg, array $shippingInput): array
    {
        return self::saveConfigSection($cfg, 'shipping_providers', self::SHIPPING_SCHEMA, $shippingInput);
    }

    public static function saveMarketplaces(array $cfg, array $marketplacesInput): array
    {
        return self::saveConfigSection($cfg, 'marketplaces', self::MARKETPLACE_SCHEMA, $marketplacesInput);
    }

    private static function saveConfigSection(array $cfg, string $sectionKey, array $schema, array $input): array
    {
        $file = (string)($cfg['config_file'] ?? '');
        if ($file === '') {
            throw new RuntimeException('Brak ścieżki pliku konfiguracyjnego api.config.php.', 500);
        }
        $rawCfg = is_file($file) ? (require $file) : [];
        if (!is_array($rawCfg)) {
            throw new RuntimeException('Uszkodzony plik api.config.php.', 500);
        }
        $existing = is_array($rawCfg[$sectionKey] ?? null) ? $rawCfg[$sectionKey] : [];
        foreach ($schema as $id => $meta) {
            if (!isset($input[$id]) || !is_array($input[$id])) {
                continue;
            }
            $in = $input[$id];
            $cur = is_array($existing[$id] ?? null) ? $existing[$id] : [];
            $next = $cur;
            foreach ($meta['fields'] as $ff) {
                if (array_key_exists($ff, $in)) {
                    $val = trim((string)$in[$ff]);
                    if (in_array($ff, ['base_url', 'store_url'], true) && $val !== '') {
                        $parts = parse_url($val);
                        $sch = strtolower((string)($parts['scheme'] ?? ''));
                        $host = strtolower((string)($parts['host'] ?? ''));
                        $loopOk = !empty($cfg['allow_loopback_urls']) && $sch === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true);
                        if ($sch !== 'https' && !$loopOk) {
                            throw new RuntimeException("Pole {$id}.{$ff} wymaga poprawnego adresu https://.", 422);
                        }
                    }
                    $next[$ff] = $val;
                }
            }
            foreach ($meta['booleans'] as $bf) {
                if (array_key_exists($bf, $in)) {
                    $next[$bf] = (bool)$in[$bf];
                }
            }
            foreach ($meta['secrets'] as $sf) {
                if (!empty($in['clear_' . $sf])) {
                    $next[$sf] = '';
                } elseif (array_key_exists($sf, $in)) {
                    $val = trim((string)$in[$sf]);
                    if ($val !== '') {
                        $next[$sf] = $val;
                    }
                }
            }
            $existing[$id] = $next;
        }
        $rawCfg[$sectionKey] = $existing;
        $rendered = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($rawCfg, true) . ";\n";
        self::atomicWriteWithBackup($file, $rendered);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        return RouterConfig::load();
    }

    public static function saveRoutingRules(array $cfg, array $regionsInput): array
    {
        $overrideFile = (string)($cfg['routing_rules_override_file'] ?? '');
        if ($overrideFile === '') {
            throw new RuntimeException('Brak ścieżki routing.rules.override.json.', 500);
        }
        $current = GeoRouter::loadRules($cfg);
        $byId = [];
        foreach ($regionsInput as $r) {
            if (is_array($r) && !empty($r['id'])) {
                $byId[(string)$r['id']] = $r;
            }
        }

        $nextRegions = [];
        foreach ((array)$current['regions'] as $region) {
            $rid = (string)($region['id'] ?? '');
            if (isset($byId[$rid])) {
                $patch = $byId[$rid];
                if (!empty($patch['default_currency'])) {
                    $curr = strtoupper(trim((string)$patch['default_currency']));
                    if (!in_array($curr, self::ALLOWED_CURRENCIES, true)) {
                        throw new RuntimeException("Nieobsługiwana waluta: {$curr}.", 422);
                    }
                    $region['default_currency'] = $curr;
                }
                foreach (['payment', 'subscription'] as $mode) {
                    if (isset($patch['provider_order'][$mode]) && is_array($patch['provider_order'][$mode])) {
                        $cleaned = [];
                        foreach ($patch['provider_order'][$mode] as $pid) {
                            $pidStr = trim((string)$pid);
                            if (!in_array($pidStr, self::ALLOWED_PROVIDERS, true)) {
                                throw new RuntimeException("Nieznany operator płatności: {$pidStr}.", 422);
                            }
                            if (!in_array($pidStr, $cleaned, true)) {
                                $cleaned[] = $pidStr;
                            }
                        }
                        if ($cleaned === []) {
                            throw new RuntimeException("Lista operatorów dla {$rid}/{$mode} nie może być pusta.", 422);
                        }
                        $region['provider_order'][$mode] = $cleaned;
                    }
                }
            }
            $nextRegions[] = $region;
        }
        $current['regions'] = $nextRegions;
        $current['updated_at'] = gmdate('c');
        $current['updated_by'] = AdminAuth::ALLOWED_ADMIN_EMAIL;

        $json = json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        self::atomicWriteWithBackup($overrideFile, $json);
        return GeoRouter::loadRules($cfg);
    }

    public static function resetRoutingRules(array $cfg): array
    {
        $overrideFile = (string)($cfg['routing_rules_override_file'] ?? '');
        if ($overrideFile !== '' && is_file($overrideFile)) {
            if (!@unlink($overrideFile)) {
                throw new RuntimeException('Nie udało się usunąć nadpisania reguł geo-routingu.', 500);
            }
        }
        return GeoRouter::loadRules($cfg);
    }

    private static function atomicWriteWithBackup(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu prywatnej konfiguracji.', 500);
        }
        if (is_file($path)) {
            $backup = $path . '.bak-' . gmdate('YmdHis');
            if (!@copy($path, $backup)) {
                throw new RuntimeException('Nie udało się utworzyć kopii zapasowej konfiguracji.', 500);
            }
            @chmod($backup, 0600);
        }
        $tmp = tempnam($dir, '.cfg-tmp-');
        if ($tmp === false) {
            throw new RuntimeException('Nie można utworzyć pliku tymczasowego konfiguracji.', 500);
        }
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException('Zapis konfiguracji nie powiódł się.', 500);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Nie udało się atomowo podmienić pliku konfiguracji.', 500);
        }
    }
}
