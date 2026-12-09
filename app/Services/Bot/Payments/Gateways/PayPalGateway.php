<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class PayPalGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $jsonHeader = 'Content-Type: application/json';
        $reply = $request('https://api-m.paypal.com/v2/checkout/orders', [
            self::paypalToken($keys, $request), $jsonHeader, 'PayPal-Request-Id: '.$ref,
        ], self::json([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $ref, 'description' => $name,
                'amount' => ['currency_code' => $currency, 'value' => $amount],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                'return_url' => $urls['status'], 'cancel_url' => $urls['cancel'],
            ]]],
        ]));
        $link = '';
        foreach (($reply['links'] ?? []) as $entry) {
            if (in_array($entry['rel'] ?? '', ['payer-action', 'approve'], true)) {
                $link = $entry['href'] ?? '';
                break;
            }
        }

        return self::invoice(['id' => $reply['id'] ?? null, 'url' => $link], 'id', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $event = self::jsonNotification($raw);
        $resource = $event['resource'] ?? [];
        $payment = match ($event['event_type'] ?? '') {
            'CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED' => $resource['id'] ?? '',
            'PAYMENT.CAPTURE.COMPLETED' => $resource['supplementary_data']['related_ids']['order_id'] ?? '',
            default => '',
        };
        $order = is_string($payment) && $payment !== '' ? $find($payment) : null;

        return $order && $order['state'] === 'pending' ? self::status($keys, $order, $request) : [];
    }

    private static function paypalToken(array $keys, Closure $request): string
    {
        $answer = $request('https://api-m.paypal.com/v1/oauth2/token', [
            self::basic($keys['apiKey'], $keys['secret']), 'Content-Type: application/x-www-form-urlencoded',
        ], 'grant_type=client_credentials');
        if (! is_string($answer['access_token'] ?? null) || $answer['access_token'] === '') {
            throw new CheckoutError('PayPal не подтвердил доступ магазина.', 502);
        }

        return 'Authorization: Bearer '.$answer['access_token'];
    }

    public static function status(array $keys, array $order, Closure $request): array
    {
        $authorization = self::paypalToken($keys, $request);
        $url = 'https://api-m.paypal.com/v2/checkout/orders/'.rawurlencode($order['gateway_id']);
        $result = $request($url, [$authorization], '', 'GET');
        $unit = $result['purchase_units'][0] ?? [];
        if (($result['id'] ?? '') !== $order['gateway_id'] || ($unit['reference_id'] ?? '') !== $order['reference']
            || ($unit['amount']['currency_code'] ?? '') !== $order['currency']
            || CheckoutService::cents((string) ($unit['amount']['value'] ?? '')) !== $order['cents']) {
            return [];
        }
        if (($result['status'] ?? '') === 'APPROVED') {
            $request($url.'/capture', [$authorization, 'Content-Type: application/json', 'PayPal-Request-Id: '.$order['reference'].'-capture'], '{}');
            $result = $request($url, [$authorization], '', 'GET');
        }
        $capture = $result['purchase_units'][0]['payments']['captures'][0] ?? [];

        return ($result['status'] ?? '') === 'COMPLETED' && ($capture['status'] ?? '') === 'COMPLETED'
            ? self::signal($order['gateway_id'], $order['reference'], CheckoutService::cents((string) ($capture['amount']['value'] ?? '')),
                (string) ($capture['amount']['currency_code'] ?? ''), (string) ($capture['id'] ?? ''))
            : [];
    }
}
