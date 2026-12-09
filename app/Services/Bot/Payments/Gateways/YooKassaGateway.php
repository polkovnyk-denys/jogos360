<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class YooKassaGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $reply = $request('https://api.yookassa.ru/v3/payments', [
            self::basic($id, $secret), $jsonHeader, 'Idempotence-Key: '.$ref,
        ], self::json([
            'amount' => ['value' => $amount, 'currency' => $currency], 'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $urls['status']],
            'description' => $name, 'metadata' => ['bot_order' => $ref],
        ]));

        return self::invoice(['id' => $reply['id'] ?? null, 'url' => $reply['confirmation']['confirmation_url'] ?? null], 'id', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $data = self::jsonNotification($raw);
        $paymentId = $data['object']['id'] ?? '';
        if (($data['event'] ?? '') !== 'payment.succeeded' || ! is_string($paymentId) || ! $find($paymentId)) {
            return [];
        }
        $result = $request('https://api.yookassa.ru/v3/payments/'.rawurlencode($paymentId), [self::basic($id, $secret)], '', 'GET');

        return ($result['status'] ?? '') === 'succeeded' && ($result['paid'] ?? false) === true
            && ($result['test'] ?? true) === false && ($result['id'] ?? '') === $paymentId
            ? self::signal($paymentId, (string) ($result['metadata']['bot_order'] ?? ''),
                CheckoutService::cents((string) ($result['amount']['value'] ?? '')), (string) ($result['amount']['currency'] ?? ''), $paymentId)
            : [];
    }
}
