<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class CloudPaymentsGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $currency = $order['currency'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $reply = $request('https://api.cloudpayments.ru/orders/create', [
            self::basic($id, $secret), $jsonHeader, 'X-Request-ID: '.$ref,
        ], self::json([
            'Amount' => $order['cents'] / 100, 'Currency' => $currency, 'Description' => $name,
            'RequireConfirmation' => false, 'SendEmail' => false, 'InvoiceId' => $ref,
            'SuccessRedirectUrl' => $urls['status'], 'FailRedirectUrl' => $urls['cancel'],
        ]));

        return self::invoice(($reply['Success'] ?? false) === true
            ? ['ref' => $ref, 'url' => $reply['Model']['Url'] ?? null] : [], 'ref', 'url');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        if (! hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $server['HTTP_CONTENT_HMAC'] ?? '')) {
            self::invalid();
        }
        $data = self::postFields($raw);
        $ref = $data['InvoiceId'] ?? '';

        return self::acknowledgment('{"code":0}', 'application/json')
            + (($data['OperationType'] ?? '') === 'Payment' && ($data['Status'] ?? '') === 'Completed'
                && ($data['TestMode'] ?? '') === '0'
            ? self::signal($ref, $ref, CheckoutService::cents($data['Amount'] ?? ''), $data['Currency'] ?? '', $data['TransactionId'] ?? '') : []);
    }
}
