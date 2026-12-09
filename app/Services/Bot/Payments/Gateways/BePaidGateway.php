<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class BePaidGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $reply = $request('https://checkout.bepaid.by/ctp/api/checkouts', [
            self::basic($id, $secret), $jsonHeader, 'Accept: application/json', 'X-API-Version: 2',
        ], self::json(['checkout' => [
            'transaction_type' => 'payment', 'test' => false,
            'order' => ['currency' => $currency, 'amount' => $order['cents'], 'description' => $name, 'tracking_id' => $ref],
            'settings' => [
                'success_url' => $urls['status'], 'fail_url' => $urls['cancel'], 'return_url' => $urls['status'],
                'notification_url' => $urls['hook'].'&ref='.$ref,
            ],
        ]]));

        return self::invoice($reply['checkout'] ?? [], 'token', 'redirect_url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $ref = $query['ref'] ?? '';
        $order = is_string($ref) ? $find($ref, true) : null;
        if (! $order || $order['state'] !== 'pending') {
            return [];
        }
        $token = $order['gateway_id'];
        $reply = $request('https://checkout.bepaid.by/ctp/api/checkouts/'.rawurlencode($token),
            [self::basic($id, $secret), 'Accept: application/json', 'X-API-Version: 2'], '', 'GET');
        $data = $reply['checkout'] ?? [];
        $payment = $data['gateway_response']['payment'] ?? [];

        return ($data['token'] ?? '') === $token && ($data['test'] ?? true) === false
            && ($payment['status'] ?? '') === 'successful' && ($data['status'] ?? '') === 'successful'
            && is_int($payment['amount'] ?? null)
            ? self::signal($token, (string) ($data['order']['tracking_id'] ?? ''), $payment['amount'],
                (string) ($payment['currency'] ?? ''), (string) ($payment['uid'] ?? ''))
            : [];
    }
}
