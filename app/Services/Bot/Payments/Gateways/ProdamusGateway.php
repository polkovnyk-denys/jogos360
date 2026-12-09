<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class ProdamusGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $data = [
            'do' => 'pay', 'order_id' => $ref, 'currency' => strtolower($currency), 'payments_limit' => '1',
            'urlReturn' => $urls['cancel'], 'urlSuccess' => $urls['status'], 'installments_disabled' => '1',
            'products' => [['name' => $name, 'price' => $amount, 'quantity' => '1', 'type' => 'course']],
        ];
        $signature = self::payFormSignature($data, $secret);
        $product = $data['products'][0];
        unset($data['products']);
        foreach ($product as $key => $value) {
            $data['products[0]['.$key.']'] = $value;
        }

        return ['id' => $ref, 'url' => $id, 'fields' => $data + ['signature' => $signature]];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        parse_str($raw, $data);
        if (! hash_equals(self::payFormSignature($data, $secret), strtolower((string) ($server['HTTP_SIGN'] ?? '')))) {
            self::invalid();
        }
        foreach (['payment_status', 'order_num', 'sum', 'currency', 'order_id'] as $key) {
            if (! is_string($data[$key] ?? null)) {
                self::invalid();
            }
        }

        return $data['payment_status'] === 'success' && empty($data['demo_mode'])
            ? self::signal($data['order_num'], $data['order_num'], CheckoutService::cents($data['sum']),
                strtoupper($data['currency']), $data['order_id'])
            : [];
    }

    private static function payFormValues(array $data): array
    {
        ksort($data, SORT_REGULAR);
        foreach ($data as &$value) {
            $value = is_array($value) ? self::payFormValues($value) : (string) $value;
        }

        return $data;
    }

    private static function payFormSignature(array $data, string $secret): string
    {
        return hash_hmac('sha256', json_encode(self::payFormValues($data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $secret);
    }
}
