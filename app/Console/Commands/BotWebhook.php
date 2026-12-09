<?php

namespace App\Console\Commands;

use App\Services\Bot\BotApplication;
use App\Services\Bot\BotConfig;
use Illuminate\Console\Command;

final class BotWebhook extends Command
{
    protected $signature = 'bot:webhook {--project= : Telegram ID of a connected bot} {--delete : Remove the webhook}';

    protected $description = 'Register or remove a Telegram bot webhook';

    public function handle(BotApplication $application): int
    {
        $project = $this->option('project');
        if ($project !== null) {
            if (! is_string($project) || ! preg_match('/^[1-9][0-9]{0,17}$/D', $project)) {
                $this->error('Укажите числовой Telegram ID проекта.');

                return self::FAILURE;
            }
            $application->projects()->configureWebhook((int) $project, (bool) $this->option('delete'));
            $this->info('Настройки вебхука проекта обновлены.');

            return self::SUCCESS;
        }
        $telegram = $application->telegram();
        if ($this->option('delete')) {
            $telegram('deleteWebhook');
        } else {
            $url = BotConfig::webhookUrl();
            if (! BotConfig::https($url) || strpbrk($url, '?#') !== false) {
                $this->error('Укажите публичный HTTPS-адрес в WEBHOOK_URL.');

                return self::FAILURE;
            }
            $telegram('setWebhook', ['url' => $url, 'secret_token' => BotConfig::webhookSecret(),
                'allowed_updates' => BotConfig::UPDATES, 'max_connections' => 1]);
        }
        $this->info('Настройки вебхука обновлены.');

        return self::SUCCESS;
    }
}
