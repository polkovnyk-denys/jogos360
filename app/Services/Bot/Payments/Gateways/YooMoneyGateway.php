<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class YooMoneyGateway extends Gateway
{
    /** @var list<string> Supported YooMoney currencies. */
    public const CURRENCIES = ['RUB'];

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $id = $keys['apiKey'];

        return ['id' => $ref, 'url' => 'https://yoomoney.ru/quickpay/confirm', 'fields' => [
            'receiver' => $id, 'quickpay-form' => 'button', 'paymentType' => 'AC', 'sum' => $amount,
            'label' => $ref, 'successURL' => $urls['status'],
        ]];
    }

    /** Build a direct YooMoney QuickPay URL for in-bot tariff checkout. */
    public static function createPaymentUrl(array $keys, array $order, string $returnUrl): array
    {
        $ref = (string) ($order['reference'] ?? '');
        $id = (string) ($keys['apiKey'] ?? '');
        if ($ref === '' || $id === '') {
            return ['id' => '', 'url' => ''];
        }
        $query = http_build_query([
            'receiver' => $id,
            'quickpay-form' => 'button',
            'paymentType' => 'AC',
            'sum' => CheckoutService::textAmount((int) $order['cents']),
            'label' => $ref,
            'successURL' => $returnUrl,
        ], '', '&', PHP_QUERY_RFC3986);

        return ['id' => $ref, 'url' => 'https://yoomoney.ru/quickpay/confirm?'.$query];
    }

    /** Verify a YooMoney HTTP notification (standard sha1_hash or HMAC-SHA256 sign). */
    public static function verifyCallback(array $keys, string $raw): array
    {
        $secret = (string) ($keys['secret'] ?? '');
        $data = self::postFields($raw);
        $sha1 = (string) ($data['sha1_hash'] ?? '');
        if ($sha1 !== '') {
            $expected = sha1(implode('&', [
                (string) ($data['notification_type'] ?? ''),
                (string) ($data['operation_id'] ?? ''),
                (string) ($data['amount'] ?? ''),
                (string) ($data['currency'] ?? ''),
                (string) ($data['datetime'] ?? ''),
                (string) ($data['sender'] ?? ''),
                (string) ($data['codepro'] ?? ''),
                $secret,
                (string) ($data['label'] ?? ''),
            ]));
            if (! hash_equals($expected, strtolower($sha1))) {
                self::invalid();
            }

            return $data;
        }
        $signed = (string) ($data['sign'] ?? '');
        $copy = $data;
        unset($copy['sign']);
        ksort($copy, SORT_STRING);
        if ($signed === '' || ! hash_equals(hash_hmac('sha256', self::form($copy), $secret), $signed)) {
            self::invalid();
        }

        return $data;
    }

    /** Normalize a verified YooMoney notification into an in-bot order signal. */
    public static function event(array $data): array
    {
        if (($data['currency'] ?? '') !== '643'
            || ($data['codepro'] ?? '') !== 'false'
            || ($data['unaccepted'] ?? '') !== 'false'
            || ! in_array($data['notification_type'] ?? '', ['p2p-incoming', 'card-incoming'], true)) {
            return [];
        }
        $ref = (string) ($data['label'] ?? '');
        $cents = CheckoutService::cents((string) ($data['withdraw_amount'] ?? $data['amount'] ?? ''));
        if ($ref === '' || $cents === null) {
            return [];
        }

        return [
            'kind' => 'paid',
            'ref' => $ref,
            'gateway' => $ref,
            'payment' => (string) ($data['operation_id'] ?? $ref),
            'cents' => $cents,
            'currency' => 'RUB',
        ];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $data = self::verifyCallback($keys, $raw);
        $signal = self::event($data);

        return $signal !== []
            ? self::signal($signal['gateway'], $signal['ref'], $signal['cents'], $signal['currency'], $signal['payment'])
            : [];
    }
}
