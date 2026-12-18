<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait TelegramTraffic
{
    private function telegramStartLink(string $username, string $start): string
    {
        return $this->trackedTelegramLink($start) ?? "https://t.me/{$username}?start={$start}";
    }

    private function trackedTelegramLink(string $start = ''): ?string
    {
        if (! ($this->projectMeta['has_bot'] ?? false) || ! $this->checkout) {
            return null;
        }

        return $this->checkout->link('telegram', [
            'sig' => $this->telegramLinkSignature($start),
            ...($start !== '' ? ['start' => $start] : []),
        ]);
    }

    private function telegramLinkSignature(string $start): string
    {
        $target = "telegram:{$this->database->storeId}:{$this->projectMeta['bot_id']}:{$start}";

        return substr(hash_hmac('sha256', $target, (string) config('bot.project_key')), 0, 32);
    }

    private function redirectToTelegram(Request $request): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return response('', 405, ['Allow' => 'GET, HEAD']);
        }

        $username = $this->projectMeta['username'] ?? '';
        $start = $request->query('start', '');
        $signature = $request->query('sig');
        if (! ($this->projectMeta['has_bot'] ?? false) || ! preg_match('/^[A-Za-z0-9_]{4,32}$/D', $username)
            || ! is_string($start) || ! preg_match('/^[A-Za-z0-9_-]{0,64}$/D', $start)
            || ! is_string($signature) || ! hash_equals($this->telegramLinkSignature($start), $signature)) {
            return response('', 404);
        }

        if ($request->isMethod('GET') && ! $request->prefetch()
            && ! preg_match('/TelegramBot|facebookexternalhit|Twitterbot|WhatsApp|Slackbot|Discordbot|crawler|spider/i', (string) $request->userAgent())) {
            // Reserve non-negative IDs for Telegram updates so webhook retries are idempotent.
            $this->query(
                "INSERT INTO bot_telegram_events (store_id, id, event_type, created_at) VALUES ({{store}}, ?, 'click', ?)",
                [-random_int(1, PHP_INT_MAX), time()],
            );
        }

        $url = "https://t.me/{$username}".($start !== '' ? "?start={$start}" : '');

        return redirect()->away($url, 302, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function recordTelegramStart(int $updateId, int $user, int $timestamp): void
    {
        $this->query(
            "INSERT OR IGNORE INTO bot_telegram_events (store_id, id, user_id, event_type, created_at)
             VALUES ({{store}}, ?, ?, 'start', ?)",
            [$updateId, $user, $timestamp],
        );
    }
}
