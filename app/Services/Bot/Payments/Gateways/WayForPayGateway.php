<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class WayForPayGateway extends Gateway
{
    /** @var list<string> Currencies supported by WayForPay invoices. */
    public const CURRENCIES = ['UAH', 'USD', 'EUR'];

    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $domain = (string) ($keys['domain'] ?? parse_url($urls['status'], PHP_URL_HOST) ?: '');
        $at = time();
        $signature = self::sign([$id, $domain, $ref, $at, $amount, $currency, $name, 1, $amount], $secret);

        return ['id' => $ref, 'url' => 'https://secure.wayforpay.com/pay', 'fields' => [
            'merchantAccount' => $id, 'merchantDomainName' => $domain, 'merchantAuthType' => 'SimpleSignature',
            'merchantSignature' => $signature, 'orderReference' => $ref, 'orderDate' => $at,
            'amount' => $amount, 'currency' => $currency, 'productName[]' => $name, 'productCount[]' => '1',
            'productPrice[]' => $amount, 'serviceUrl' => $urls['hook'], 'returnUrl' => $urls['status'],
        ]];
    }

    /** Create an asynchronous WayForPay invoice via API and return its direct payment URL. */
    public static function createInvoice(
        array $keys,
        array $order,
        Closure $request,
        string $serviceUrl = '',
        string $returnUrl = '',
        string $locale = 'RU',
    ): array {
        $ref = (string) $order['reference'];
        $amount = CheckoutService::textAmount((int) $order['cents']);
        $currency = strtoupper((string) $order['currency']);
        $name = mb_substr((string) $order['title'], 0, 128);
        $id = (string) $keys['apiKey'];
        $domain = (string) ($keys['domain'] ?? '');
        $secret = (string) $keys['secret'];
        $at = time();
        $payload = [
            'transactionType' => 'CREATE_INVOICE',
            'apiVersion' => 1,
            'merchantAccount' => $id,
            'merchantDomainName' => $domain,
            'orderReference' => $ref,
            'orderDate' => $at,
            'amount' => $amount,
            'currency' => $currency,
            'productName' => [$name],
            'productCount' => [1],
            'productPrice' => [$amount],
            'language' => in_array(strtoupper($locale), ['RU', 'UA', 'UK', 'EN'], true)
                ? (strtoupper($locale) === 'UK' ? 'UA' : strtoupper($locale))
                : 'EN',
            'merchantSignature' => self::sign([$id, $domain, $ref, $at, $amount, $currency, $name, 1, $amount], $secret),
        ];
        if ($serviceUrl !== '') {
            $payload['serviceUrl'] = $serviceUrl;
        }
        if ($returnUrl !== '') {
            $payload['returnUrl'] = $returnUrl;
        }

        $response = $request(
            'https://api.wayforpay.com/api',
            ['Content-Type: application/json'],
            self::json($payload),
        );
        $url = is_string($response['invoiceUrl'] ?? null) ? $response['invoiceUrl'] : '';

        return ['id' => $url !== '' ? $ref : '', 'url' => $url];
    }

    /** Poll WayForPay transaction status and verify response signature. */
    public static function invoiceStatus(array $keys, string $reference, Closure $request): ?array
    {
        $id = (string) $keys['apiKey'];
        $secret = (string) $keys['secret'];
        $response = $request(
            'https://api.wayforpay.com/api',
            ['Content-Type: application/json'],
            self::json([
                'transactionType' => 'CHECK_STATUS',
                'apiVersion' => 1,
                'merchantAccount' => $id,
                'orderReference' => $reference,
                'merchantSignature' => self::sign([$id, $reference], $secret),
            ]),
        );
        if ($response === [] || ! self::hasValidResponseSignature($response, $keys)) {
            return null;
        }
        $signal = self::event($response);

        return $signal !== [] ? $signal : null;
    }

    /** Verify a WayForPay JSON webhook payload and build the required signed accept acknowledgment. */
    public static function verifyServiceCallback(string $raw, array $keys): array
    {
        $data = self::jsonNotification($raw);
        if (! self::hasValidResponseSignature($data, $keys)) {
            self::invalid();
        }
        $ref = (string) ($data['orderReference'] ?? '');
        $time = time();
        $ack = self::acknowledgment(self::json([
            'orderReference' => $ref,
            'status' => 'accept',
            'time' => $time,
            'signature' => self::sign([$ref, 'accept', $time], (string) $keys['secret']),
        ]), 'application/json');

        return ['event' => $data] + $ack;
    }

    public static function event(array $data): array
    {
        $ref = (string) ($data['orderReference'] ?? '');
        $status = (string) ($data['transactionStatus'] ?? '');
        $reasonCode = (string) ($data['reasonCode'] ?? '');
        if ($ref === '' || $status === '') {
            return [];
        }
        if ($status === 'Expired') {
            return ['kind' => 'expired', 'ref' => $ref];
        }
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        $cents = CheckoutService::cents((string) ($data['amount'] ?? ''));
        if ($cents === null || $currency === '') {
            return [];
        }
        if ($status === 'Approved' && $reasonCode === '1100') {
            $auth = trim((string) ($data['authCode'] ?? ''));

            return [
                'kind' => 'paid',
                'ref' => $ref,
                'gateway' => $ref,
                'payment' => $auth !== '' ? $auth : $ref,
                'cents' => $cents,
                'currency' => $currency,
            ];
        }
        if (in_array($status, ['Refunded', 'Voided', 'Refunded/Voided'], true)) {
            return [
                'kind' => 'refunded',
                'ref' => $ref,
                'cents' => $cents,
                'currency' => $currency,
                'payment' => '',
            ];
        }

        return [];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $verified = self::verifyServiceCallback($raw, $keys);
        $data = $verified['event'];
        $ack = ['ack' => $verified['ack'], 'type' => $verified['type']];
        $signal = self::event($data);
        if (($signal['kind'] ?? '') === 'paid') {
            return $ack + self::signal($signal['ref'], $signal['ref'], $signal['cents'], $signal['currency'], $signal['ref']);
        }

        return $ack;
    }

    private static function hasValidResponseSignature(array $data, array $keys): bool
    {
        $parts = [];
        foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $field) {
            $parts[] = (string) ($data[$field] ?? '');
        }

        return $parts[0] === (string) ($keys['apiKey'] ?? '')
            && hash_equals(self::sign($parts, (string) ($keys['secret'] ?? '')), (string) ($data['merchantSignature'] ?? ''));
    }

    /** @param list<int|string> $parts */
    private static function sign(array $parts, string $secret): string
    {
        return hash_hmac('md5', implode(';', $parts), $secret);
    }
}
