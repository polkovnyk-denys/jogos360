<?php

declare(strict_types=1);

namespace App\Services\Goodman;

use App\Services\Goodman\Bot\GoodmanBot;
use App\Services\Goodman\Persistence\GoodmanDatabase;
use App\Services\Goodman\Platform\GoodmanProjects;
use App\Services\Goodman\Telegram\TelegramApi;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class GoodmanApplication
{
    private readonly string $token;

    private readonly array $admins;

    private readonly DateTimeZone $timezone;

    public function __construct()
    {
        $this->token = (string) config('goodman.bot_token');
        $adminIds = trim((string) config('goodman.admins'));
        if ($adminIds !== '' && ! preg_match('/^[1-9][0-9]{0,17}(?:\s*,\s*[1-9][0-9]{0,17})*$/D', $adminIds)) {
            throw new RuntimeException('Настройте ADMIN_IDS.');
        }
        $this->admins = $adminIds === '' ? [] : array_map('intval', explode(',', $adminIds));
        $this->timezone = new DateTimeZone((string) config('goodman.timezone'));
    }

    public function telegram(): TelegramApi
    {
        if (! preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $this->token)) {
            throw new RuntimeException('Настройте BOT_TOKEN.');
        }

        return new TelegramApi($this->token);
    }

    public function projects(): GoodmanProjects
    {
        return new GoodmanProjects(
            GoodmanDatabase::platform(), $this->telegram(), $this->token, $this->admins,
            GoodmanConfig::webhookUrl(), (string) config('goodman.project_key'), $this->timezone,
            supportHandler: fn (array $update) => $this->mainBot()->update($update),
        );
    }

    public function mainBot(): GoodmanBot
    {
        $api = $this->telegram();

        return new GoodmanBot(
            GoodmanDatabase::store(0), $api(...), $this->admins, ltrim((string) config('goodman.support'), '@'),
            (string) config('goodman.terms_url'), $this->timezone, allowProjects: true,
            checkoutConfig: GoodmanConfig::checkout('main'),
            sellerOnboarding: fn (int $user, string $locale) => $this->projects()->startSellerSession($user, $locale),
        );
    }

    public function update(array $update, ?array $project = null): bool
    {
        $id = $project['id'] ?? 0;
        $lock = Cache::lock('goodman:telegram:'.$id, 120);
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
