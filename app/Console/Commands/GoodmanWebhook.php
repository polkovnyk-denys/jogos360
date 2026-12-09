<?php

namespace App\Console\Commands;

use App\Services\Goodman\GoodmanApplication;
use App\Services\Goodman\GoodmanConfig;
use Illuminate\Console\Command;

final class GoodmanWebhook extends Command
{
    protected $signature = 'goodman:webhook {--project= : Telegram ID of a connected bot} {--delete : Remove the webhook}';

    protected $description = 'Register or remove a Goodman Telegram webhook';

    public function handle(GoodmanApplication $application): int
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
            $url = GoodmanConfig::webhookUrl();
            if (! GoodmanConfig::https($url) || strpbrk($url, '?#') !== false) {
                $this->error('Укажите публичный HTTPS-адрес в WEBHOOK_URL.');

                return self::FAILURE;
            }
            $telegram('setWebhook', ['url' => $url, 'secret_token' => GoodmanConfig::webhookSecret(),
                'allowed_updates' => GoodmanConfig::UPDATES, 'max_connections' => 1]);
        }
        $this->info('Настройки вебхука обновлены.');

        return self::SUCCESS;
    }
}
