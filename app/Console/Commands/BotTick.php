<?php

namespace App\Console\Commands;

use App\Services\Bot\BotApplication;
use App\Services\Bot\Notifications\ServiceNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class BotTick extends Command
{
    protected $signature = 'bot:tick';

    protected $description = 'Deliver pending bot automations, announcements, support replies and service notifications';

    public function handle(BotApplication $application, ServiceNotifications $service): int
    {
        $lock = Cache::lock('bot:tick', 3600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }

        try {
            try {
                if ((string) config('bot.bot_token') !== '') {
                    $application->tick();
                }
            } finally {
                $service->deliverDue();
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
