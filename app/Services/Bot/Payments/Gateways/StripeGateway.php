<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class StripeGateway extends Gateway
{
    /** @var list<string> Supported Stripe 2-decimal currencies aligned with tariff currency catalog. */
    public const CURRENCIES = [
        'USD', 'EUR', 'GBP', 'PLN', 'UAH', 'CAD', 'CHF', 'CZK', 'RON', 'TRY',
        'BRL', 'GEL', 'KZT', 'UZS', 'MDL', 'AZN', 'AMD', 'THB', 'IDR',
    ];

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $currency = strtolower((string) ($order['currency'] ?? 'usd'));
        $gateway = $request('https://api.stripe.com/v1/checkout/sessions', [
            'Authorization: Bearer '.$keys['apiKey'],
            'Content-Type: application/x-www-form-urlencoded',
            'Idempotency-Key: bot-'.$order['reference'],
        ], http_build_query([
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => [['quantity' => 1, 'price_data' => [
                'currency' => $currency, 'unit_amount' => $order['cents'],
                'product_data' => ['name' => $order['title']],
            ]]],
            'metadata' => ['bot_order' => $order['reference']],
            'payment_intent_data' => ['metadata' => ['bot_order' => $order['reference']]],
            'success_url' => $urls['status'],
            'cancel_url' => $urls['cancel'],
        ], '', '&', PHP_QUERY_RFC3986));
        $gatewayId = is_string($gateway['id'] ?? null) ? $gateway['id'] : '';
        $payUrl = $gateway['url'] ?? '';

        return ['id' => $gatewayId, 'url' => $payUrl];
    }

    public static function sessionStatus(string $apiKey, string $sessionId, Closure $request): ?array
    {
        $session = $request('https://api.stripe.com/v1/checkout/sessions/'.rawurlencode($sessionId), [
            'Authorization: Bearer '.$apiKey,
        ], '', 'GET');
        if (! is_array($session) || ($session['livemode'] ?? false) !== true) {
            return null;
        }
        $reference = $session['metadata']['bot_order'] ?? null;
        if (! is_string($reference) || $reference === '' || ! is_string($session['id'] ?? null)) {
            return null;
        }
        if (($session['status'] ?? '') === 'expired') {
            return ['kind' => 'expired', 'ref' => $reference, 'gateway' => $session['id']];
        }
        $signal = self::paidSessionSignal($session, $reference);

        return $signal !== [] ? $signal : null;
    }

    public static function verify(string $raw, string $signature, array $keys): array
    {
        if (! self::signatureMatches($signature, $raw, $keys['secret'])) {
            self::invalid();
        }

        return self::jsonNotification($raw);
    }

    public static function event(array $event): array
    {
        $object = $event['data']['object'] ?? [];
        $reference = $object['metadata']['bot_order'] ?? null;
        if (($event['livemode'] ?? false) !== true || ! is_string($reference) || $reference === '') {
            return [];
        }
        $type = $event['type'] ?? '';
        if ($type === 'checkout.session.expired' && is_string($object['id'] ?? null)) {
            return ['kind' => 'expired', 'ref' => $reference, 'gateway' => $object['id']];
        }
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        if ($currency === '') {
            return [];
        }
        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return self::paidSessionSignal($object, $reference);
        }
        if ($type === 'charge.refunded' && ($object['refunded'] ?? false) === true
            && is_int($object['amount_refunded'] ?? null) && is_string($object['payment_intent'] ?? null)) {
            return [
                'kind' => 'refunded',
                'ref' => $reference,
                'cents' => $object['amount_refunded'],
                'currency' => $currency,
                'payment' => $object['payment_intent'],
            ];
        }

        return [];
    }

    private static function paidSessionSignal(array $object, string $reference): array
    {
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        if ($currency === ''
            || ($object['payment_status'] ?? '') !== 'paid'
            || ($object['mode'] ?? '') !== 'payment'
            || ! is_string($object['id'] ?? null)
            || ! is_string($object['payment_intent'] ?? null)
            || ! is_int($object['amount_total'] ?? null)) {
            return [];
        }

        return [
            'kind' => 'paid',
            'ref' => $reference,
            'gateway' => $object['id'],
            'payment' => $object['payment_intent'],
            'cents' => $object['amount_total'],
            'currency' => $currency,
        ];
    }
}
