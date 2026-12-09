<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class IyzicoGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $currency = $order['currency'];
        $name = $order['title'];
        $local = [
            'address' => $buyer['address'], 'city' => $buyer['city'], 'country' => $buyer['country'],
            'contactName' => $buyer['name'].' '.$buyer['surname'],
        ];
        $reply = self::iyzico($keys, '/payment/iyzipos/checkoutform/initialize/auth/ecom', [
            'locale' => 'en', 'conversationId' => $ref, 'basketId' => $ref, 'currency' => $currency,
            'price' => $order['cents'] / 100, 'paidPrice' => $order['cents'] / 100, 'paymentGroup' => 'PRODUCT',
            'callbackUrl' => $urls['hook'].'&code='.$urls['code'], 'enabledInstallments' => [1],
            'buyer' => [
                'id' => $ref, 'name' => $buyer['name'], 'surname' => $buyer['surname'], 'email' => $buyer['email'],
                'identityNumber' => $buyer['identity'], 'gsmNumber' => $buyer['phone'],
                'registrationAddress' => $buyer['address'], 'city' => $buyer['city'], 'country' => $buyer['country'],
            ],
            'billingAddress' => $local,
            'basketItems' => [['id' => (string) $order['id'], 'name' => $name, 'category1' => 'Education',
                'itemType' => 'VIRTUAL', 'price' => $order['cents'] / 100]],
        ], $request);

        return self::invoice(($reply['status'] ?? '') === 'success' ? $reply : [], 'token', 'paymentPageUrl');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $data = self::postFields($raw);
        $token = $data['token'] ?? '';
        $order = $token !== '' ? $find($token) : null;
        if (! $order || $order['state'] !== 'pending') {
            return [];
        }
        $reply = self::iyzico($keys, '/payment/iyzipos/checkoutform/auth/ecom/detail', [
            'token' => $token, 'conversationId' => $order['reference'], 'locale' => 'en',
        ], $request);

        return ($reply['token'] ?? $token) === $token && ($reply['basketId'] ?? '') === $order['reference']
            && ($reply['status'] ?? '') === 'success' && ($reply['paymentStatus'] ?? '') === 'SUCCESS'
            && (string) ($reply['fraudStatus'] ?? '') === '1'
            ? self::signal($token, $order['reference'], CheckoutService::cents((string) ($reply['paidPrice'] ?? '')),
                (string) ($reply['currency'] ?? ''), (string) ($reply['paymentId'] ?? '')) : [];
    }

    private static function iyzico(array $keys, string $path, array $params, Closure $request): array
    {
        $nonce = bin2hex(random_bytes(12));
        $body = self::json($params);
        $mac = hash_hmac('sha256', $nonce.$path.$body, $keys['secret']);
        $auth = base64_encode("apiKey:{$keys['apiKey']}&randomKey:{$nonce}&signature:{$mac}");

        return $request('https://api.iyzipay.com'.$path,
            ['Authorization: IYZWSv2 '.$auth, 'Content-Type: application/json', 'x-iyzi-rnd: '.$nonce], $body);
    }
}
