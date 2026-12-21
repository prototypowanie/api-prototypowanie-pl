<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * Data-driven Geo-Location Payment Provider & Tax Entity Router (routing.rules.json).
 */
final class GeoRouter
{
    public static function loadRules(array $cfg): array
    {
        $overrideFile = (string)($cfg['routing_rules_override_file'] ?? '');
        if ($overrideFile !== '' && is_file($overrideFile)) {
            $override = json_decode((string)file_get_contents($overrideFile), true);
            if (is_array($override) && is_array($override['regions'] ?? null)) {
                return $override;
            }
        }
        $file = (string)($cfg['routing_rules_file'] ?? '');
        if ($file === '' || !is_file($file)) {
            throw new RuntimeException('Brak pliku routing.rules.json.', 500);
        }
        $rules = json_decode((string)file_get_contents($file), true);
        if (!is_array($rules) || !is_array($rules['regions'] ?? null)) {
            throw new RuntimeException('Nieprawidłowa struktura routing.rules.json.', 500);
        }
        return $rules;
    }

    public static function detectCountryFromHeaders(array $server): string
    {
        foreach (['HTTP_CF_IPCOUNTRY', 'HTTP_X_COUNTRY_CODE', 'GEOIP_COUNTRY_CODE'] as $hdr) {
            $val = strtoupper(trim((string)($server[$hdr] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $val) === 1 && $val !== 'XX' && $val !== 'T1') {
                return $val;
            }
        }
        return 'PL';
    }

    public static function resolve(
        string $country,
        string $mode,
        string $requestedCurrency,
        string $vatId,
        array $cfg,
        array $server = []
    ): array {
        $cc = strtoupper(trim($country));
        if (preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            $cc = self::detectCountryFromHeaders($server);
        }
        $normMode = in_array($mode, ['payment', 'subscription'], true) ? $mode : 'payment';
        $rules = self::loadRules($cfg);

        $matched = null;
        $fallback = null;
        foreach ($rules['regions'] as $region) {
            $countries = array_map('strtoupper', (array)($region['match_countries'] ?? []));
            if (in_array($cc, $countries, true)) {
                $matched = $region;
                break;
            }
            if (in_array('*', $countries, true)) {
                $fallback = $region;
            }
        }
        $region = $matched ?? $fallback ?? throw new RuntimeException('Brak dopasowanej reguły geo-routingu.', 500);
        $regionId = (string)($region['id'] ?? 'GLOBAL');

        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($vatId)));
        if ($regionId === 'EU') {
            $hasEuVat = preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1;
            $vatBps = $hasEuVat
                ? (int)($region['vat_bps_with_vat_id'] ?? 0)
                : (int)($region['vat_bps_without_vat_id'] ?? 2300);
            $vatRule = $hasEuVat ? 'EU Reverse Charge 0% (VAT-UE)' : 'EU bez aktywnego VAT-UE (23%)';
        } else {
            $vatBps = (int)($region['vat_bps'] ?? 0);
            $vatRule = (string)($region['vat_rule'] ?? 'Eksport 0%');
        }

        $order = (array)($region['provider_order'][$normMode] ?? ['stripe', 'bank_transfer', 'sandbox']);
        $configuredLive = [];
        $selectedProvider = 'bank_transfer';
        foreach ($order as $cand) {
            if (RouterConfig::providerConfigured((string)$cand, $cfg)) {
                if (!in_array($cand, ['bank_transfer', 'sandbox'], true)) {
                    $configuredLive[] = $cand;
                }
            }
        }
        if ($configuredLive !== []) {
            $selectedProvider = $configuredLive[0];
        } elseif (RouterConfig::providerConfigured('bank_transfer', $cfg)) {
            $selectedProvider = 'bank_transfer';
        } elseif (RouterConfig::providerConfigured('sandbox', $cfg)) {
            $selectedProvider = 'sandbox';
        }

        $currency = strtoupper(trim($requestedCurrency));
        if (!in_array($currency, ['PLN', 'EUR', 'USD'], true)) {
            $currency = (string)($region['default_currency'] ?? 'PLN');
        }

        return [
            'routing_version' => (string)($rules['schema'] ?? 'prototypowanie.pay-router/rules-v1'),
            'country' => $cc,
            'region' => $regionId,
            'mode' => $normMode,
            'billing_entity' => (array)($region['billing_entity'] ?? $rules['default_entity']),
            'currency' => $currency,
            'recommended_currency' => (string)($region['default_currency'] ?? 'PLN'),
            'vat_bps' => $vatBps,
            'vat_rule' => $vatRule,
            'provider_order' => array_values($order),
            'configured_live_providers' => $configuredLive,
            'selected_provider' => $selectedProvider,
            'live_psp_available' => $configuredLive !== [],
        ];
    }
}
