<?php

declare(strict_types=1);

namespace App\Services\Goodman;

use RuntimeException;

final class GoodmanConfig
{
    public const UPDATES = ['message', 'callback_query', 'pre_checkout_query', 'chat_join_request'];

    public const DAY = 86400;

    public const PAGE = 8;

    public static function value(string $name): string
    {
        return trim((string) config('goodman.'.strtolower($name)));
    }

    public static function https(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null;
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) (config('goodman.webhook_url') ?: config('app.url').'/api/goodman/telegram'), '/');
    }

    public static function checkout(string $store, bool $active = true): ?array
    {
        $baseUrl = (string) (config('goodman.checkout_url') ?: config('app.url').'/api/goodman/checkout');
        $key = (string) config('goodman.project_key');
        if (! self::https($baseUrl) || strpbrk($baseUrl, '?#') !== false
            || ! function_exists('sodium_crypto_secretbox') || ! preg_match('/^[a-f0-9]{64}$/iD', $key)) {
            return null;
        }

        return compact('baseUrl', 'store', 'key', 'active');
    }

    public static function webhookSecret(): string
    {
        $secret = (string) config('goodman.webhook_secret');
        if (! preg_match('/^[A-Za-z0-9_-]{16,256}$/D', $secret)) {
            throw new RuntimeException('Настройте WEBHOOK_SECRET.');
        }

        return $secret;
    }
}
