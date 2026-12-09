<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class PayTRGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $formHeader = 'Content-Type: application/x-www-form-urlencoded';
        $ip = filter_var($buyer['ip'] ?? '', FILTER_VALIDATE_IP);
        if ($ip === false) {
            throw new CheckoutError('PayTR не получил IP-адрес покупателя.', 400);
        }
        $basket = base64_encode(self::json([[$name, $amount, 1]]));
        $total = $order['cents'];
        $signature = $id.$ip.$ref.$buyer['email'].$total.$basket.'10TL0'.$keys['extra1'];
        $reply = $request('https://www.paytr.com/odeme/api/get-token', [$formHeader], self::form([
            'merchant_id' => $id, 'user_ip' => $ip, 'merchant_oid' => $ref, 'email' => $buyer['email'],
            'payment_amount' => $total, 'paytr_token' => base64_encode(hash_hmac('sha256', $signature, $secret, true)),
            'user_basket' => $basket, 'no_installment' => 1, 'max_installment' => 0, 'currency' => 'TL',
            'test_mode' => 0, 'debug_on' => 0, 'user_name' => $buyer['name'].' '.$buyer['surname'],
            'user_address' => $buyer['address'], 'user_phone' => $buyer['phone'], 'merchant_ok_url' => $urls['status'],
            'merchant_fail_url' => $urls['cancel'], 'timeout_limit' => 30,
        ]));
        $token = ($reply['status'] ?? '') === 'success' ? ($reply['token'] ?? '') : '';

        return ['id' => $ref, 'url' => is_string($token) && $token !== '' ? 'https://www.paytr.com/odeme/guvenli/'.rawurlencode($token) : '',
            'embed' => true];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = self::postFields($raw);
        $ref = $data['merchant_oid'] ?? '';
        $total = $data['total_amount'] ?? '';
        $status = $data['status'] ?? '';
        $mac = base64_encode(hash_hmac('sha256', $ref.$keys['extra1'].$status.$total, $secret, true));
        if (! hash_equals($mac, $data['hash'] ?? '')) {
            self::invalid();
        }
        $result = $status === 'success' && ($data['test_mode'] ?? '0') === '0' && ctype_digit($total)
            ? self::signal($ref, $ref, (int) $total, 'TRY', $ref) : [];

        return self::acknowledgment('OK') + $result;
    }
}
