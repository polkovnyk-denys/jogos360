<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class RevenueCatGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $product = $order['product'];
        $currency = $order['currency'];
        $ref = $order['reference'];
        [$link] = explode(' ', $product, 2);

        return ['id' => $ref, 'url' => rtrim($link, '/').'/bot_'.$ref.'?currency='.$currency];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        if (! hash_equals('Bearer '.$keys['secret'], $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '')) {
            self::invalid();
        }
        $event = self::jsonNotification($raw);
        $purchase = $event['event'] ?? [];
        $ref = self::checkoutReference($purchase['app_user_id'] ?? '', $purchase['original_app_user_id'] ?? '');
        $order = $ref === '' ? null : $find($ref, true);
        $product = $order ? explode(' ', $order['product'], 2)[1] : null;
        $transaction = $purchase['transaction_id'] ?? '';
        if (! $order || $order['state'] !== 'pending' || ($purchase['type'] ?? '') !== 'NON_RENEWING_PURCHASE'
            || ($purchase['store'] ?? '') !== 'RC_BILLING' || ($purchase['environment'] ?? '') !== 'PRODUCTION'
            || ($purchase['product_id'] ?? '') !== $product || ($purchase['currency'] ?? '') !== $order['currency']
            || ! is_string($transaction) || $transaction === '') {
            return [];
        }
        $url = 'https://api.revenuecat.com/v2/projects/'.rawurlencode($keys['extra1']).'/purchases?store_purchase_identifier='.rawurlencode($transaction);
        $result = $request($url, ['Authorization: Bearer '.$keys['apiKey']], '', 'GET');
        foreach ($result['items'] ?? [] as $verified) {
            if (($verified['store_purchase_identifier'] ?? '') !== $transaction || ($verified['status'] ?? '') !== 'owned'
                || ($verified['quantity'] ?? null) !== 1 || ($verified['environment'] ?? '') !== 'production'
                || ! in_array('bot_'.$ref, [$verified['customer_id'] ?? '', $verified['original_customer_id'] ?? ''], true)) {
                continue;
            }
            $revenue = $verified['revenue_in_usd'] ?? [];
            $gross = CheckoutService::cents((string) ($revenue['gross'] ?? ''));
            $tax = CheckoutService::cents((string) ($revenue['tax'] ?? ''));
            if (($revenue['currency'] ?? '') === 'USD' && $gross !== null
                && ($gross === $order['cents'] || ($tax !== null && $gross - $tax === $order['cents']))) {
                return self::signal($order['gateway_id'], $ref, $order['cents'], 'USD', $transaction);
            }
        }
        if (($result['items'] ?? []) === []) {
            throw new CheckoutError('RevenueCat ещё не вернул покупку через API.', 502);
        }

        return [];
    }
}
