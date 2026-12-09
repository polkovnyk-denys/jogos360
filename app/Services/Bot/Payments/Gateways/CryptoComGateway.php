<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class CryptoComGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $formHeader = 'Content-Type: application/x-www-form-urlencoded';
        $reply = $request('https://pay.crypto.com/api/payments', [self::basic($id, ''), $formHeader], self::form([
            'amount' => $order['cents'], 'currency' => $currency, 'description' => $name, 'order_id' => $ref,
            'return_url' => $urls['status'], 'cancel_url' => $urls['cancel'],
        ]));

        return self::invoice($reply, 'id', 'payment_url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        if (! self::signatureMatches($server['HTTP_PAY_SIGNATURE'] ?? '', $raw, $secret)) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $payment = $event['data']['object'] ?? [];
        if (($event['type'] ?? '') !== 'payment.captured' || ($payment['status'] ?? '') !== 'succeeded'
            || ($payment['live_mode'] ?? false) !== true || ! is_int($payment['amount'] ?? null)) {
            return [];
        }

        return self::signal((string) ($payment['id'] ?? ''), (string) ($payment['order_id'] ?? ''), $payment['amount'],
            (string) ($payment['currency'] ?? ''), (string) ($payment['id'] ?? ''));
    }
}
