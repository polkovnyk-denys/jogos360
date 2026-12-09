<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class WayForPayGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $domain = parse_url($urls['status'], PHP_URL_HOST);
        $at = time();
        $signature = hash_hmac('md5', implode(';', [$id, $domain, $ref, $at, $amount, $currency, $name, 1, $amount]), $secret);

        return ['id' => $ref, 'url' => 'https://secure.wayforpay.com/pay', 'fields' => [
            'merchantAccount' => $id, 'merchantDomainName' => $domain, 'merchantAuthType' => 'SimpleSignature',
            'merchantSignature' => $signature, 'orderReference' => $ref, 'orderDate' => $at,
            'amount' => $amount, 'currency' => $currency, 'productName[]' => $name, 'productCount[]' => '1',
            'productPrice[]' => $amount, 'serviceUrl' => $urls['hook'], 'returnUrl' => $urls['status'],
        ]];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $data = self::jsonNotification($raw);
        $parts = [];
        foreach (['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode'] as $field) {
            $parts[] = (string) ($data[$field] ?? '');
        }
        if ($parts[0] !== $id || ! hash_equals(hash_hmac('md5', implode(';', $parts), $secret), (string) ($data['merchantSignature'] ?? ''))) {
            self::invalid();
        }
        $ref = $parts[1];
        $time = time();
        $ack = self::acknowledgment(self::json([
            'orderReference' => $ref, 'status' => 'accept', 'time' => $time,
            'signature' => hash_hmac('md5', "{$ref};accept;{$time}", $secret),
        ]), 'application/json');

        return $ack + ($parts[6] === 'Approved' && $parts[7] === '1100'
            ? self::signal($ref, $ref, CheckoutService::cents($parts[2]), $parts[3], $ref) : []);
    }
}
