<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Services\Bot\BotLocale;
use Illuminate\Http\Response;

final class CheckoutPage
{
    public static function render(
        string $title,
        string $content,
        ?string $formEndpoint = null,
        bool $allowPaytrFrame = false,
        int $status = 200,
        string $locale = BotLocale::DEFAULT,
        array $languages = [],
    ): Response {
        $host = $formEndpoint === null ? '' : (string) parse_url($formEndpoint, PHP_URL_HOST);
        $formOrigin = preg_match('/^[A-Za-z0-9.-]+$/D', $host) ? ' https://'.$host : '';
        $framePolicy = $allowPaytrFrame ? 'frame-src https://www.paytr.com; ' : '';

        $languageLabel = BotLocale::text($locale, 'language');

        return response()->view('bot.checkout', compact('title', 'content', 'locale', 'languages', 'languageLabel'), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => $formEndpoint === null ? 'no-referrer' : 'origin',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'{$formOrigin}; {$framePolicy}frame-ancestors 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
