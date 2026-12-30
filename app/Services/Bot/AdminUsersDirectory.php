<?php

declare(strict_types=1);

namespace App\Services\Bot;

use App\Services\Bot\Platform\RevenueLimitService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\DB;

final class AdminUsersDirectory
{
    public const TYPES = [
        'all' => 'Все категории',
        'authors' => 'Продавцы (авторы)',
        'subscribers' => 'Подписчики ботов',
        'web' => 'Веб-администраторы',
    ];

    private const MAX_ROWS = 100;

    /**
     * Collect registered web users, platform authors/sellers, and bot subscribers for the admin sidebar view.
     *
     * @return array<string, mixed>
     */
    public function snapshot(
        string $typeFilter = 'all',
        string $query = '',
        string $storeFilter = '',
        ?int $currentUserId = null,
        ?int $now = null,
    ): array {
        $now ??= time();
        $tz = QueueMonitor::resolveTimezone();
        $projects = QueueMonitor::projectLabels();
        $typeFilter = isset(self::TYPES[$typeFilter]) ? $typeFilter : 'all';
        $search = trim($query);
        $storeIdFilter = ctype_digit($storeFilter) && isset($projects[(int) $storeFilter]) ? (string) (int) $storeFilter : '';

        $totals = [
            'authors' => (int) DB::table('bot_platform_authors')->count(),
            'subscribers' => (int) DB::table('bot_subscribers')->count(),
            'uniqueSubscribers' => (int) DB::table('bot_subscribers')->distinct()->count('user_id'),
            'projects' => (int) DB::table('bot_projects')->count(),
            'webUsers' => (int) DB::table('users')->count(),
        ];
        $plans = RevenueLimitService::plans(false);

        $authors = ($typeFilter === 'all' || $typeFilter === 'authors')
            ? $this->loadAuthors($search, $projects, $plans, $tz)
            : [];

        $subscriberResult = ($typeFilter === 'all' || $typeFilter === 'subscribers')
            ? $this->loadSubscribers($search, $storeIdFilter, $projects, $tz, $now)
            : ['rows' => [], 'total' => $totals['subscribers']];

        $webUsers = ($typeFilter === 'all' || $typeFilter === 'web')
            ? $this->loadWebUsers($search, $currentUserId, $tz)
            : [];

        return [
            'timezone' => $tz->getName(),
            'typeFilter' => $typeFilter,
            'types' => self::TYPES,
            'query' => $search,
            'storeFilter' => $storeIdFilter,
            'stores' => $projects,
            'totals' => $totals,
            'plans' => $plans,
            'authors' => $authors,
            'subscribers' => $subscriberResult['rows'],
            'subscribersMatchingTotal' => $subscriberResult['total'],
            'webUsers' => $webUsers,
        ];
    }

    /**
     * @param  array<int, string>  $projects
     * @param  list<array<string, mixed>>  $plans
     * @return list<array<string, mixed>>
     */
    private function loadAuthors(string $search, array $projects, array $plans, DateTimeZone $tz): array
    {
        $adminIds = $this->parseAdminIds();
        $planMap = [];
        foreach ($plans as $plan) {
            $planMap[(int) $plan['id']] = $plan;
        }
        $subscriptions = [];
        foreach (DB::table('bot_platform_subscriptions')->get(['user_id', 'plan_id', 'pending_plan_id', 'period_end', 'price_cents']) as $sub) {
            $subscriptions[(int) $sub->user_id] = $sub;
        }
        $ownerships = [];
        foreach (DB::table('bot_project_owners')->orderBy('project_id')->get(['project_id', 'user_id']) as $owner) {
            $pid = (int) $owner->project_id;
            $ownerships[(int) $owner->user_id][] = $projects[$pid] ?? "#{$pid}";
        }

        $rows = DB::table('bot_platform_authors as a')
            ->leftJoin('bot_subscribers as s', function ($join): void {
                $join->on('s.user_id', '=', 'a.user_id')->where('s.store_id', '=', 0);
            })
            ->orderByRaw('COALESCE(a.seen_at, 0) DESC')
            ->orderByDesc('a.user_id')
            ->limit(250)
            ->get([
                'a.user_id',
                'a.seen_at',
                'a.lang as author_lang',
                'a.timezone as author_timezone',
                'a.email as author_email',
                's.username',
                's.first_name',
                's.lang as sub_lang',
                's.email as sub_email',
            ]);

        $needle = mb_strtolower($search);
        $list = [];
        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            $username = trim((string) ($row->username ?? ''), '@ ');
            $firstName = trim((string) ($row->first_name ?? ''));
            $email = trim((string) (($row->author_email ?: $row->sub_email) ?? ''));
            $ownedProjects = $ownerships[$userId] ?? [];

            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $userId,
                    $username !== '' ? '@'.$username : '',
                    $firstName,
                    $email,
                    implode(' ', $ownedProjects),
                ]));
                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $lang = trim((string) (($row->author_lang ?: $row->sub_lang) ?? ''));
            $timezone = trim((string) ($row->author_timezone ?? ''));
            $seenAt = $row->seen_at !== null ? (int) $row->seen_at : null;
            $sub = $subscriptions[$userId] ?? null;
            $plan = $sub ? ($planMap[(int) $sub->plan_id] ?? null) : null;
            $planSlug = (string) ($plan['slug'] ?? 'free');
            $planName = (string) ($plan['name'] ?? 'Free');
            $hasScheduledDowngrade = $sub !== null && $sub->pending_plan_id !== null;
            $periodEndFormatted = ($sub !== null && $hasScheduledDowngrade && $sub->period_end !== null)
                ? QueueMonitor::formatTimestamp((int) $sub->period_end, $tz)
                : null;

            $list[] = [
                'userId' => $userId,
                'displayName' => $firstName !== '' ? $firstName : '—',
                'username' => $username !== '' ? '@'.$username : null,
                'email' => $email !== '' ? $email : null,
                'isPlatformAdmin' => isset($adminIds[$userId]),
                'lang' => $lang !== '' ? strtoupper($lang) : '—',
                'timezone' => $timezone !== '' ? $timezone : 'UTC',
                'projects' => $ownedProjects,
                'planSlug' => $planSlug,
                'planName' => $planName,
                'periodEndFormatted' => $periodEndFormatted,
                'isGifted' => $sub !== null && (int) $sub->price_cents === 0 && $planSlug !== 'free',
                'active' => $seenAt !== null,
                'seenFormatted' => $seenAt !== null ? QueueMonitor::formatTimestamp($seenAt, $tz) : 'Ожидает /start',
            ];
            if (count($list) >= self::MAX_ROWS) {
                break;
            }
        }

        return $list;
    }

    /**
     * @param  array<int, string>  $projects
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function loadSubscribers(string $search, string $storeFilter, array $projects, DateTimeZone $tz, int $now): array
    {
        $base = DB::table('bot_subscribers as s');
        if ($storeFilter !== '') {
            $base->where('s.store_id', (int) $storeFilter);
        }
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $base->where(function ($q) use ($search, $like): void {
                if (ctype_digit($search)) {
                    $q->orWhere('s.user_id', (int) $search);
                }
                $q->orWhereRaw("LOWER(COALESCE(s.username, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(s.first_name, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(s.email, '')) LIKE ?", [$like]);
            });
        }

        $total = (int) (clone $base)->count();
        $rows = (clone $base)
            ->orderByRaw('COALESCE(s.started_at, 0) DESC')
            ->orderBy('s.store_id')
            ->orderByDesc('s.user_id')
            ->limit(self::MAX_ROWS)
            ->get([
                's.store_id',
                's.user_id',
                's.username',
                's.first_name',
                's.email',
                's.lang',
                's.timezone',
                's.started_at',
            ]);

        $userIds = $rows->pluck('user_id')->unique()->values()->all();
        $subCounts = [];
        $grantCounts = [];
        if ($userIds !== []) {
            foreach (DB::table('bot_product_subscriptions')
                ->select('store_id', 'user_id', DB::raw('COUNT(*) AS total'))
                ->whereIn('user_id', $userIds)
                ->where('revoked', 0)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->groupBy('store_id', 'user_id')
                ->get() as $item) {
                $subCounts[(int) $item->store_id.':'.(int) $item->user_id] = (int) $item->total;
            }
            foreach (DB::table('bot_access_grants')
                ->select('store_id', 'user_id', DB::raw('COUNT(*) AS total'))
                ->whereIn('user_id', $userIds)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->groupBy('store_id', 'user_id')
                ->get() as $item) {
                $grantCounts[(int) $item->store_id.':'.(int) $item->user_id] = (int) $item->total;
            }
        }

        $list = [];
        foreach ($rows as $row) {
            $storeId = (int) $row->store_id;
            $userId = (int) $row->user_id;
            $key = "{$storeId}:{$userId}";
            $username = trim((string) ($row->username ?? ''), '@ ');
            $firstName = trim((string) ($row->first_name ?? ''));
            $email = trim((string) ($row->email ?? ''));
            $lang = trim((string) ($row->lang ?? ''));
            $timezone = trim((string) ($row->timezone ?? ''));
            $startedAt = $row->started_at !== null ? (int) $row->started_at : null;

            $list[] = [
                'userId' => $userId,
                'storeId' => $storeId,
                'storeLabel' => QueueMonitor::storeLabel($storeId, $projects),
                'displayName' => $firstName !== '' ? $firstName : '—',
                'username' => $username !== '' ? '@'.$username : null,
                'email' => $email !== '' ? $email : null,
                'lang' => $lang !== '' ? strtoupper($lang) : '—',
                'timezone' => $timezone !== '' ? $timezone : '—',
                'subscriptionsCount' => $subCounts[$key] ?? 0,
                'grantsCount' => $grantCounts[$key] ?? 0,
                'startedAtFormatted' => $startedAt !== null ? QueueMonitor::formatTimestamp($startedAt, $tz) : '—',
            ];
        }

        return ['rows' => $list, 'total' => $total];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadWebUsers(string $search, ?int $currentUserId, DateTimeZone $tz): array
    {
        $query = DB::table('users')->orderByDesc('id');
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($search, $like): void {
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
                $q->orWhereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
            });
        }

        return $query->limit(self::MAX_ROWS)->get(['id', 'name', 'email', 'created_at'])->map(
            static function (object $row) use ($currentUserId, $tz): array {
                $id = (int) $row->id;
                $createdRaw = $row->created_at;
                $createdFormatted = '—';
                if ($createdRaw instanceof DateTimeInterface) {
                    $createdFormatted = QueueMonitor::formatTimestamp($createdRaw->getTimestamp(), $tz);
                } elseif (is_string($createdRaw) && $createdRaw !== '') {
                    try {
                        $appTz = new DateTimeZone((string) config('app.timezone', 'UTC'));
                        $dt = new DateTimeImmutable($createdRaw, $appTz);
                        $createdFormatted = QueueMonitor::formatTimestamp($dt->getTimestamp(), $tz);
                    } catch (Exception) {
                        $createdFormatted = $createdRaw;
                    }
                }

                return [
                    'id' => $id,
                    'name' => (string) $row->name,
                    'email' => (string) $row->email,
                    'createdAtFormatted' => $createdFormatted,
                    'isCurrent' => $currentUserId !== null && $id === $currentUserId,
                ];
            },
        )->all();
    }

    /**
     * Collect detailed seller analytics: plan limits, connected bots, /start count,
     * sales/purchases counts, currencies, payment systems, and recent plan history.
     *
     * @return array<string, mixed>|null
     */
    public function sellerDetail(int $telegramId, ?int $now = null): ?array
    {
        $now ??= time();
        $tz = QueueMonitor::resolveTimezone();
        $adminIds = $this->parseAdminIds();

        $row = DB::table('bot_platform_authors as a')
            ->leftJoin('bot_subscribers as s', function ($join): void {
                $join->on('s.user_id', '=', 'a.user_id')->where('s.store_id', '=', 0);
            })
            ->where('a.user_id', $telegramId)
            ->first([
                'a.user_id',
                'a.seen_at',
                'a.lang as author_lang',
                'a.timezone as author_timezone',
                'a.email as author_email',
                's.username',
                's.first_name',
                's.lang as sub_lang',
                's.email as sub_email',
            ]);

        if ($row === null) {
            return null;
        }

        $username = trim((string) ($row->username ?? ''), '@ ');
        $firstName = trim((string) ($row->first_name ?? ''));
        $email = trim((string) (($row->author_email ?: $row->sub_email) ?? ''));
        $lang = trim((string) (($row->author_lang ?: $row->sub_lang) ?? ''));
        $timezone = trim((string) ($row->author_timezone ?? ''));
        $seenAt = $row->seen_at !== null ? (int) $row->seen_at : null;

        $usage = RevenueLimitService::usageSummary($telegramId, $now);
        $plan = $usage['plan'];
        $sub = $usage['subscription'];
        $projectLabels = QueueMonitor::projectLabels();

        $projectIds = DB::table('bot_project_owners')
            ->where('user_id', $telegramId)
            ->orderBy('project_id')
            ->pluck('project_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $projects = [];
        $totalStarts = 0;
        $totalSales = 0;
        $totalRevenueTx = 0;

        foreach ($projectIds as $projectId) {
            $projectRow = DB::table('bot_projects')->where('id', $projectId)->first(['id', 'username', 'enabled']);
            $botUsername = $projectRow ? trim((string) $projectRow->username, '@ ') : '';
            $title = $projectLabels[$projectId] ?? "#{$projectId}";
            $enabled = $projectRow ? (int) $projectRow->enabled === 1 : false;
            $blockReason = $enabled ? null : (DB::table('bot_bot_settings')
                ->where('store_id', $projectId)
                ->where('name', 'admin_block_reason')
                ->value('value') ?: null);

            $starts = (int) DB::table('bot_subscribers')->where('store_id', $projectId)->count();
            $subscriptionsSold = (int) DB::table('bot_product_subscriptions')->where('store_id', $projectId)->count();
            $paymentsPaid = (int) DB::table('bot_payments')->where('store_id', $projectId)->whereNull('refunded_at')->count();
            $revTxCount = (int) DB::table('bot_platform_revenue_transactions')
                ->where('store_id', $projectId)
                ->where('status', 'confirmed')
                ->count();
            $salesCount = max($revTxCount, $subscriptionsSold, $paymentsPaid);
            $productsCount = (int) DB::table('bot_products')->where('store_id', $projectId)->count();

            $tariffCurrencies = DB::table('bot_tariffs')
                ->where('store_id', $projectId)
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->map(static fn ($c): string => strtoupper(trim((string) $c)))
                ->filter()
                ->values()
                ->all();

            $paymentSystems = [];
            $psCurrencies = [];
            foreach (DB::table('bot_payment_systems')
                ->where('store_id', $projectId)
                ->orderBy('id')
                ->get(['id', 'provider', 'title', 'default_currency', 'currencies']) as $ps) {
                $decoded = json_decode((string) $ps->currencies, true);
                $curList = is_array($decoded)
                    ? array_values(array_filter(array_map(static fn ($c): string => strtoupper(trim((string) $c)), $decoded)))
                    : [];
                $defaultCur = strtoupper(trim((string) ($ps->default_currency ?? '')));
                if ($defaultCur !== '' && ! in_array($defaultCur, $curList, true)) {
                    array_unshift($curList, $defaultCur);
                }
                foreach ($curList as $cur) {
                    $psCurrencies[$cur] = true;
                }
                $paymentSystems[] = [
                    'id' => (int) $ps->id,
                    'provider' => (string) $ps->provider,
                    'title' => (string) $ps->title,
                    'defaultCurrency' => $defaultCur !== '' ? $defaultCur : null,
                    'currencies' => $curList,
                ];
            }

            $allCurrencies = array_values(array_unique(array_merge($tariffCurrencies, array_keys($psCurrencies))));
            sort($allCurrencies);

            $totalStarts += $starts;
            $totalSales += $salesCount;
            $totalRevenueTx += $revTxCount;

            $projects[] = [
                'id' => $projectId,
                'title' => $title,
                'botUsername' => $botUsername !== '' ? '@'.$botUsername : null,
                'enabled' => $enabled,
                'blockReason' => is_string($blockReason) ? $blockReason : null,
                'startsCount' => $starts,
                'salesCount' => $salesCount,
                'subscriptionsSold' => $subscriptionsSold,
                'paymentsPaid' => $paymentsPaid,
                'confirmedTxCount' => $revTxCount,
                'productsCount' => $productsCount,
                'currencies' => $allCurrencies,
                'paymentSystems' => $paymentSystems,
            ];
        }

        $purchasesAsBuyer = (int) DB::table('bot_product_subscriptions')->where('user_id', $telegramId)->count();

        $planMap = [];
        foreach (RevenueLimitService::plans(false) as $p) {
            $planMap[(int) $p['id']] = (string) $p['name'];
        }

        $history = DB::table('bot_platform_plan_changes')
            ->where('user_id', $telegramId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(static function (object $item) use ($planMap, $tz): array {
                return [
                    'action' => (string) $item->action,
                    'fromPlan' => $item->from_plan_id !== null ? ($planMap[(int) $item->from_plan_id] ?? '#'.$item->from_plan_id) : '—',
                    'toPlan' => $item->to_plan_id !== null ? ($planMap[(int) $item->to_plan_id] ?? '#'.$item->to_plan_id) : '—',
                    'note' => (string) ($item->note ?? ''),
                    'createdAt' => QueueMonitor::formatTimestamp((int) $item->created_at, $tz),
                ];
            })
            ->all();

        $isUnlimited = (bool) $usage['is_unlimited'];

        return [
            'timezone' => $tz->getName(),
            'userId' => $telegramId,
            'displayName' => $firstName !== '' ? $firstName : '—',
            'username' => $username !== '' ? '@'.$username : null,
            'email' => $email !== '' ? $email : null,
            'lang' => $lang !== '' ? strtoupper($lang) : '—',
            'userTimezone' => $timezone !== '' ? $timezone : 'UTC',
            'isPlatformAdmin' => isset($adminIds[$telegramId]),
            'active' => $seenAt !== null,
            'seenFormatted' => $seenAt !== null ? QueueMonitor::formatTimestamp($seenAt, $tz) : 'Ожидает /start',
            'plan' => [
                'slug' => (string) ($plan['slug'] ?? 'free'),
                'name' => (string) ($plan['name'] ?? 'Free'),
                'isUnlimited' => $isUnlimited,
                'isGifted' => (int) ($sub['price_cents'] ?? 0) === 0 && (string) ($plan['slug'] ?? 'free') !== 'free',
                'revenueFormatted' => RevenueLimitService::formatUsd((int) $usage['revenue_cents']),
                'limitFormatted' => $isUnlimited ? 'Без лимита' : RevenueLimitService::formatUsd((int) $usage['limit_cents']),
                'remainingFormatted' => $isUnlimited ? '∞' : RevenueLimitService::formatUsd((int) $usage['remaining_cents']),
                'percent' => $isUnlimited ? 0 : min(100, (int) round((float) ($usage['percent'] ?? 0))),
                'resetFormatted' => QueueMonitor::formatTimestamp((int) $usage['reset_at'], $tz),
                'pendingPlanName' => $usage['pending_plan'] !== null ? (string) $usage['pending_plan']['name'] : null,
            ],
            'totals' => [
                'projects' => count($projects),
                'starts' => $totalStarts,
                'sales' => $totalSales,
                'confirmedTx' => $totalRevenueTx,
                'purchasesAsBuyer' => $purchasesAsBuyer,
            ],
            'projects' => $projects,
            'history' => $history,
            'plans' => RevenueLimitService::plans(false),
        ];
    }

    /**
     * @return array<int, true>
     */
    private function parseAdminIds(): array
    {
        $raw = (string) config('bot.admins', '');
        if (trim($raw) === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $part) {
            if (ctype_digit($part)) {
                $ids[(int) $part] = true;
            }
        }

        return $ids;
    }
}
