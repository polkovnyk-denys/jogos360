<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class Przelewy24Gateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $pos = ($keys['extra2'] ?? '') ?: $id;
        $signed = ['sessionId' => $ref, 'merchantId' => (int) $id, 'amount' => $order['cents'], 'currency' => $currency];
        $reply = $request('https://secure.przelewy24.pl/api/v1/transaction/register',
            [self::basic($pos, $secret), $jsonHeader], self::json($signed + [
                'posId' => (int) $pos, 'description' => $name, 'email' => $buyer['email'], 'country' => 'PL', 'language' => 'pl',
                'urlReturn' => $urls['status'], 'urlStatus' => $urls['hook'], 'sign' => self::p24Signature($signed, $keys['extra1']),
            ]));
        $token = $reply['data']['token'] ?? '';

        return ['id' => $ref, 'url' => is_string($token) && $token !== '' ? 'https://secure.przelewy24.pl/trnRequest/'.rawurlencode($token) : ''];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $pos = ($keys['extra2'] ?? '') ?: $id;
        $data = self::jsonNotification($raw);
        $signed = [];
        foreach (['merchantId', 'posId', 'sessionId', 'amount', 'originAmount', 'currency', 'orderId', 'methodId', 'statement'] as $field) {
            $signed[$field] = $data[$field] ?? null;
        }
        if ($signed['merchantId'] !== (int) $id || $signed['posId'] !== (int) $pos
            || ! hash_equals(self::p24Signature($signed, $keys['extra1']), (string) ($data['sign'] ?? ''))) {
            self::invalid();
        }
        $ref = $signed['sessionId'];
        $order = is_string($ref) ? $find($ref) : null;
        if (! $order || $order['state'] !== 'pending' || $order['cents'] !== $signed['amount'] || $order['currency'] !== $signed['currency']
            || ! is_int($signed['orderId'])) {
            return [];
        }
        $verify = ['sessionId' => $ref, 'orderId' => $signed['orderId'], 'amount' => $signed['amount'], 'currency' => $signed['currency']];
        $reply = $request('https://secure.przelewy24.pl/api/v1/transaction/verify',
            [self::basic($pos, $secret), 'Content-Type: application/json'],
            self::json($verify + ['merchantId' => (int) $id, 'posId' => (int) $pos, 'sign' => self::p24Signature($verify, $keys['extra1'])]), 'PUT');

        return ($reply['data']['status'] ?? '') === 'success'
            ? self::signal($ref, $ref, $signed['amount'], $signed['currency'], (string) $signed['orderId']) : [];
    }

    private static function p24Signature(array $data, string $crc): string
    {
        return hash('sha384', self::json($data + ['crc' => $crc]));
    }
}
