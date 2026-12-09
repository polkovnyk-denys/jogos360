<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class YooMoneyGateway extends Gateway
{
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

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = self::postFields($raw);
        $signed = $data['sign'] ?? '';
        unset($data['sign']);
        ksort($data, SORT_STRING);
        if (! hash_equals(hash_hmac('sha256', self::form($data), $secret), $signed)) {
            self::invalid();
        }

        return ($data['currency'] ?? '') === '643' && ($data['codepro'] ?? '') === 'false'
            && ($data['unaccepted'] ?? '') === 'false'
            && in_array($data['notification_type'] ?? '', ['p2p-incoming', 'card-incoming'], true)
            ? self::signal($data['label'] ?? '', $data['label'] ?? '', CheckoutService::cents($data['withdraw_amount'] ?? ''),
                'RUB', $data['operation_id'] ?? '')
            : [];
    }
}
