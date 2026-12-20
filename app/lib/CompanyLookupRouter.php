<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * Multi-source NIP / VAT-UE router (MF Wykaz VAT, GUS BIR1, CEIDG v3, EU VIES, KRS API) with SQLite WAL cache.
 */
final class CompanyLookupRouter
{
    public static function validatePlChecksum(string $digits): bool
    {
        if (preg_match('/^[0-9]{10}$/', $digits) !== 1) {
            return false;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int)$digits[$i]) * $weights[$i];
        }
        $mod = $sum % 11;
        return $mod !== 10 && $mod === (int)$digits[9];
    }

    public static function normalize(string $rawNip, string $country = 'PL'): array
    {
        $clean = strtoupper((string)preg_replace('/[\s.\-\/]+/', '', trim($rawNip)));
        $cc = strtoupper(trim($country));
        if ($cc === '' || preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            $cc = 'PL';
        }
        if ($clean === '') {
            throw new RuntimeException('Podaj numer NIP lub VAT-UE przed wyszukaniem.', 422);
        }

        if (preg_match('/^([A-Z]{2})([A-Z0-9]{6,14})$/', $clean, $m) === 1) {
            $prefix = $m[1];
            $number = $m[2];
            $isoCountry = $prefix === 'EL' ? 'GR' : $prefix;
        } else {
            $isoCountry = $cc;
            $number = $clean;
        }

        if ($isoCountry === 'PL') {
            if (!self::validatePlChecksum($number)) {
                throw new RuntimeException('Nieprawidłowy polski numer NIP (błędna suma kontrolna lub długość).', 422);
            }
            return [
                'country' => 'PL',
                'vies_country' => 'PL',
                'number' => $number,
                'vat_id' => 'PL' . $number,
            ];
        }

        if (preg_match('/^[A-Z0-9]{6,14}$/', $number) !== 1) {
            throw new RuntimeException('Nieprawidłowy format numeru VAT-UE.', 422);
        }
        return [
            'country' => $isoCountry,
            'vies_country' => $isoCountry === 'GR' ? 'EL' : $isoCountry,
            'number' => $number,
            'vat_id' => $isoCountry . $number,
        ];
    }

    public static function httpRequest(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeout = 8
    ): array {
        if (!extension_loaded('curl')) {
            return ['status' => 0, 'body' => '', 'error' => 'Brak rozszerzenia cURL w PHP.'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init failed'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(4, max(1, $timeout)),
            CURLOPT_TIMEOUT => max(2, $timeout),
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: api-prototypowanie-pl/1.0'], $headers),
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body ?? '';
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
        return [
            'status' => $code,
            'body' => is_string($resp) ? $resp : '',
            'error' => $err,
        ];
    }

    private static function cleanViesField(mixed $value): string
    {
        $str = trim((string)$value);
        if ($str === '' || $str === '---') {
            return '';
        }
        $normalized = preg_replace('/\r?\n+/', ', ', $str);
        return trim((string)$normalized, " \t,");
    }

    private static function queryMfWykaz(array $norm, array $provCfg, callable $http, int $now): array
    {
        $base = (string)($provCfg['base_url'] ?? 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/');
        $url = rtrim($base, '/') . '/' . rawurlencode($norm['number']) . '?date=' . gmdate('Y-m-d', $now);
        $res = $http('GET', $url, ['Accept: application/json'], null, 8);
        $status = (int)($res['status'] ?? 0);
        $json = json_decode((string)($res['body'] ?? ''), true);

        if ($status === 429 || (is_array($json) && (($json['code'] ?? '') === 'WL-191'))) {
            $untilMidnight = max(300, ((int)strtotime('tomorrow UTC', $now)) - $now);
            return [
                'outcome' => 'error',
                'error' => 'MF Wykaz VAT limit dzienny IP (WL-191)',
                'force_cooldown' => $untilMidnight,
            ];
        }
        if ($status === 400 && is_array($json) && !empty($json['message'])) {
            throw new RuntimeException('MF Wykaz VAT: ' . (string)$json['message'], 422);
        }
        if ($status !== 200 || !is_array($json)) {
            $err = trim((string)($res['error'] ?? ''));
            return ['outcome' => 'error', 'error' => 'MF HTTP ' . $status . ($err !== '' ? ' ' . $err : '')];
        }
        $subject = $json['result']['subject'] ?? null;
        if (!is_array($subject) || empty($subject['name'])) {
            return ['outcome' => 'not_found'];
        }
        $address = trim((string)($subject['workingAddress'] ?? ''));
        if ($address === '') {
            $address = trim((string)($subject['residenceAddress'] ?? ''));
        }
        return [
            'outcome' => 'found',
            'company' => [
                'found' => true,
                'valid' => true,
                'source' => 'mf-wykaz-vat',
                'country' => 'PL',
                'nip' => $norm['number'],
                'vat_id' => 'PL' . $norm['number'],
                'name' => trim((string)$subject['name']),
                'address' => $address,
                'vat_status' => trim((string)($subject['statusVat'] ?? '')),
                'regon' => trim((string)($subject['regon'] ?? '')),
                'krs' => trim((string)($subject['krs'] ?? '')),
            ],
        ];
    }

    private static function extractSoapBodyXml(string $rawBody): string
    {
        if (preg_match('/<s:Envelope[\s\S]*<\/s:Envelope>/i', $rawBody, $m) === 1) {
            return $m[0];
        }
        if (preg_match('/<soap:Envelope[\s\S]*<\/soap:Envelope>/i', $rawBody, $m) === 1) {
            return $m[0];
        }
        return trim($rawBody);
    }

    private static function birEnvelope(string $action, string $endpoint, string $bodyXml): string
    {
        return '<soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope" '
            . 'xmlns:ns="http://CIS/BIR/PUBL/2014/07" xmlns:dat="http://CIS/BIR/PUBL/2014/07/DataContract">'
            . '<soap:Header xmlns:wsa="http://www.w3.org/2005/08/addressing">'
            . '<wsa:To>' . htmlspecialchars($endpoint, ENT_XML1, 'UTF-8') . '</wsa:To>'
            . '<wsa:Action>' . htmlspecialchars($action, ENT_XML1, 'UTF-8') . '</wsa:Action>'
            . '</soap:Header><soap:Body>' . $bodyXml . '</soap:Body></soap:Envelope>';
    }

    private static function extractXmlTagValue(string $xml, string $tag): string
    {
        $pattern = '/<(?:[a-z0-9_]+:)?' . preg_quote($tag, '/') . '\b[^>]*>([\s\S]*?)<\/(?:[a-z0-9_]+:)?' . preg_quote($tag, '/') . '>/i';
        if (preg_match($pattern, $xml, $m) !== 1) {
            return '';
        }
        return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function queryGusBir1(array $norm, array $provCfg, callable $http): array
    {
        $apiKey = trim((string)($provCfg['api_key'] ?? ''));
        $endpoint = (string)($provCfg['endpoint'] ?? 'https://wyszukiwarkaregon.stat.gov.pl/wsBIR/UslugaBIRzewnPubl.svc');
        $headersBase = ['Content-Type: application/soap+xml; charset=utf-8'];

        $loginXml = self::birEnvelope(
            'http://CIS/BIR/PUBL/2014/07/IUslugaBIRzewnPubl/Zaloguj',
            $endpoint,
            '<ns:Zaloguj><ns:pKluczUzytkownika>' . htmlspecialchars($apiKey, ENT_XML1, 'UTF-8') . '</ns:pKluczUzytkownika></ns:Zaloguj>'
        );
        $loginRes = $http('POST', $endpoint, $headersBase, $loginXml, 8);
        if ((int)($loginRes['status'] ?? 0) !== 200) {
            return ['outcome' => 'error', 'error' => 'GUS BIR1 Zaloguj HTTP ' . (int)($loginRes['status'] ?? 0)];
        }
        $sid = self::extractXmlTagValue(self::extractSoapBodyXml((string)($loginRes['body'] ?? '')), 'ZalogujResult');
        if ($sid === '') {
            return ['outcome' => 'error', 'error' => 'GUS BIR1 puste sid sesji'];
        }

        try {
            $searchXml = self::birEnvelope(
                'http://CIS/BIR/PUBL/2014/07/IUslugaBIRzewnPubl/DaneSzukajPodmioty',
                $endpoint,
                '<ns:DaneSzukajPodmioty><ns:pParametryWyszukiwania><dat:Nip>'
                . htmlspecialchars($norm['number'], ENT_XML1, 'UTF-8')
                . '</dat:Nip></ns:pParametryWyszukiwania></ns:DaneSzukajPodmioty>'
            );
            $searchRes = $http('POST', $endpoint, array_merge($headersBase, ['sid: ' . $sid]), $searchXml, 8);
            if ((int)($searchRes['status'] ?? 0) !== 200) {
                return ['outcome' => 'error', 'error' => 'GUS BIR1 DaneSzukajPodmioty HTTP ' . (int)($searchRes['status'] ?? 0)];
            }
            $inner = self::extractXmlTagValue(self::extractSoapBodyXml((string)($searchRes['body'] ?? '')), 'DaneSzukajPodmiotyResult');
            if ($inner === '' || !str_contains($inner, '<dane>')) {
                return ['outcome' => 'not_found'];
            }
            $name = self::extractXmlTagValue($inner, 'Nazwa');
            if ($name === '') {
                return ['outcome' => 'not_found'];
            }
            $street = self::extractXmlTagValue($inner, 'Ulica');
            $nr = self::extractXmlTagValue($inner, 'NrNieruchomosci');
            $lok = self::extractXmlTagValue($inner, 'NrLokalu');
            $zip = self::extractXmlTagValue($inner, 'KodPocztowy');
            $city = self::extractXmlTagValue($inner, 'Miejscowosc');
            $streetPart = trim($street . ' ' . $nr . ($lok !== '' ? '/' . $lok : ''));
            $cityPart = trim($zip . ' ' . $city);
            $address = implode(', ', array_filter([$streetPart, $cityPart], static fn (string $s): bool => $s !== ''));
            return [
                'outcome' => 'found',
                'company' => [
                    'found' => true,
                    'valid' => true,
                    'source' => 'gus-bir1',
                    'country' => 'PL',
                    'nip' => $norm['number'],
                    'vat_id' => 'PL' . $norm['number'],
                    'name' => $name,
                    'address' => $address,
                    'vat_status' => 'Aktywny w GUS (' . (self::extractXmlTagValue($inner, 'Typ') ?: 'REGON') . ')',
                    'regon' => self::extractXmlTagValue($inner, 'Regon'),
                    'krs' => '',
                ],
            ];
        } finally {
            $logoutXml = self::birEnvelope(
                'http://CIS/BIR/PUBL/2014/07/IUslugaBIRzewnPubl/Wyloguj',
                $endpoint,
                '<ns:Wyloguj><ns:pIdentyfikatorSesji>' . htmlspecialchars($sid, ENT_XML1, 'UTF-8') . '</ns:pIdentyfikatorSesji></ns:Wyloguj>'
            );
            $http('POST', $endpoint, array_merge($headersBase, ['sid: ' . $sid]), $logoutXml, 3);
        }
    }

    private static function queryCeidgV3(array $norm, array $provCfg, callable $http): array
    {
        $token = trim((string)($provCfg['token'] ?? ''));
        $base = (string)($provCfg['base_url'] ?? 'https://dane.biznes.gov.pl/api/ceidg/v3/firmy');
        $url = $base . (str_contains($base, '?') ? '&' : '?') . 'nip=' . rawurlencode($norm['number']);
        $res = $http('GET', $url, ['Accept: application/json', 'Authorization: Bearer ' . $token], null, 8);
        $status = (int)($res['status'] ?? 0);
        if ($status === 204 || $status === 404) {
            return ['outcome' => 'not_found'];
        }
        $json = json_decode((string)($res['body'] ?? ''), true);
        if ($status !== 200 || !is_array($json)) {
            return ['outcome' => 'error', 'error' => 'CEIDG v3 HTTP ' . $status];
        }
        $firmy = $json['firmy'] ?? [];
        if (!is_array($firmy) || empty($firmy[0]) || !is_array($firmy[0])) {
            return ['outcome' => 'not_found'];
        }
        $f = $firmy[0];
        $name = trim((string)($f['nazwa'] ?? ''));
        if ($name === '') {
            $w = is_array($f['wlasciciel'] ?? null) ? $f['wlasciciel'] : [];
            $name = trim(((string)($w['imie'] ?? '')) . ' ' . ((string)($w['nazwisko'] ?? '')));
        }
        $adr = is_array($f['adresDzialalnosci'] ?? null) ? $f['adresDzialalnosci'] : (is_array($f['adresKorespondencyjny'] ?? null) ? $f['adresKorespondencyjny'] : []);
        $street = trim(((string)($adr['ulica'] ?? '')) . ' ' . ((string)($adr['budynek'] ?? '')) . (!empty($adr['lokal']) ? '/' . $adr['lokal'] : ''));
        $city = trim(((string)($adr['kod'] ?? '')) . ' ' . ((string)($adr['miasto'] ?? '')));
        $address = implode(', ', array_filter([$street, $city], static fn (string $s): bool => $s !== ''));
        return [
            'outcome' => 'found',
            'company' => [
                'found' => true,
                'valid' => true,
                'source' => 'ceidg-v3',
                'country' => 'PL',
                'nip' => $norm['number'],
                'vat_id' => 'PL' . $norm['number'],
                'name' => $name,
                'address' => $address,
                'vat_status' => trim((string)($f['status'] ?? 'CEIDG')),
                'regon' => trim((string)($f['wlasciciel']['regon'] ?? ($f['regon'] ?? ''))),
                'krs' => '',
            ],
        ];
    }

    private static function queryEuVies(array $norm, array $provCfg, callable $http): array
    {
        $base = (string)($provCfg['base_url'] ?? 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/');
        $url = rtrim($base, '/') . '/' . rawurlencode($norm['vies_country']) . '/vat/' . rawurlencode($norm['number']);
        $res = $http('GET', $url, ['Accept: application/json'], null, 8);
        $status = (int)($res['status'] ?? 0);
        $json = json_decode((string)($res['body'] ?? ''), true);
        if ($status !== 200 || !is_array($json)) {
            $err = trim((string)($res['error'] ?? ''));
            return ['outcome' => 'error', 'error' => 'EU VIES HTTP ' . $status . ($err !== '' ? ' ' . $err : '')];
        }
        if (empty($json['isValid'])) {
            return ['outcome' => 'not_found'];
        }
        return [
            'outcome' => 'found',
            'company' => [
                'found' => true,
                'valid' => true,
                'source' => 'eu-vies',
                'country' => $norm['country'],
                'nip' => $norm['number'],
                'vat_id' => $norm['vat_id'],
                'name' => self::cleanViesField($json['name'] ?? ''),
                'address' => self::cleanViesField($json['address'] ?? ''),
                'vat_status' => 'VAT-UE aktywny',
            ],
        ];
    }

    private static function enrichFromKrs(array $company, array $cfg, callable $http): array
    {
        $krsCfg = $cfg['company_providers']['krs_api'] ?? [];
        $krs = preg_replace('/[^0-9]/', '', (string)($company['krs'] ?? ''));
        if (empty($krsCfg['enabled']) || $krs === '' || !empty($company['address'])) {
            return $company;
        }
        $krsPadded = str_pad($krs, 10, '0', STR_PAD_LEFT);
        $base = (string)($krsCfg['base_url'] ?? 'https://api-krs.ms.gov.pl/api/krs/OdpisAktualny/');
        $url = rtrim($base, '/') . '/' . rawurlencode($krsPadded) . '?rejestr=P&format=json';
        $res = $http('GET', $url, ['Accept: application/json'], null, 3);
        if ((int)($res['status'] ?? 0) !== 200) {
            return $company;
        }
        $json = json_decode((string)($res['body'] ?? ''), true);
        $s = $json['odpis']['dane']['dzial1']['siedzibaIAdres']['adres'] ?? null;
        if (is_array($s)) {
            $street = trim(((string)($s['ulica'] ?? '')) . ' ' . ((string)($s['nrDomu'] ?? '')) . (!empty($s['nrLokalu']) ? '/' . $s['nrLokalu'] : ''));
            $city = trim(((string)($s['kodPocztowy'] ?? '')) . ' ' . ((string)($s['miejscowosc'] ?? '')));
            $addr = implode(', ', array_filter([$street, $city], static fn (string $v): bool => $v !== ''));
            if ($addr !== '') {
                $company['address'] = $addr;
            }
        }
        return $company;
    }

    private static function isProviderConfigured(string $providerId, array $provCfg): bool
    {
        if (empty($provCfg['enabled'])) {
            return false;
        }
        return match ($providerId) {
            'gus_bir1' => trim((string)($provCfg['api_key'] ?? '')) !== '',
            'ceidg_v3' => trim((string)($provCfg['token'] ?? '')) !== '',
            default => true,
        };
    }

    public static function lookup(
        string $rawNip,
        string $country,
        array $cfg,
        CompanyCacheStore $cache,
        bool $forceRefresh = false,
        ?callable $httpClient = null,
        ?int $now = null
    ): array {
        $ts = $now ?? time();
        $http = $httpClient ?? [self::class, 'httpRequest'];
        $norm = self::normalize($rawNip, $country);
        $cacheKey = $norm['country'] . ':' . $norm['number'];
        $cacheCfg = $cfg['company_cache'] ?? [];
        $freshTtl = (int)($cacheCfg['fresh_ttl_sec'] ?? 86400);
        $staleTtl = (int)($cacheCfg['stale_ttl_sec'] ?? 2592000);
        $negTtl = (int)($cacheCfg['negative_ttl_sec'] ?? 1800);
        $threshold = (int)($cacheCfg['circuit_fail_threshold'] ?? 3);
        $cooldown = (int)($cacheCfg['circuit_cooldown_sec'] ?? 300);

        $staleCandidate = null;
        $cached = $cache->get($cacheKey, $ts);
        if (!$forceRefresh && $cached !== null) {
            $isNeg = ((int)$cached['row']['is_negative']) === 1;
            if ($cached['state'] === 'fresh') {
                if ($isNeg) {
                    throw new RuntimeException((string)($cached['payload']['error'] ?? 'Podmiot nie został znaleziony w cache.'), 404);
                }
                $company = $cached['payload'];
                $company['cache'] = [
                    'hit' => true,
                    'stale' => false,
                    'fetched_at' => (int)$cached['row']['fetched_at'],
                    'expires_at' => (int)$cached['row']['expires_at'],
                ];
                return $company;
            }
            if ($cached['state'] === 'stale' && !$isNeg) {
                $staleCandidate = $cached;
            }
        }

        $chain = $norm['country'] === 'PL'
            ? ['mf_wykaz', 'gus_bir1', 'ceidg_v3', 'eu_vies']
            : ['eu_vies'];

        $trace = [];
        $notFoundCount = 0;
        $errorOrSkipCount = 0;

        foreach ($chain as $providerId) {
            $provCfg = $cfg['company_providers'][$providerId] ?? [];
            if (!self::isProviderConfigured($providerId, $provCfg)) {
                continue;
            }
            $stateKey = $providerId === 'eu_vies' ? 'eu_vies:' . $norm['vies_country'] : $providerId;
            $dailyLimit = $providerId === 'mf_wykaz' ? (int)($provCfg['daily_limit'] ?? 90) : 0;
            $gate = $cache->canQueryProvider($stateKey, $ts, $dailyLimit);
            if (empty($gate['allowed'])) {
                $errorOrSkipCount++;
                $trace[] = ['provider' => $stateKey, 'status' => 'skipped', 'reason' => $gate['reason']];
                continue;
            }

            $res = match ($providerId) {
                'mf_wykaz' => self::queryMfWykaz($norm, $provCfg, $http, $ts),
                'gus_bir1' => self::queryGusBir1($norm, $provCfg, $http),
                'ceidg_v3' => self::queryCeidgV3($norm, $provCfg, $http),
                'eu_vies' => self::queryEuVies($norm, $provCfg, $http),
            };

            if ($res['outcome'] === 'found') {
                $cache->recordProviderSuccess($stateKey, $ts);
                $company = self::enrichFromKrs($res['company'], $cfg, $http);
                $cache->putPositive($cacheKey, $company, $ts, $freshTtl, $staleTtl);
                $trace[] = ['provider' => $stateKey, 'status' => 'found'];
                $company['cache'] = [
                    'hit' => false,
                    'stale' => false,
                    'fetched_at' => $ts,
                    'expires_at' => $ts + $freshTtl,
                ];
                $company['routing_trace'] = $trace;
                return $company;
            }
            if ($res['outcome'] === 'not_found') {
                $cache->recordProviderSuccess($stateKey, $ts);
                $notFoundCount++;
                $trace[] = ['provider' => $stateKey, 'status' => 'not_found'];
                continue;
            }

            $errMsg = (string)($res['error'] ?? 'Błąd dostawcy');
            $forceCd = isset($res['force_cooldown']) ? (int)$res['force_cooldown'] : null;
            $cache->recordProviderFailure($stateKey, $ts, $errMsg, $threshold, $cooldown, $forceCd);
            $errorOrSkipCount++;
            $trace[] = ['provider' => $stateKey, 'status' => 'error', 'reason' => $errMsg];
        }

        if ($staleCandidate !== null && $errorOrSkipCount > 0) {
            $company = $staleCandidate['payload'];
            $company['cache'] = [
                'hit' => true,
                'stale' => true,
                'fetched_at' => (int)$staleCandidate['row']['fetched_at'],
                'expires_at' => (int)$staleCandidate['row']['expires_at'],
            ];
            $company['routing_trace'] = $trace;
            return $company;
        }

        if ($notFoundCount > 0 && $errorOrSkipCount === 0) {
            $msg = 'Nie znaleziono aktywnego podmiotu dla ' . $norm['vat_id'] . ' w dostępnych rejestrach.';
            $cache->putNegative($cacheKey, $norm['country'], $norm['number'], $norm['vat_id'], 'router', $msg, $ts, $negTtl);
            throw new RuntimeException($msg, 404);
        }

        throw new RuntimeException('Wszystkie aktywne rejestry NIP / VIES są chwilowo niedostępne lub wyczerpały limit zapytań.', 502);
    }

    public static function providerStatuses(array $cfg, CompanyCacheStore $cache, ?int $now = null): array
    {
        $ts = $now ?? time();
        $states = $cache->allProviderStates($ts);
        $providers = [];
        foreach (($cfg['company_providers'] ?? []) as $id => $pCfg) {
            $st = $states[$id] ?? ['day_count' => 0, 'consec_errors' => 0, 'circuit_open' => false, 'circuit_open_until' => 0];
            $providers[] = [
                'id' => $id,
                'enabled' => !empty($pCfg['enabled']),
                'configured' => self::isProviderConfigured((string)$id, (array)$pCfg),
                'daily_limit' => isset($pCfg['daily_limit']) ? (int)$pCfg['daily_limit'] : 0,
                'day_count' => $st['day_count'],
                'circuit_open' => $st['circuit_open'],
                'consec_errors' => $st['consec_errors'],
            ];
        }
        return $providers;
    }
}
