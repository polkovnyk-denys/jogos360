<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class TochkaGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $reply = $request('https://enter.tochka.com/uapi/acquiring/v1.0/payments', [
            'Authorization: Bearer '.$keys['access'], 'customerCode: '.$id, $jsonHeader,
        ], self::json(['Data' => [
            'customerCode' => $id, 'merchantId' => $secret, 'amount' => $order['cents'] / 100,
            'purpose' => mb_substr($name, 0, 140), 'redirectUrl' => $urls['status'], 'failRedirectUrl' => $urls['cancel'],
            'paymentMode' => $keys['paymentModes'] ?? ['card', 'sbp'], 'paymentLinkId' => $ref, 'ttl' => 1440,
        ]]));

        return self::invoice($reply['Data'] ?? [], 'operationId', 'paymentLink');
    }

    public static function status(array $keys, array $order, Closure $request): array
    {
        $operation = $order['gateway_id'];
        $reply = $request('https://enter.tochka.com/uapi/acquiring/v1.0/payments/'.rawurlencode($operation), [
            'Authorization: Bearer '.$keys['access'], 'customerCode: '.$keys['apiKey'],
        ], '', 'GET');
        $data = $reply['Data']['Operation'][0] ?? $reply['Data'] ?? [];

        return ($data['status'] ?? '') === 'APPROVED' && ($data['operationId'] ?? '') === $operation
            && (string) ($data['merchantId'] ?? $keys['secret']) === $keys['secret']
            ? self::signal($operation, (string) ($data['paymentLinkId'] ?? ''),
                CheckoutService::cents((string) ($data['amount'] ?? '')), 'RUB', $operation)
            : [];
    }
}
