<?php

namespace App\Console\Commands;

use App\Services\Bot\BotApplication;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\QueueMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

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

        $beforeId = (int) (DB::table('bot_queue_logs')->max('id') ?? 0);
        $started = hrtime(true);
        $botTokenConfigured = (string) config('bot.bot_token') !== '';
        $failure = null;

        try {
            try {
                if ($botTokenConfigured) {
                    $application->tick();
                }
            } finally {
                $service->deliverDue();
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $failure = $exception;
            throw $exception;
        } finally {
            $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $counts = DB::table('bot_queue_logs')
                ->where('id', '>', $beforeId)
                ->select('status', DB::raw('COUNT(*) AS total'))
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();
            $sent = (int) ($counts['sent'] ?? 0);
            $skipped = (int) ($counts['skipped'] ?? 0);
            $retry = (int) ($counts['retry'] ?? 0);
            $failed = (int) ($counts['failed'] ?? 0);
            $tickErrors = (int) ($counts['tick_error'] ?? 0);
            $processed = $sent + $skipped + $retry + $failed;

            if ($failure !== null) {
                QueueMonitor::record('tick', 'tick_error', "Сбой тика: {$failure->getMessage()} · {$durationMs} мс", reference: 'bot:tick');
            } elseif ($tickErrors > 0) {
                QueueMonitor::record('tick', 'tick_error', "Ошибки проектов ({$tickErrors}), отправлено {$sent} · {$durationMs} мс", reference: 'bot:tick');
            } elseif ($processed > 0) {
                QueueMonitor::record('tick', 'tick_ok', "Отправлено: {$sent}, пропущено: {$skipped}, повторов: {$retry}, ошибок: {$failed} · {$durationMs} мс", reference: 'bot:tick');
            } elseif (! $botTokenConfigured) {
                QueueMonitor::record('tick', 'tick_ok', "Пропущен тик ботов (не задан BOT_TOKEN) · {$durationMs} мс", reference: 'bot:tick');
            } else {
                QueueMonitor::record('tick', 'tick_ok', "Очереди пусты · {$durationMs} мс", reference: 'bot:tick');
            }

            QueueMonitor::prune();
            $lock->release();
        }
    }
}
