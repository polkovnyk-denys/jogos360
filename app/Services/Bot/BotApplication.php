<?php

declare(strict_types=1);

namespace App\Services\Bot;

use App\Services\Bot\Handlers\CourseBot;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\Platform\ProjectsManager;
use App\Services\Bot\Telegram\TelegramApi;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class BotApplication
{
    private readonly string $token;

    private readonly array $admins;

    private readonly DateTimeZone $timezone;

    public function __construct()
    {
        $this->token = (string) config('bot.bot_token');
        $adminIds = trim((string) config('bot.admins'));
        if ($adminIds !== '' && ! preg_match('/^[1-9][0-9]{0,17}(?:\s*,\s*[1-9][0-9]{0,17})*$/D', $adminIds)) {
            throw new RuntimeException('Настройте ADMIN_IDS.');
        }
        $this->admins = $adminIds === '' ? [] : array_map('intval', explode(',', $adminIds));
        $this->timezone = new DateTimeZone((string) config('bot.timezone'));
    }

    public function telegram(): TelegramApi
    {
        if (! preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $this->token)) {
            throw new RuntimeException('Настройте BOT_TOKEN.');
        }

        return new TelegramApi($this->token);
    }

    public function projects(): ProjectsManager
    {
        return new ProjectsManager(
            StoreDatabase::platform(), $this->telegram(), $this->token, $this->admins,
            BotConfig::webhookUrl(), (string) config('bot.project_key'), $this->timezone,
            supportHandler: fn (array $update) => $this->mainBot()->update($update),
        );
    }

    public function mainBot(): CourseBot
    {
        $api = $this->telegram();

        return new CourseBot(
            StoreDatabase::store(0), $api(...), $this->admins, ltrim((string) config('bot.support'), '@'),
            (string) config('bot.terms_url'), $this->timezone, allowProjects: true,
            checkoutConfig: BotConfig::checkout('main'),
            sellerOnboarding: fn (int $user, string $locale) => $this->projects()->startSellerSession($user, $locale),
            joinRequestResolver: function (array $request): void {
                $chat = $request['chat']['id'] ?? null;
                $invite = $request['invite_link']['invite_link'] ?? '';
                if (! is_int($chat) || $invite === '') {
                    return;
                }
                $project = StoreDatabase::platform()->query(
                    'SELECT p.* FROM bot_managed_chats c
                     JOIN bot_projects p ON p.id = c.store_id
                     WHERE c.store_id > 0 AND c.chat_id = ? AND c.invite = ? AND p.enabled = 1
                     ORDER BY c.store_id DESC LIMIT 1',
                    [$chat, $invite],
                )->fetch();
                if ($project) {
                    $this->projects()->bot($project)->handleCommunityJoinRequest($request);
                }
            },
        );
    }

    public function update(array $update, ?array $project = null): bool
    {
        $id = $project['id'] ?? 0;
        $lock = Cache::lock('bot:telegram:'.$id, 120);
        if (! $lock->get()) {
            return false;
        }

        try {
            $projects = $this->projects();
            if ($project !== null) {
                $projects->bot($project)->update($update);
            } elseif (! $projects->dispatch($update)) {
                $this->mainBot()->update($update);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    public function tick(): void
    {
        try {
            $this->mainBot()->tick();
        } finally {
            $this->projects()->tick();
        }
    }
}
