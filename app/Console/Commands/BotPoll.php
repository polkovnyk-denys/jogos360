<?php

namespace App\Console\Commands;

use App\Services\Bot\BotApplication;
use App\Services\Bot\BotConfig;
use App\Services\Bot\Telegram\TelegramError;
use Illuminate\Console\Command;

final class BotPoll extends Command
{
    protected $signature = 'bot:poll {--once : Receive one batch of updates}';

    protected $description = 'Receive updates for the main bot through Telegram long polling';

    public function handle(BotApplication $application): int
    {
        $telegram = $application->telegram();
        $offset = 0;
        do {
            try {
                $updates = $telegram('getUpdates', [
                    'offset' => $offset, 'timeout' => 25, 'allowed_updates' => BotConfig::UPDATES,
                ], 33);
                foreach ($updates as $update) {
                    if (! $application->update($update)) {
                        break;
                    }
                    $offset = $update['update_id'] + 1;
                }
                if (! $updates) {
                    $offset = 0;
                }
            } catch (TelegramError $exception) {
                $this->error($exception->getMessage());
                if ($this->option('once') || in_array($exception->getCode(), [401, 409], true)) {
                    return self::FAILURE;
                }
                sleep(3);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
