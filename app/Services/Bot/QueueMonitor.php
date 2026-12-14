<?php

declare(strict_types=1);

namespace App\Services\Bot;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;

final class QueueMonitor
{
    public const WINDOW_SECONDS = 600;

    public const RETENTION_SECONDS = 86400;

    public const QUEUES = [
        'tick' => 'Планировщик',
        'tariff_plans' => 'Тарифные планы',
        'automation' => 'Действия / рассылки',
        'product_notification' => 'Уведомления подписки',
        'support' => 'Поддержка',
        'announcement' => 'Объявления авторам',
        'service' => 'Сервис-бот',
        'currency_rates' => 'Курсы валют',
    ];

    public const STATUSES = [
        'tick_ok' => 'Выполнен',
        'tick_error' => 'Ошибка тика',
        'sent' => 'Отправлено',
        'skipped' => 'Пропущено',
        'retry' => 'Повтор',
        'failed' => 'Ошибка',
    ];

    public static function record(
        string $queue,
        string $status,
        string $summary,
        ?int $storeId = null,
        ?int $userId = null,
        ?string $reference = null,
        ?int $timestamp = null,
    ): void {
        DB::table('bot_queue_logs')->insert([
            'store_id' => $storeId,
            'queue' => mb_strimwidth($queue, 0, 32, ''),
            'status' => mb_strimwidth($status, 0, 24, ''),
            'reference' => $reference !== null && $reference !== '' ? mb_strimwidth($reference, 0, 190, '…') : null,
            'user_id' => $userId,
            'summary' => mb_strimwidth($summary, 0, 250, '…'),
            'created_at' => $timestamp ?? time(),
        ]);
    }

    public static function prune(?int $now = null): void
    {
        $cutoff = ($now ?? time()) - self::RETENTION_SECONDS;
        DB::table('bot_queue_logs')
            ->where('queue', '!=', 'currency_rates')
            ->where('created_at', '<', $cutoff)
            ->delete();
        DB::table('bot_queue_logs')
            ->where('queue', 'currency_rates')
            ->where('created_at', '<', ($now ?? time()) - 7 * 86400)
            ->delete();
    }

    /**
     * Collect 10-minute execution logs, tick heartbeat, and live pending queue counts for the web admin panel.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $queueFilter = '', string $statusFilter = '', ?int $now = null): array
    {
        $now ??= time();
        $since = $now - self::WINDOW_SECONDS;
        $tz = self::resolveTimezone();
        $projects = self::projectLabels();

        $queueFilter = isset(self::QUEUES[$queueFilter]) ? $queueFilter : '';
        $statusFilter = isset(self::STATUSES[$statusFilter]) ? $statusFilter : '';

        $recentBase = DB::table('bot_queue_logs')->where('created_at', '>=', $since);
        $rawStatusCounts = (clone $recentBase)
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $ticksLast10m = (int) (($rawStatusCounts['tick_ok'] ?? 0) + ($rawStatusCounts['tick_error'] ?? 0));
        $counts = [
            'ticks' => $ticksLast10m,
            'sent' => (int) ($rawStatusCounts['sent'] ?? 0),
            'skipped' => (int) ($rawStatusCounts['skipped'] ?? 0),
            'retry' => (int) ($rawStatusCounts['retry'] ?? 0),
            'failed' => (int) (($rawStatusCounts['failed'] ?? 0) + ($rawStatusCounts['tick_error'] ?? 0)),
        ];

        $lastTickRow = DB::table('bot_queue_logs')
            ->where('queue', 'tick')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $lastTick = $lastTickRow ? [
            'status' => (string) $lastTickRow->status,
            'summary' => (string) $lastTickRow->summary,
            'at' => (int) $lastTickRow->created_at,
            'formatted' => self::formatTimestamp((int) $lastTickRow->created_at, $tz),
            'ageSeconds' => max(0, $now - (int) $lastTickRow->created_at),
            'recent' => ((int) $lastTickRow->created_at) >= $since,
        ] : null;

        $logQuery = (clone $recentBase);
        if ($queueFilter !== '') {
            $logQuery->where('queue', $queueFilter);
        }
        if ($statusFilter !== '') {
            $logQuery->where('status', $statusFilter);
        }

        $logs = $logQuery
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(fn (object $row): array => $this->formatLogEntry($row, $tz, $projects))
            ->all();

        $pendingAutomation = (int) DB::table('bot_automation_jobs')->where('state', 'pending')->count();
        $overdueAutomation = (int) DB::table('bot_automation_jobs')->where('state', 'pending')->where('due_at', '<=', $now)->count();
        $pendingSupport = (int) DB::table('bot_support_deliveries')->where('state', 'pending')->count();
        $pendingAnnouncements = (int) DB::table('bot_announcement_deliveries')->where('state', 'pending')->count();
        $pendingService = (int) DB::table('bot_service_notifications')->whereNull('sent_at')->count();

        $pendingJobs = DB::table('bot_automation_jobs as j')
            ->leftJoin('bot_automation_rules as r', function ($join): void {
                $join->on('r.store_id', '=', 'j.store_id')->on('r.id', '=', 'j.rule_id');
            })
            ->where('j.state', 'pending')
            ->orderBy('j.due_at')
            ->orderBy('j.id')
            ->limit(25)
            ->get([
                'j.store_id', 'j.id', 'j.rule_id', 'j.event_key', 'j.user_id', 'j.kind',
                'j.locale', 'j.due_at', 'j.attempts', 'r.enabled as rule_enabled', 'r.event as rule_event',
            ])
            ->map(function (object $job) use ($now, $tz, $projects): array {
                $storeId = (int) $job->store_id;
                $dueAt = (int) $job->due_at;

                return [
                    'id' => (int) $job->id,
                    'ruleId' => (int) $job->rule_id,
                    'storeId' => $storeId,
                    'storeLabel' => self::storeLabel($storeId, $projects),
                    'userId' => (int) $job->user_id,
                    'eventKey' => (string) $job->event_key,
                    'ruleEvent' => $job->rule_event !== null ? (string) $job->rule_event : null,
                    'kind' => (string) $job->kind,
                    'locale' => (string) $job->locale,
                    'attempts' => (int) $job->attempts,
                    'ruleEnabled' => (int) ($job->rule_enabled ?? 0) === 1,
                    'dueAt' => $dueAt,
                    'dueFormatted' => self::formatTimestamp($dueAt, $tz),
                    'overdue' => $dueAt <= $now,
                ];
            })
            ->all();

        $phpBin = $this->resolveCliPhpBinary();

        return [
            'now' => $now,
            'nowFormatted' => self::formatTimestamp($now, $tz),
            'sinceFormatted' => self::formatTimestamp($since, $tz),
            'timezone' => $tz->getName(),
            'windowMinutes' => (int) (self::WINDOW_SECONDS / 60),
            'queueFilter' => $queueFilter,
            'statusFilter' => $statusFilter,
            'queues' => self::QUEUES,
            'statuses' => self::STATUSES,
            'lastTick' => $lastTick,
            'counts' => $counts,
            'pending' => [
                'automation' => $pendingAutomation,
                'automationOverdue' => $overdueAutomation,
                'support' => $pendingSupport,
                'announcement' => $pendingAnnouncements,
                'service' => $pendingService,
                'total' => $pendingAutomation + $pendingSupport + $pendingAnnouncements + $pendingService,
            ],
            'pendingJobs' => $pendingJobs,
            'logs' => $logs,
            'currency' => $this->currencySnapshot($tz, $projects),
            'phpSapi' => PHP_SAPI,
            'procOpenAvailable' => function_exists('proc_open'),
            'cronCommand' => '* * * * * cd '.base_path().' && '.$phpBin.' artisan schedule:run >> /dev/null 2>&1',
            'directCronCommand' => '* * * * * cd '.base_path().' && '.$phpBin.' artisan bot:tick >> /dev/null 2>&1',
        ];
    }

    /** @return array<string, mixed> */
    private function formatLogEntry(object $row, DateTimeZone $tz, array $projects): array
    {
        $storeId = $row->store_id !== null ? (int) $row->store_id : null;

        return [
            'id' => (int) $row->id,
            'queue' => (string) $row->queue,
            'queueLabel' => self::QUEUES[$row->queue] ?? (string) $row->queue,
            'status' => (string) $row->status,
            'statusLabel' => self::STATUSES[$row->status] ?? (string) $row->status,
            'storeId' => $storeId,
            'storeLabel' => self::storeLabel($storeId, $projects),
            'userId' => $row->user_id !== null ? (int) $row->user_id : null,
            'reference' => $row->reference !== null ? (string) $row->reference : null,
            'summary' => (string) $row->summary,
            'createdAt' => (int) $row->created_at,
            'timeShort' => $this->formatClock((int) $row->created_at, $tz),
            'timeFull' => self::formatTimestamp((int) $row->created_at, $tz),
        ];
    }

    /**
     * Collect saved CurrencyAPI exchange rates and recent sync logs for the admin dashboard.
     *
     * @param  array<int, string>  $projects
     * @return array<string, mixed>
     */
    private function currencySnapshot(DateTimeZone $tz, array $projects): array
    {
        $ratesCount = (int) DB::table('bot_currency_rates')->count();
        $latestUpdatedAt = DB::table('bot_currency_rates')->max('updated_at');
        $lastSyncTs = is_numeric($latestUpdatedAt) ? (int) $latestUpdatedAt : null;

        $logs = DB::table('bot_queue_logs')
            ->where('queue', 'currency_rates')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (object $row): array => $this->formatLogEntry($row, $tz, $projects))
            ->all();

        $allRates = DB::table('bot_currency_rates')
            ->orderBy('code')
            ->get(['code', 'rate_per_usd', 'updated_at']);
        $featuredOrder = array_flip(CurrencyConverter::FEATURED_CURRENCIES);
        $sortedRates = $allRates
            ->map(fn (object $row): array => [
                'code' => (string) $row->code,
                'rate' => rtrim(rtrim((string) $row->rate_per_usd, '0'), '.') ?: '0',
                'updatedAt' => self::formatTimestamp((int) $row->updated_at, $tz),
            ])
            ->sort(static function (array $a, array $b) use ($featuredOrder): int {
                $pa = $featuredOrder[$a['code']] ?? 10_000;
                $pb = $featuredOrder[$b['code']] ?? 10_000;

                return [$pa, $a['code']] <=> [$pb, $b['code']];
            })
            ->values()
            ->all();

        return [
            'configured' => trim((string) config('bot.currency_api_key', '')) !== '',
            'endpoint' => CurrencyConverter::ENDPOINT,
            'ratesCount' => $ratesCount,
            'lastUpdatedFormatted' => $lastSyncTs !== null ? self::formatTimestamp($lastSyncTs, $tz) : null,
            'lastLog' => $logs[0] ?? null,
            'logs' => $logs,
            'rates' => $sortedRates,
        ];
    }

    /**
     * Collect project display labels keyed by store_id (0 for main bot).
     *
     * @return array<int, string>
     */
    public static function projectLabels(): array
    {
        $labels = [0 => 'Основной бот (0)'];
        foreach (DB::table('bot_projects')->get(['id', 'name', 'username']) as $project) {
            $id = (int) $project->id;
            $name = trim((string) ($project->name ?? ''));
            $username = trim((string) ($project->username ?? ''));
            $title = $name !== '' ? $name : ($username !== '' ? '@'.$username : "#{$id}");
            if ($name !== '' && $username !== '') {
                $title .= " (@{$username})";
            }
            $labels[$id] = "#{$id} · {$title}";
        }

        return $labels;
    }

    public static function storeLabel(?int $storeId, array $projects): string
    {
        if ($storeId === null) {
            return 'Платформа';
        }

        return $projects[$storeId] ?? "Магазин #{$storeId}";
    }

    public static function resolveTimezone(): DateTimeZone
    {
        $configured = trim((string) config('bot.timezone', 'UTC')) ?: 'UTC';
        try {
            return new DateTimeZone($configured);
        } catch (Exception) {
            return new DateTimeZone('UTC');
        }
    }

    public static function formatTimestamp(int $timestamp, DateTimeZone $tz): string
    {
        return (new DateTimeImmutable("@{$timestamp}"))->setTimezone($tz)->format('d.m.Y H:i:s');
    }

    private function formatClock(int $timestamp, DateTimeZone $tz): string
    {
        return (new DateTimeImmutable("@{$timestamp}"))->setTimezone($tz)->format('H:i:s');
    }

    private function resolveCliPhpBinary(): string
    {
        if (\in_array(\PHP_SAPI, ['cli', 'cli-server', 'phpdbg'], true)
            && PHP_BINARY !== ''
            && ! preg_match('/(?:lsphp|php-fpm|cgi)/i', basename(PHP_BINARY))) {
            return PHP_BINARY;
        }
        $cliInBindir = \PHP_BINDIR.(\DIRECTORY_SEPARATOR === '\\' ? '\\php.exe' : '/php');
        if (@is_executable($cliInBindir) && ! @is_dir($cliInBindir)) {
            return $cliInBindir;
        }
        $found = (new PhpExecutableFinder)->find(false);
        if (is_string($found) && $found !== '' && ! preg_match('/(?:lsphp|php-fpm|cgi)/i', basename($found))) {
            return $found;
        }

        return 'php';
    }
}
