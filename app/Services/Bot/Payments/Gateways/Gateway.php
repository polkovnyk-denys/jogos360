<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use App\Services\Bot\Payments\CheckoutError;
use Closure;

abstract class Gateway
{
    abstract public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array;

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        throw new CheckoutError('Неизвестное платёжное уведомление.', 404);
    }

    protected static function basic(string $id, string $secret): string
    {
        return 'Authorization: Basic '.base64_encode($id.':'.$secret);
    }

    protected static function form(array $data): string
    {
        return http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }

    protected static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    protected static function invoice(array $data, string $id, string $url): array
    {
        $gateway = $data[$id] ?? null;
        $checkout = $data[$url] ?? null;

        return ['id' => is_scalar($gateway) ? (string) $gateway : '', 'url' => is_string($checkout) ? $checkout : ''];
    }

    protected static function invalid(): never
    {
        throw new CheckoutError('Платёжное уведомление не прошло проверку.', 403);
    }

    protected static function signal(string $gateway, ?string $reference, ?int $amount, string $currency, string $transaction): array
    {
        return ['gateway' => $gateway, 'ref' => $reference, 'cents' => $amount, 'currency' => $currency, 'transaction' => $transaction];
    }

    protected static function acknowledgment(string $body = '', string $type = 'text/plain'): array
    {
        return ['ack' => $body, 'type' => $type];
    }

    protected static function signatureMatches(string $signature, string $body, string $secret): bool
    {
        $timestamp = '';
        $hashes = [];
        foreach (explode(',', $signature) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $hashes[] = $value;
            }
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        foreach ($hashes as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    protected static function jsonNotification(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new CheckoutError('Некорректное платёжное уведомление.', 400);
        }

        return $decoded;
    }

    protected static function postFields(string $raw): array
    {
        parse_str($raw, $parameters);
        foreach ($parameters as $value) {
            if (! is_string($value)) {
                self::invalid();
            }
        }

        return $parameters;
    }

    protected static function standardWebhook(string $raw, array $server, string $secret, bool $legacyPolar): bool
    {
        $id = $server['HTTP_WEBHOOK_ID'] ?? '';
        $at = $server['HTTP_WEBHOOK_TIMESTAMP'] ?? '';
        $signature = $server['HTTP_WEBHOOK_SIGNATURE'] ?? '';
        if ($id === '' || ! ctype_digit($at) || abs(time() - (int) $at) > 300 || $signature === '') {
            return false;
        }
        $encodedKey = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $binaryKey = base64_decode($encodedKey, true);
        $keys = $binaryKey !== false && $binaryKey !== '' ? [$binaryKey] : [];
        if ($legacyPolar) {
            $keys[] = $secret;
        }
        foreach ($keys as $key) {
            $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$at}.{$raw}", $key, true));
            foreach (explode(' ', $signature) as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected static function checkoutReference(string ...$identifiers): string
    {
        $ref = '';
        foreach ($identifiers as $identifier) {
            if (preg_match('/^bot_([a-f0-9]{32})$/D', $identifier, $matches)) {
                if ($ref !== '' && $ref !== $matches[1]) {
                    return '';
                }
                $ref = $matches[1];
            }
        }

        return $ref;
    }
}
