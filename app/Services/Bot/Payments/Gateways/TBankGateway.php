<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class TBankGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $jsonHeader = 'Content-Type: application/json';
        $fields = [
            'TerminalKey' => $id, 'Amount' => $order['cents'], 'OrderId' => $ref, 'Description' => $name,
            'PayType' => 'O', 'NotificationURL' => $urls['hook'], 'SuccessURL' => $urls['status'], 'FailURL' => $urls['cancel'],
        ];
        $fields['Token'] = self::tbankToken($fields, $secret);
        $reply = $request('https://securepay.tinkoff.ru/v2/Init', [$jsonHeader], self::json($fields));

        return self::invoice(($reply['Success'] ?? false) === true ? $reply : [], 'PaymentId', 'PaymentURL');
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $data = self::jsonNotification($raw);
        if (($data['TerminalKey'] ?? '') !== $id || ! hash_equals(self::tbankToken($data, $secret), (string) ($data['Token'] ?? ''))) {
            self::invalid();
        }
        $signal = ($data['Status'] ?? '') === 'CONFIRMED' && ($data['Success'] ?? false) === true
            && preg_match('/^[0-9]+$/D', (string) ($data['Amount'] ?? ''))
            ? self::signal((string) ($data['PaymentId'] ?? ''), (string) ($data['OrderId'] ?? ''), (int) $data['Amount'],
                'RUB', (string) ($data['PaymentId'] ?? ''))
            : [];

        return self::acknowledgment('OK') + $signal;
    }

    private static function tbankToken(array $data, string $secret): string
    {
        unset($data['Token']);
        $data = array_filter($data, 'is_scalar');
        $data['Password'] = $secret;
        ksort($data, SORT_STRING);
        $values = array_map(static fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, $data);

        return hash('sha256', implode('', $values));
    }
}
