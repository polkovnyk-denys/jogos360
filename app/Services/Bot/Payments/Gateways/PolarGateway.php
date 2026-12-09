<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use Closure;

final class PolarGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $cents = $order['cents'];
        $currency = $order['currency'];
        $headers = ['Authorization: Bearer '.$keys['apiKey'], 'Content-Type: application/json'];
        $base = 'https://api.polar.sh/v1';
        $item = $request($base.'/products/'.rawurlencode($product), $headers, '', 'GET');
        if (($item['id'] ?? '') !== $product || ($item['is_recurring'] ?? true) !== false || ($item['is_archived'] ?? true) !== false) {
            throw new CheckoutError('В Polar нужен активный товар с разовой оплатой.', 409);
        }
        $reply = $request($base.'/checkouts/', $headers, self::json([
            'products' => [$product], 'currency' => strtolower($currency), 'allow_discount_codes' => false,
            'prices' => [$product => [['amount_type' => 'fixed', 'price_currency' => strtolower($currency),
                'price_amount' => $cents, 'tax_behavior' => 'exclusive']]],
            'success_url' => $urls['status'], 'return_url' => $urls['cancel'], 'metadata' => ['bot_order' => $order['reference']],
        ]));
        if (($reply['amount'] ?? null) !== $cents || strtoupper((string) ($reply['currency'] ?? '')) !== $currency) {
            throw new CheckoutError('Polar вернул ссылку с другой ценой или валютой.', 502);
        }

        return self::invoice($reply, 'id', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! self::standardWebhook($raw, $server, $keys['secret'], true)) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $data = $event['data'] ?? [];
        $checkout = $data['checkout_id'] ?? '';
        $order = is_string($checkout) && $checkout !== '' ? $find($checkout) : null;

        return $order && ($event['type'] ?? '') === 'order.paid' && ($data['status'] ?? '') === 'paid'
            && ($data['paid'] ?? false) === true && ($data['discount_amount'] ?? null) === 0
            && ($data['refunded_amount'] ?? 0) === 0 && ($data['product_id'] ?? '') === $order['product']
            && is_int($data['subtotal_amount'] ?? null)
            ? self::signal($checkout, (string) ($data['metadata']['bot_order'] ?? $order['reference']), $data['subtotal_amount'],
                strtoupper((string) ($data['currency'] ?? '')), (string) ($data['id'] ?? ''))
            : [];
    }
}
