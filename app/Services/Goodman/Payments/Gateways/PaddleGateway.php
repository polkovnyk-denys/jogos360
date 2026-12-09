<?php

declare(strict_types=1);

namespace App\Services\Goodman\Payments\Gateways;

use Closure;

final class PaddleGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $cents = $order['cents'];
        $currency = $order['currency'];
        $ref = $order['reference'];
        $metadata = ['goodman_order' => $ref];
        $headers = ['Authorization: Bearer '.$keys['apiKey'], 'Content-Type: application/json'];
        $reply = $request('https://api.paddle.com/transactions', $headers, self::json([
            'currency_code' => $currency, 'collection_mode' => 'automatic', 'custom_data' => $metadata,
            'items' => [['quantity' => 1, 'price' => [
                'product_id' => $product, 'description' => 'Jogos course order '.$ref, 'billing_cycle' => null,
                'tax_mode' => 'external', 'unit_price' => ['amount' => (string) $cents, 'currency_code' => $currency],
                'quantity' => ['minimum' => 1, 'maximum' => 1],
            ]]],
        ]));
        $transaction = $reply['data'] ?? [];

        return self::invoice(['id' => $transaction['id'] ?? null, 'url' => $transaction['checkout']['url'] ?? null], 'id', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! self::paddleWebhook($raw, $server['HTTP_PADDLE_SIGNATURE'] ?? '', $keys['secret'])) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $data = $event['data'] ?? [];
        $transaction = $data['id'] ?? '';
        $order = is_string($transaction) && $transaction !== '' ? $find($transaction) : null;
        $items = $data['items'] ?? [];
        $price = $items[0]['price'] ?? [];
        $totals = $data['details']['totals'] ?? [];
        $subtotal = (string) ($totals['subtotal'] ?? '');

        return $order && ($event['event_type'] ?? '') === 'transaction.completed' && ($data['status'] ?? '') === 'completed'
            && is_array($items) && count($items) === 1 && ($items[0]['quantity'] ?? null) === 1
            && ($price['product_id'] ?? '') === $order['product'] && ($price['billing_cycle'] ?? null) === null
            && (string) ($totals['discount'] ?? '') === '0' && (string) ($totals['credit'] ?? '') === '0'
            && ctype_digit($subtotal)
            ? self::signal($transaction, (string) ($data['custom_data']['goodman_order'] ?? ''), (int) $subtotal,
                (string) ($data['currency_code'] ?? ''), $transaction)
            : [];
    }

    private static function paddleWebhook(string $raw, string $signature, string $secret): bool
    {
        $timestamp = '';
        $hashes = [];
        foreach (explode(';', $signature) as $component) {
            [$field, $value] = array_pad(explode('=', trim($component), 2), 2, '');
            if ($field === 'ts') {
                $timestamp = $value;
            } elseif ($field === 'h1') {
                $hashes[] = $value;
            }
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.':'.$raw, $secret);
        foreach ($hashes as $hash) {
            if (hash_equals($expected, $hash)) {
                return true;
            }
        }

        return false;
    }
}
