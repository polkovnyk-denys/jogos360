<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class WebPayGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $seed = bin2hex(random_bytes(12));

        return ['id' => $ref, 'url' => 'https://payment.webpay.by/', 'fields' => [
            'wsb_version' => '2', 'wsb_storeid' => $id, 'wsb_order_num' => $ref, 'wsb_test' => '0',
            'wsb_currency_id' => $currency, 'wsb_seed' => $seed, 'wsb_return_url' => $urls['status'],
            'wsb_cancel_return_url' => $urls['cancel'], 'wsb_notify_url' => $urls['hook'],
            'wsb_invoice_item_name[0]' => $name, 'wsb_invoice_item_quantity[0]' => '1',
            'wsb_invoice_item_price[0]' => $amount, 'wsb_total' => $amount,
            'wsb_signature' => sha1($seed.$id.$ref.'0'.$currency.$amount.$secret),
        ]];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = self::postFields($raw);
        $signedFields = ['batch_timestamp', 'currency_id', 'amount', 'payment_method', 'order_id',
            'site_order_id', 'transaction_id', 'payment_type', 'rrn'];
        $signed = '';
        foreach ($signedFields as $key) {
            if (! isset($data[$key])) {
                self::invalid();
            }
            $signed .= $data[$key];
        }
        if (! hash_equals(md5($signed.($data['card'] ?? '').$secret), strtolower($data['wsb_signature'] ?? ''))) {
            self::invalid();
        }

        return in_array($data['payment_type'], ['1', '4'], true)
            ? self::signal($data['site_order_id'], $data['site_order_id'], CheckoutService::cents($data['amount']),
                $data['currency_id'], $data['transaction_id'])
            : [];
    }
}
