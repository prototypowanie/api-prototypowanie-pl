<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Prototypowanie\PayRouter;

use RuntimeException;

/**
 * HMAC-SHA256 channel protocol & raw-body PSP signature verification for api.prototypowanie.pl.
 */
final class RouterCrypto
{
    public static function sign(string $timestamp, string $rawBody, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    public static function verifyChannelRequest(array $server, string $rawBody, array $channels): array
    {
        $channelId = trim((string)($server['HTTP_X_CHANNEL_ID'] ?? ''));
        $ts = trim((string)($server['HTTP_X_ROUTER_TIMESTAMP'] ?? ''));
        $sig = strtolower(trim((string)($server['HTTP_X_ROUTER_SIGNATURE'] ?? '')));
        if ($channelId === '' || !isset($channels[$channelId]) || empty($channels[$channelId]['secret'])) {
            throw new RuntimeException('Nieznany lub nieautoryzowany kanał płatności.', 401);
        }
        if ($ts === '' || !ctype_digit($ts) || abs(time() - (int)$ts) > 300) {
            throw new RuntimeException('Nieprawidłowy znacznik czasu X-Router-Timestamp.', 401);
        }
        $expected = self::sign($ts, $rawBody, (string)$channels[$channelId]['secret']);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            throw new RuntimeException('Nieprawidłowy podpis HMAC kanału.', 403);
        }
        return ['channel_id' => $channelId] + $channels[$channelId];
    }

    public static function verifyStripeSignature(string $rawBody, string $sigHeader, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || $sigHeader === '') {
            return false;
        }
        $ts = '';
        $sigs = [];
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) === 2) {
                if ($kv[0] === 't') {
                    $ts = $kv[1];
                } elseif ($kv[0] === 'v1') {
                    $sigs[] = strtolower($kv[1]);
                }
            }
        }
        if ($ts === '' || !ctype_digit($ts) || $sigs === [] || ($tolerance > 0 && abs(time() - (int)$ts) > $tolerance)) {
            return false;
        }
        $expected = self::sign($ts, $rawBody, $secret);
        foreach ($sigs as $s) {
            if (hash_equals($expected, $s)) {
                return true;
            }
        }
        return false;
    }

    public static function verifyP24Signature(array $payload, string $crc): bool
    {
        if ($crc === '' || empty($payload['sign'])) {
            return false;
        }
        $data = [
            'merchantId' => (int)($payload['merchantId'] ?? 0),
            'posId' => (int)($payload['posId'] ?? 0),
            'sessionId' => (string)($payload['sessionId'] ?? ''),
            'amount' => (int)($payload['amount'] ?? 0),
            'originAmount' => (int)($payload['originAmount'] ?? 0),
            'currency' => (string)($payload['currency'] ?? ''),
            'orderId' => (int)($payload['orderId'] ?? 0),
            'methodId' => (int)($payload['methodId'] ?? 0),
            'statement' => (string)($payload['statement'] ?? ''),
            'crc' => $crc,
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) && hash_equals(hash('sha384', $json), strtolower((string)$payload['sign']));
    }
}
