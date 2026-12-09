<?php

declare(strict_types=1);

namespace App\Services\Bot;

use Illuminate\Support\Facades\Lang;

final class BotLocale
{
    public const DEFAULT = 'ru';

    public const NAMES = [
        'uk' => '🇺🇦 Українська',
        'ru' => '🇷🇺 Русский',
        'en' => '🇬🇧 English',
        'es' => '🇪🇸 Español',
        'pl' => '🇵🇱 Polski',
        'km' => '🇰🇭 ភាសាខ្មែរ',
        'id' => '🇮🇩 Bahasa Indonesia',
        'ka' => '🇬🇪 ქართული',
        'el' => '🇬🇷 Ελληνικά',
        'tr' => '🇹🇷 Türkçe',
        'fr' => '🇫🇷 Français',
    ];

    public static function supports(mixed $locale): bool
    {
        return is_string($locale) && isset(self::NAMES[$locale]);
    }

    public static function resolve(mixed $locale): string
    {
        return self::supports($locale) ? $locale : self::DEFAULT;
    }

    public static function text(string $locale, string $key, array $replace = []): string
    {
        return Lang::get('bot.'.$key, $replace, $locale);
    }

    public static function adminText(string $locale, string $key, array $replace = []): string
    {
        return Lang::get('bot_admin.'.$key, $replace, $locale);
    }

    public static function duration(string $locale, int $days): string
    {
        return $days === 0
            ? self::text($locale, 'unlimited')
            : self::text($locale, 'days', ['days' => $days]);
    }
}
