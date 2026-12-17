<?php

declare(strict_types=1);

namespace App\Services\Bot;

use RuntimeException;

final class BotConfig
{
    public const UPDATES = ['message', 'channel_post', 'callback_query', 'pre_checkout_query', 'chat_join_request'];

    public const DAY = 86400;

    public const PAGE = 8;

    public static function value(string $name): string
    {
        return trim((string) config('bot.'.strtolower($name)));
    }

    public static function https(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null;
    }

    public static function webhookUrl(): string
    {
        return rtrim((string) (config('bot.webhook_url') ?: rtrim((string) config('app.url'), '/').'/api/bot/telegram'), '/');
    }

    public static function checkout(string $store, bool $active = true): ?array
    {
        $baseUrl = rtrim((string) (config('bot.checkout_url') ?: rtrim((string) config('app.url'), '/').'/api/bot/checkout'), '/');
        $key = (string) config('bot.project_key');
        if (! self::https($baseUrl) || strpbrk($baseUrl, '?#') !== false
            || ! function_exists('sodium_crypto_secretbox') || ! preg_match('/^[a-f0-9]{64}$/iD', $key)) {
            return null;
        }

        return compact('baseUrl', 'store', 'key', 'active');
    }

    public static function webhookSecret(): string
    {
        $secret = (string) config('bot.webhook_secret');
        if (! preg_match('/^[A-Za-z0-9_-]{16,256}$/D', $secret)) {
            throw new RuntimeException('Настройте WEBHOOK_SECRET.');
        }

        return $secret;
    }
}
