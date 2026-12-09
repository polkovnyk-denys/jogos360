<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use Closure;

final class DodoPaymentsGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $cents = $order['cents'];
        $currency = $order['currency'];
        $headers = ['Authorization: Bearer '.$keys['apiKey'], 'Content-Type: application/json'];
        $base = 'https://live.dodopayments.com';
        $item = $request($base.'/products/'.rawurlencode($product), $headers, '', 'GET');
        $price = $item['price'] ?? [];
        if (($item['product_id'] ?? '') !== $product || ($item['is_recurring'] ?? true) !== false
            || ($price['currency'] ?? '') !== $currency || ($price['price'] ?? null) !== $cents
            || ! empty($item['pricing_mode'])
            || ($price['pay_what_you_want'] ?? false) || ($price['purchasing_power_parity'] ?? false)
            || ($price['discount_bps'] ?? $price['discount'] ?? 0) !== 0) {
            throw new CheckoutError('В Dodo Payments проверьте разовую цену в USD, скидки и локальное ценообразование.', 409);
        }
        $reply = $request($base.'/checkouts', $headers, self::json([
            'product_cart' => [['product_id' => $product, 'quantity' => 1]], 'billing_currency' => $currency,
            'return_url' => $urls['status'], 'metadata' => ['bot_order' => $order['reference']] + ['bot_tax_inclusive' => ! empty($price['tax_inclusive']) ? '1' : '0'],
            'feature_flags' => ['allow_discount_code' => false, 'redirect_immediately' => true],
        ]));

        return self::invoice($reply, 'session_id', 'checkout_url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! self::standardWebhook($raw, $server, $keys['secret'], false)) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $data = $event['data'] ?? [];
        $paymentId = $data['payment_id'] ?? '';
        if (($event['type'] ?? '') !== 'payment.succeeded' || ! is_string($paymentId) || $paymentId === '') {
            return [];
        }
        $data = $request('https://live.dodopayments.com/payments/'.rawurlencode($paymentId),
            ['Authorization: Bearer '.$keys['apiKey']], '', 'GET');
        $checkout = $data['checkout_session_id'] ?? '';
        $order = is_string($checkout) && $checkout !== '' ? $find($checkout) : null;
        $cart = $data['product_cart'] ?? [];
        if (! $order || ($data['payment_id'] ?? '') !== $paymentId || ($data['status'] ?? '') !== 'succeeded'
            || ! is_array($cart) || count($cart) !== 1 || ($cart[0]['product_id'] ?? '') !== $order['product']
            || ($cart[0]['quantity'] ?? null) !== 1 || ! empty($data['subscription_ids']) || ! empty($data['subscription_id'])
            || ! empty($data['discount_id']) || ! empty($data['discounts']) || ! empty($data['refund_status'])
            || ! is_int($data['total_amount'] ?? null) || ! is_int($data['tax'] ?? 0)) {
            return [];
        }
        $tax = ($data['metadata']['bot_tax_inclusive'] ?? '') === '1' ? 0 : ($data['tax'] ?? 0);

        return self::signal($checkout, (string) ($data['metadata']['bot_order'] ?? ''), $data['total_amount'] - $tax,
            (string) ($data['currency'] ?? ''), $paymentId);
    }
}
