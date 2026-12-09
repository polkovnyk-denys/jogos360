<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use App\Services\Bot\Payments\CheckoutService;
use Closure;

final class ModulbankGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = CheckoutService::textAmount($order['cents']);
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $fields = [
            'merchant' => $id, 'amount' => $amount, 'order_id' => $ref, 'description' => $name,
            'success_url' => $urls['status'], 'callback_url' => $urls['hook'], 'unix_timestamp' => time(),
            'salt' => bin2hex(random_bytes(8)),
        ];
        if (strlen($fields['success_url']) > 128 || strlen($fields['callback_url']) > 128) {
            throw new CheckoutError('Для Модульбанка нужен более короткий адрес веб-кассы.', 503);
        }
        $fields['signature'] = self::modulSignature($fields, $secret);

        return ['id' => $ref, 'url' => 'https://pay.modulbank.ru/pay', 'fields' => $fields];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = str_starts_with(ltrim($raw), '{') ? self::jsonNotification($raw) : self::postFields($raw);
        if (! hash_equals(self::modulSignature($data, $secret), (string) ($data['signature'] ?? ''))) {
            self::invalid();
        }
        $ref = (string) ($data['order_id'] ?? '');

        return ($data['state'] ?? '') === 'COMPLETE' && (string) ($data['testing'] ?? '1') === '0'
            ? self::signal($ref, $ref, CheckoutService::cents((string) ($data['amount'] ?? '')),
                (string) ($data['currency'] ?? ''), (string) ($data['transaction_id'] ?? '')) : [];
    }

    private static function modulSignature(array $fields, string $secret): string
    {
        unset($fields['signature']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_scalar($value)) {
                self::invalid();
            }
            $pairs[] = strtolower($key).'='.base64_encode((string) $value);
        }

        return sha1($secret.sha1($secret.implode('&', $pairs)));
    }
}
