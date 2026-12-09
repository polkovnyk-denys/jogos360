<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Payments\CheckoutError;
use Closure;

final class LemonSqueezyGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $cents = $order['cents'];
        $currency = $order['currency'];
        $ref = $order['reference'];
        $metadata = ['bot_order' => $ref];
        $headers = ['Authorization: Bearer '.$keys['apiKey'], 'Content-Type: application/json'];
        $base = 'https://api.lemonsqueezy.com/v1';
        $headers = [$headers[0], 'Accept: application/vnd.api+json', 'Content-Type: application/vnd.api+json'];
        $variant = $request($base.'/variants/'.rawurlencode($product), $headers, '', 'GET')['data'] ?? [];
        $item = $variant['attributes'] ?? [];
        if (($variant['id'] ?? '') !== $product || ($item['status'] ?? '') !== 'published'
            || ($item['test_mode'] ?? true) !== false || ($item['is_subscription'] ?? true) !== false
            || ($item['pay_what_you_want'] ?? true) !== false) {
            throw new CheckoutError('В Lemon Squeezy нужен опубликованный разовый вариант с фиксированной ценой в боевом магазине.', 409);
        }
        $reply = $request($base.'/checkouts', $headers, self::json(['data' => [
            'type' => 'checkouts', 'attributes' => [
                'custom_price' => $cents, 'test_mode' => false, 'preview' => true,
                'expires_at' => gmdate(DATE_ATOM, time() + BotConfig::DAY),
                'product_options' => ['enabled_variants' => [(int) $product], 'redirect_url' => $urls['status'],
                    'receipt_link_url' => $urls['status'], 'receipt_button_text' => 'Open your course'],
                'checkout_options' => ['discount' => false], 'checkout_data' => ['custom' => $metadata],
            ], 'relationships' => [
                'store' => ['data' => ['type' => 'stores', 'id' => $keys['extra1']]],
                'variant' => ['data' => ['type' => 'variants', 'id' => $product]],
            ],
        ]]));
        $checkout = $reply['data']['attributes'] ?? [];
        if (($checkout['preview']['currency'] ?? '') !== $currency || ($checkout['custom_price'] ?? null) !== $cents
            || ($checkout['test_mode'] ?? true) !== false) {
            throw new CheckoutError('Укажите USD в настройках магазина Lemon Squeezy.', 409);
        }

        return self::invoice(['id' => $ref, 'url' => $checkout['url'] ?? null], 'id', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! hash_equals(hash_hmac('sha256', $raw, $keys['secret']), $server['HTTP_X_SIGNATURE'] ?? '')) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $data = $event['data'] ?? [];
        $ref = $event['meta']['custom_data']['bot_order'] ?? '';
        $order = is_string($ref) && $ref !== '' ? $find($ref, true) : null;
        $payment = $data['attributes'] ?? [];
        $item = $payment['first_order_item'] ?? [];

        return $order && ($event['meta']['event_name'] ?? '') === 'order_created' && ($data['type'] ?? '') === 'orders'
            && ($payment['status'] ?? '') === 'paid' && ($payment['test_mode'] ?? true) === false
            && ($payment['refunded'] ?? false) === false && ($payment['discount_total'] ?? null) === 0
            && (string) ($payment['store_id'] ?? '') === $keys['extra1'] && (string) ($item['variant_id'] ?? '') === $order['product']
            && ($item['quantity'] ?? 1) === 1 && ($item['price'] ?? null) === $order['cents']
            && (($payment['subtotal'] ?? null) === $order['cents'] || ($payment['total'] ?? null) === $order['cents'])
            ? self::signal($order['gateway_id'], $ref, $order['cents'], (string) ($payment['currency'] ?? ''), (string) ($data['id'] ?? ''))
            : [];
    }
}
