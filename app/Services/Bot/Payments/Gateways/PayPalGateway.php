<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class PayPalGateway extends Gateway
{
    /** @var list<string> Supported PayPal 2-decimal currencies aligned with tariff currency catalog. */
    public const CURRENCIES = ['USD', 'EUR', 'GBP', 'PLN', 'CAD', 'CHF', 'CZK', 'BRL', 'THB'];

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

    /** Create an in-bot PayPal checkout order without throwing CheckoutError on API failures. */
    public static function createOrder(
        array $keys,
        array $order,
        Closure $request,
        string $returnUrl,
        string $cancelUrl,
    ): array {
        try {
            return self::create('paypal', $keys, $order, $request, [
                'status' => $returnUrl,
                'cancel' => $cancelUrl,
            ], []);
        } catch (CheckoutError) {
            return ['id' => '', 'url' => ''];
        }
    }

    /** Poll PayPal order status (capturing approved orders) and return a normalized in-bot signal. */
    public static function orderStatus(array $keys, array $order, Closure $request): ?array
    {
        try {
            $authorization = self::paypalToken($keys, $request);
        } catch (CheckoutError) {
            return null;
        }
        $gatewayId = (string) ($order['gateway_id'] ?? '');
        $reference = (string) ($order['reference'] ?? '');
        if ($gatewayId === '' || $reference === '') {
            return null;
        }
        $url = 'https://api-m.paypal.com/v2/checkout/orders/'.rawurlencode($gatewayId);
        $result = $request($url, [$authorization], '', 'GET');
        if (! is_array($result) || ($result['id'] ?? '') !== $gatewayId) {
            return null;
        }
        $unit = $result['purchase_units'][0] ?? [];
        if (($unit['reference_id'] ?? '') !== $reference) {
            return null;
        }
        $status = (string) ($result['status'] ?? '');
        if ($status === 'VOIDED') {
            return ['kind' => 'expired', 'ref' => $reference, 'gateway' => $gatewayId];
        }
        $expectedCents = (int) ($order['amount'] ?? $order['cents'] ?? -1);
        $expectedCurrency = strtoupper((string) ($order['currency'] ?? ''));
        if (strtoupper((string) ($unit['amount']['currency_code'] ?? '')) !== $expectedCurrency
            || CheckoutService::cents((string) ($unit['amount']['value'] ?? '')) !== $expectedCents) {
            return null;
        }
        if ($status === 'APPROVED') {
            $request($url.'/capture', [
                $authorization,
                'Content-Type: application/json',
                'PayPal-Request-Id: '.$reference.'-capture',
            ], '{}');
            $result = $request($url, [$authorization], '', 'GET');
            $status = (string) ($result['status'] ?? '');
        }
        $capture = $result['purchase_units'][0]['payments']['captures'][0] ?? [];
        $captureStatus = (string) ($capture['status'] ?? '');
        $captureCents = CheckoutService::cents((string) ($capture['amount']['value'] ?? ''));
        $captureCurrency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $captureId = (string) ($capture['id'] ?? '');
        if (in_array($captureStatus, ['REFUNDED', 'PARTIALLY_REFUNDED', 'REVERSED'], true) && $captureCents !== null) {
            return [
                'kind' => 'refunded',
                'ref' => $reference,
                'gateway' => $gatewayId,
                'payment' => $captureId,
                'cents' => $captureCents,
                'currency' => $captureCurrency,
            ];
        }
        if ($status === 'COMPLETED' && $captureStatus === 'COMPLETED' && $captureCents !== null) {
            return [
                'kind' => 'paid',
                'ref' => $reference,
                'gateway' => $gatewayId,
                'payment' => $captureId,
                'cents' => $captureCents,
                'currency' => $captureCurrency,
            ];
        }

        return null;
    }

    /** Extract the PayPal Order ID referenced by a PayPal webhook event. */
    public static function extractWebhookOrderId(string $raw): string
    {
        try {
            $event = self::jsonNotification($raw);
        } catch (CheckoutError) {
            return '';
        }
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $orderId = match ((string) ($event['event_type'] ?? '')) {
            'CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED' => $resource['id'] ?? '',
            'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED' => $resource['supplementary_data']['related_ids']['order_id'] ?? '',
            default => '',
        };

        return is_string($orderId) ? trim($orderId) : '';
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
