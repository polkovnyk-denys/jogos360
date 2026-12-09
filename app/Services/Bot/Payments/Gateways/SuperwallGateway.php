<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use Closure;

final class SuperwallGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $cents = $order['cents'];
        $currency = $order['currency'];
        $ref = $order['reference'];
        $headers = ['Authorization: Bearer '.$keys['apiKey'], 'Content-Type: application/json'];
        [$link, $priceId] = explode(' ', $product, 2);
        $price = $request('https://api.stripe.com/v1/prices/'.rawurlencode($priceId), [$headers[0]], '', 'GET');
        if (($price['id'] ?? '') !== $priceId || ($price['type'] ?? '') !== 'one_time'
            || ($price['active'] ?? false) !== true || ($price['livemode'] ?? false) !== true
            || ($price['unit_amount'] ?? null) !== $cents || strtoupper((string) ($price['currency'] ?? '')) !== $currency) {
            throw new CheckoutError('Установите в Superwall разовую цену Stripe в USD, совпадающую с ценой курса.', 409);
        }

        return ['id' => $ref, 'url' => $link.'?app_user_id=bot_'.$ref];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! self::signatureMatches($server['HTTP_STRIPE_SIGNATURE'] ?? '', $raw, $keys['secret'])) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $data = $event['data'] ?? [];
        $session = $data['object'] ?? [];
        $ref = self::checkoutReference($session['client_reference_id'] ?? '', $session['metadata']['_sw_app_user_id'] ?? '');
        $order = $ref === '' ? null : $find($ref, true);
        $checkout = $session['id'] ?? '';
        if (! $order || $order['state'] !== 'pending' || ($event['livemode'] ?? false) !== true
            || ! in_array($event['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
            || ($session['mode'] ?? '') !== 'payment' || ($session['payment_status'] ?? '') !== 'paid'
            || ! is_string($checkout) || ! str_starts_with($checkout, 'cs_live_')) {
            return [];
        }
        $reply = $request('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($checkout).'/line_items?limit=2',
            ['Authorization: Bearer '.$keys['apiKey']], '', 'GET');
        $items = $reply['data'] ?? [];
        $item = $items[0] ?? [];
        $priceId = explode(' ', $order['product'], 2)[1];

        return is_array($items) && count($items) === 1 && ($reply['has_more'] ?? true) === false
            && ($item['price']['id'] ?? '') === $priceId && ($item['quantity'] ?? null) === 1
            && ($item['amount_discount'] ?? null) === 0 && is_int($item['amount_subtotal'] ?? null)
            ? self::signal($order['gateway_id'], $ref, $item['amount_subtotal'],
                strtoupper((string) ($item['currency'] ?? '')), $checkout)
            : [];
    }
}
