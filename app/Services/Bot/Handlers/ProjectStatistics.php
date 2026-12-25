<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\Export\SimpleXlsx;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Telegram\TelegramApi;
use DateTimeImmutable;

/**
 * Project-level analytics dashboard, custom date filtering, and Excel (.xlsx) export.
 */
trait ProjectStatistics
{
    private const STATS_PROVIDER_TABLES = [
        'coinpayments_orders' => 'CoinPayments',
        'cryptomus_orders' => 'Cryptomus',
        'stripe_orders' => 'Stripe',
        'wayforpay_orders' => 'WayForPay',
        'paypal_orders' => 'PayPal',
        'freedompay_kz_orders' => 'FreedomPay KZ',
        'freedompay_kg_orders' => 'FreedomPay KG',
        'freedompay_uz_orders' => 'FreedomPay UZ',
        'yoomoney_orders' => 'ЮMoney',
        'robokassa_kz_orders' => 'Robokassa KZ',
    ];

    private function showStatistics(int $user, string $periodSpec = 'month'): void
    {
        $this->saveSession($user, null);
        $period = $this->resolveStatisticsPeriod($user, $periodSpec);
        $data = $this->collectStatistics($period);
        [$text, $entities] = $this->formatStatisticsMessage($user, $period, $data);

        $exportAction = 'stats_export:'.$period['spec'];
        $buttons = [
            [
                $this->button($this->adminUi($user, 'stats_period_day'), 'stats:day'),
                $this->button($this->adminUi($user, 'stats_period_week'), 'stats:week'),
            ],
            [
                $this->button($this->adminUi($user, 'stats_period_month'), 'stats:month'),
                $this->button($this->adminUi($user, 'stats_period_quarter'), 'stats:quarter'),
            ],
            [
                $this->button($this->adminUi($user, 'stats_period_year'), 'stats:year'),
                $this->button($this->adminUi($user, 'stats_period_all'), 'stats:all'),
            ],
            [$this->button($this->adminUi($user, 'btn_stats_custom'), 'stats_custom')],
            [$this->button($this->adminUi($user, 'btn_stats_excel'), $exportAction)],
            [$this->button($this->adminUi($user, 'btn_back'), 'admin:0')],
        ];

        $link = $this->trackedTelegramLink();
        if ($link !== null) {
            $text .= "\n\n".$this->adminUi($user, 'stats_telegram_link')."\n".$link;
        }

        $this->send($user, $text, $buttons, entities: $entities);
    }

    private function beginStatisticsCustomPeriod(int $user): void
    {
        $this->saveSession($user, ['type' => 'stats_custom']);
        $tzName = $this->storeTimezone()->getName();
        $header = $this->statsHeaderPrefix($user);
        $heading = $this->adminUi($user, 'stats_custom_heading');
        $body = $this->adminUi($user, 'stats_custom_prompt', ['tz' => $tzName]);
        $text = ($header !== '' ? $header."\n\n" : '').$heading."\n\n".$body;
        $entity = TelegramApi::inlineEntity($text, $heading);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'stats:month')],
        ], entities: $entity !== null ? [$entity] : null);
    }

    private function handleStatisticsCustomPeriodInput(int $user, string $input): void
    {
        $spec = $this->parseStatisticsCustomPeriod($input);
        if ($spec === null) {
            $this->send($user, $this->adminUi($user, 'stats_custom_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'stats:month')],
            ]);

            return;
        }
        $this->showStatistics($user, $spec);
    }

    private function exportStatisticsExcel(int $user, string $periodSpec = 'month'): void
    {
        $period = $this->resolveStatisticsPeriod($user, $periodSpec);
        $data = $this->collectStatistics($period);
        $xlsx = $this->buildStatisticsXlsx($user, $period, $data);

        $fileSuffix = str_starts_with($period['spec'], 'custom:')
            ? str_replace(':', '_', $period['spec'])
            : $period['spec'];
        $fileName = "stats_{$fileSuffix}.xlsx";
        $caption = $this->adminUi($user, 'stats_excel_caption', ['period' => $period['label']]);

        $this->answerCallbackAlert($this->adminUi($user, 'stats_excel_ready'));
        $this->sendDocumentBytes(
            $user,
            $fileName,
            $xlsx,
            $caption,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );
    }

    /**
     * Resolve preset or custom date bounds in the store timezone.
     *
     * @return array{spec: string, label: string, from: ?int, to: ?int, now: int}
     */
    private function resolveStatisticsPeriod(int $user, string $spec): array
    {
        $tz = $this->storeTimezone();
        $now = time();
        $nowDt = (new DateTimeImmutable("@{$now}"))->setTimezone($tz);
        $todayStart = $nowDt->setTime(0, 0, 0);

        if (preg_match('/^custom:([0-9]{8})-([0-9]{8})$/D', $spec, $match)) {
            $start = DateTimeImmutable::createFromFormat('!Ymd', $match[1], $tz);
            $end = DateTimeImmutable::createFromFormat('!Ymd', $match[2], $tz);
            if ($start !== false && $end !== false
                && $start->format('Ymd') === $match[1]
                && $end->format('Ymd') === $match[2]
                && $start <= $end) {
                $fromTs = $start->setTime(0, 0, 0)->getTimestamp();
                $toTs = $end->setTime(23, 59, 59)->getTimestamp();
                $label = $start->format('d.m.Y') === $end->format('d.m.Y')
                    ? $start->format('d.m.Y')
                    : $start->format('d.m.Y').' — '.$end->format('d.m.Y');

                return [
                    'spec' => "custom:{$match[1]}-{$match[2]}",
                    'label' => $label,
                    'from' => $fromTs,
                    'to' => $toTs,
                    'now' => $now,
                ];
            }
        }

        return match ($spec) {
            'day' => [
                'spec' => 'day',
                'label' => $this->adminUi($user, 'stats_period_day'),
                'from' => $todayStart->getTimestamp(),
                'to' => $now,
                'now' => $now,
            ],
            'week' => [
                'spec' => 'week',
                'label' => $this->adminUi($user, 'stats_period_week'),
                'from' => $todayStart->modify('-6 days')->getTimestamp(),
                'to' => $now,
                'now' => $now,
            ],
            'quarter' => [
                'spec' => 'quarter',
                'label' => $this->adminUi($user, 'stats_period_quarter'),
                'from' => $todayStart->modify('-3 months')->getTimestamp(),
                'to' => $now,
                'now' => $now,
            ],
            'year' => [
                'spec' => 'year',
                'label' => $this->adminUi($user, 'stats_period_year'),
                'from' => $todayStart->modify('-1 year')->getTimestamp(),
                'to' => $now,
                'now' => $now,
            ],
            'all' => [
                'spec' => 'all',
                'label' => $this->adminUi($user, 'stats_period_all'),
                'from' => null,
                'to' => null,
                'now' => $now,
            ],
            default => [
                'spec' => 'month',
                'label' => $this->adminUi($user, 'stats_period_month'),
                'from' => $todayStart->modify('-1 month')->getTimestamp(),
                'to' => $now,
                'now' => $now,
            ],
        };
    }

    private function parseStatisticsCustomPeriod(string $text): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($clean === '') {
            return null;
        }
        $tz = $this->storeTimezone();
        $parseOne = static function (string $raw) use ($tz): ?DateTimeImmutable {
            $raw = trim($raw);
            foreach (['!d.m.Y', '!Y-m-d'] as $fmt) {
                $dt = DateTimeImmutable::createFromFormat($fmt, $raw, $tz);
                if ($dt !== false && $dt->format(ltrim($fmt, '!')) === $raw) {
                    $year = (int) $dt->format('Y');

                    return $year >= 1970 && $year <= 2100 ? $dt : null;
                }
            }

            return null;
        };

        $parts = preg_split('/\s*(?:-|–|—|\s+по\s+|\s+to\s+)\s*/u', $clean, 2);
        if (is_array($parts) && count($parts) === 2) {
            $start = $parseOne($parts[0]);
            $end = $parseOne($parts[1]);
        } else {
            $start = $parseOne($clean);
            $end = $start;
        }

        if ($start === null || $end === null || $start > $end) {
            return null;
        }

        return 'custom:'.$start->format('Ymd').'-'.$end->format('Ymd');
    }

    /**
     * Gather all project metrics and normalized transaction rows for the selected period.
     *
     * @return array<string, mixed>
     */
    private function collectStatistics(array $period): array
    {
        $from = $period['from'];
        $to = $period['to'];
        $now = $period['now'];
        $asOf = $to !== null ? min($to, $now) : $now;

        $inRange = static fn (?int $ts): bool => $ts !== null
            && ($from === null || $ts >= $from)
            && ($to === null || $ts <= $to);

        $itemLabels = $this->statsItemLabelResolver();
        $orders = $this->collectStoreStatisticsOrders($itemLabels);

        // Lifetime buyer order counts (non-refunded monetary product/course orders up to $asOf).
        $buyerOrdersUpToAsOf = [];
        $allMonetaryBuyersUpToAsOf = [];
        foreach ($orders as $order) {
            if ($order['is_donation'] || ! $order['monetary'] || $order['state'] === 'refunded') {
                continue;
            }
            if ($to !== null && $order['paid_at'] > $to) {
                continue;
            }
            if ($order['user_id'] !== null) {
                $uid = $order['user_id'];
                $buyerOrdersUpToAsOf[$uid] = ($buyerOrdersUpToAsOf[$uid] ?? 0) + 1;
                $allMonetaryBuyersUpToAsOf[$uid] = true;
            }
        }

        $buyersInPeriod = [];
        $unclaimedInPeriod = 0;
        $salesPayments = 0;
        $oneTimePayments = 0;
        $recurringPayments = 0;
        $donationsCount = 0;
        $cancelWithRefund = 0;
        $cancelWithoutRefund = 0;
        $promoOrderCount = 0;
        $promoOrderSources = [];
        $revenueByCurrency = [];
        $refundsByCurrency = [];
        $transactions = [];

        foreach ($orders as $order) {
            if ($order['state'] === 'refunded') {
                $refTs = $order['refunded_at'] ?? $order['paid_at'];
                if ($inRange($refTs)) {
                    $cancelWithRefund++;
                    if ($order['monetary'] && $order['amount'] > 0 && $order['currency'] !== '') {
                        $cur = $order['currency'];
                        $refundsByCurrency[$cur] = ($refundsByCurrency[$cur] ?? 0) + $order['amount'];
                    }
                    $transactions[] = [
                        'ts' => $refTs,
                        'kind' => 'refund',
                        'method' => $order['method'],
                        'state' => 'refunded',
                        'user_id' => $order['user_id'],
                        'item' => $order['item'],
                        'promo_code' => $order['promo_code'] ?? '',
                        'currency' => $order['currency'],
                        'amount' => $order['amount'],
                    ];
                }

                continue;
            }

            if ($order['state'] === 'revoked') {
                $revTs = $order['revoked_at'] ?? $order['paid_at'];
                if ($inRange($revTs)) {
                    $cancelWithoutRefund++;
                    $transactions[] = [
                        'ts' => $revTs,
                        'kind' => 'revoked',
                        'method' => $order['method'],
                        'state' => 'revoked',
                        'user_id' => $order['user_id'],
                        'item' => $order['item'],
                        'promo_code' => $order['promo_code'] ?? '',
                        'currency' => $order['currency'],
                        'amount' => $order['amount'],
                    ];
                }
            }

            if (! $inRange($order['paid_at'])) {
                continue;
            }

            if ($order['promo']) {
                $promoOrderCount++;
                if ($order['source'] !== '') {
                    $promoOrderSources[$order['source']] = true;
                }
            }

            if ($order['is_donation']) {
                $donationsCount++;
                if ($order['monetary'] && $order['amount'] > 0 && $order['currency'] !== '') {
                    $cur = $order['currency'];
                    $revenueByCurrency[$cur] = ($revenueByCurrency[$cur] ?? 0) + $order['amount'];
                }
                $transactions[] = [
                    'ts' => $order['paid_at'],
                    'kind' => 'donation',
                    'method' => $order['method'],
                    'state' => 'paid',
                    'user_id' => $order['user_id'],
                    'item' => $order['item'],
                    'promo_code' => '',
                    'currency' => $order['currency'],
                    'amount' => $order['amount'],
                ];

                continue;
            }

            if (! $order['monetary']) {
                continue;
            }

            $salesPayments++;
            $oneTimePayments++;
            if ($order['user_id'] !== null) {
                $buyersInPeriod[$order['user_id']] = true;
            } else {
                $unclaimedInPeriod++;
            }

            if ($order['amount'] > 0 && $order['currency'] !== '') {
                $cur = $order['currency'];
                $revenueByCurrency[$cur] = ($revenueByCurrency[$cur] ?? 0) + $order['amount'];
            }

            $transactions[] = [
                'ts' => $order['paid_at'],
                'kind' => 'sale',
                'method' => $order['method'],
                'state' => $order['state'],
                'user_id' => $order['user_id'],
                'item' => $order['item'],
                'promo_code' => $order['promo_code'] ?? '',
                'currency' => $order['currency'],
                'amount' => $order['amount'],
            ];
        }

        $firstTimeBuyers = $unclaimedInPeriod;
        $repeatBuyers = 0;
        foreach (array_keys($buyersInPeriod) as $uid) {
            if (($buyerOrdersUpToAsOf[$uid] ?? 0) >= 2) {
                $repeatBuyers++;
            } else {
                $firstTimeBuyers++;
            }
        }
        $salesCustomers = count($buyersInPeriod) + $unclaimedInPeriod;

        $telegramEvents = [];
        if ($this->project !== null) {
            $telegramEvents = $this->query(
                "SELECT event_type, COUNT(*) FROM {{read:telegram_events}}
                 WHERE event_type IN ('click', 'start') AND created_at BETWEEN ? AND ?
                 GROUP BY event_type",
                [$from ?? 0, $to ?? PHP_INT_MAX],
            )->fetchAll(\PDO::FETCH_KEY_PAIR);
        }

        // Bot visits & never-bought funnel among subscribers whose started_at falls in period.
        $subscribers = $this->query('SELECT user_id, started_at FROM {{read:subscribers}} WHERE started_at IS NOT NULL')->fetchAll();
        $visits = 0;
        $neverBought = 0;
        foreach ($subscribers as $sub) {
            $startedAt = (int) $sub['started_at'];
            if (! $inRange($startedAt)) {
                continue;
            }
            $visits++;
            $uid = (int) $sub['user_id'];
            if (! isset($allMonetaryBuyersUpToAsOf[$uid])) {
                $neverBought++;
            }
        }

        // Active clients, expired without renewal, trials, free/bot promo grants, and non-order revocations.
        $tariffsById = [];
        foreach ($this->query('SELECT id, product_id, title, kind FROM {{read:tariffs}}')->fetchAll() as $t) {
            $tariffsById[(int) $t['id']] = $t;
        }
        $subs = $this->query('SELECT user_id, product_id, tariff_id, source, started_at, expires_at, revoked FROM {{read:product_subscriptions}}')->fetchAll();
        $grants = $this->query(
            'SELECT g.user_id, g.course_id, g.source, g.expires_at, e.started_at
             FROM {{read:access_grants:g}}
             LEFT JOIN {{read:enrollments:e}} ON e.user_id = g.user_id AND e.course_id = g.course_id',
        )->fetchAll();

        $activeClientSet = [];
        $expiredFiniteUsers = [];
        $trialActivations = 0;
        $freePromoApplied = 0;
        $freePromoGrantPairs = [];

        foreach ($subs as $row) {
            $uid = (int) $row['user_id'];
            $startedAt = (int) $row['started_at'];
            $expiresAt = $row['expires_at'] !== null ? (int) $row['expires_at'] : null;
            $source = (string) $row['source'];
            $revoked = (int) $row['revoked'] === 1;
            $tariffId = $row['tariff_id'] !== null ? (int) $row['tariff_id'] : null;

            if ($revoked) {
                $isCoveredOrderSource = str_starts_with($source, 'payment:')
                    || str_starts_with($source, 'external:')
                    || str_starts_with($source, 'gift:')
                    || str_contains($source, '_order:');
                if (! $isCoveredOrderSource && $inRange($startedAt)) {
                    $cancelWithoutRefund++;
                }

                continue;
            }

            if ($startedAt <= $asOf && ($expiresAt === null || $expiresAt > $asOf)) {
                $activeClientSet[$uid] = true;
            } elseif ($expiresAt !== null && $expiresAt <= $asOf && $inRange($expiresAt)) {
                $expiredFiniteUsers[$uid] = true;
            }

            if ($inRange($startedAt)) {
                if ($tariffId !== null && ($tariffsById[$tariffId]['kind'] ?? '') === 'trial' && ! str_starts_with($source, 'test:')) {
                    $trialActivations++;
                }
                if (str_starts_with($source, 'promo:') && ! isset($promoOrderSources[$source])) {
                    $freePromoApplied++;
                    $freePromoGrantPairs[$uid.':'.$source] = true;
                }
            }
        }

        foreach ($grants as $row) {
            $uid = (int) $row['user_id'];
            $startedAt = (int) ($row['started_at'] ?? 0);
            $expiresAt = $row['expires_at'] !== null ? (int) $row['expires_at'] : null;
            $source = (string) $row['source'];

            if ($startedAt <= $asOf && ($expiresAt === null || $expiresAt > $asOf)) {
                $activeClientSet[$uid] = true;
            } elseif ($expiresAt !== null && $expiresAt <= $asOf && $inRange($expiresAt)) {
                $expiredFiniteUsers[$uid] = true;
            }

            if ($inRange($startedAt) && str_starts_with($source, 'promo:')
                && ! isset($promoOrderSources[$source])
                && ! isset($freePromoGrantPairs[$uid.':'.$source])) {
                $freePromoApplied++;
                $freePromoGrantPairs[$uid.':'.$source] = true;
            }
        }

        $notRenewed = 0;
        foreach (array_keys($expiredFiniteUsers) as $uid) {
            if (! isset($activeClientSet[$uid])) {
                $notRenewed++;
            }
        }

        usort($transactions, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        return [
            'telegram_clicks' => (int) ($telegramEvents['click'] ?? 0),
            'telegram_starts' => (int) ($telegramEvents['start'] ?? 0),
            'visits' => $visits,
            'active_clients' => count($activeClientSet),
            'first_time_buyers' => $firstTimeBuyers,
            'repeat_buyers' => $repeatBuyers,
            'not_renewed' => $notRenewed,
            'never_bought' => $neverBought,
            'trial_activations' => $trialActivations,
            'promo_applied' => $promoOrderCount + $freePromoApplied,
            'sales_customers' => $salesCustomers,
            'sales_payments' => $salesPayments,
            'one_time_payments' => $oneTimePayments,
            'recurring_payments' => $recurringPayments,
            'donations_count' => $donationsCount,
            'cancel_with_refund' => $cancelWithRefund,
            'cancel_without_refund' => $cancelWithoutRefund,
            'refund_totals' => $this->sortCurrencyTotals($refundsByCurrency),
            'revenue_totals' => $this->sortCurrencyTotals($revenueByCurrency),
            'transactions' => $transactions,
        ];
    }

    /**
     * Collect normalized transaction records across Stars, Web Checkout, Manual Pay, CryptoBot, gateways, and Donations.
     *
     * @param  callable(?int, ?int, ?int, ?string=): string  $itemLabels
     * @return list<array<string, mixed>>
     */
    private function collectStoreStatisticsOrders(callable $itemLabels): array
    {
        $records = [];

        // 1. Telegram Stars
        $starsRows = $this->query(
            'SELECT p.id, p.paid_at, p.refunded_at, o.user_id, o.course_id, o.product_id, o.tariff_id, o.stars, o.promo_id, o.promo_code
             FROM {{read:payments:p}}
             JOIN {{read:orders:o}} USING (payload)',
        )->fetchAll();
        foreach ($starsRows as $r) {
            $refundedAt = $r['refunded_at'] !== null ? (int) $r['refunded_at'] : null;
            $records[] = [
                'user_id' => (int) $r['user_id'],
                'paid_at' => (int) $r['paid_at'],
                'refunded_at' => $refundedAt,
                'revoked_at' => null,
                'state' => $refundedAt !== null ? 'refunded' : 'paid',
                'currency' => 'XTR',
                'amount' => (int) $r['stars'],
                'monetary' => (int) $r['stars'] > 0,
                'promo' => $r['promo_id'] !== null || ($r['promo_code'] ?? '') !== '',
                'promo_code' => $r['promo_code'] ?? null,
                'is_donation' => false,
                'method' => 'Telegram Stars',
                'item' => $itemLabels(
                    $r['product_id'] !== null ? (int) $r['product_id'] : null,
                    $r['tariff_id'] !== null ? (int) $r['tariff_id'] : null,
                    $r['course_id'] !== null ? (int) $r['course_id'] : null,
                ),
                'source' => 'payment:'.$r['id'],
            ];
        }

        // 2. Web Checkout orders
        $externalRows = $this->query(
            "SELECT o.id, o.course_id, o.product_id, o.tariff_id, o.course_title, o.tariff_title, o.cents, o.provider,
                    o.state, o.created_at, o.paid_at, o.claimed_by, o.promo_id, o.promo_code, c.currency
             FROM {{read:external_orders:o}}
             LEFT JOIN {{read:external_order_context:c}} ON c.order_id = o.id
             WHERE o.state IN ('paid', 'refunded', 'revoked')",
        )->fetchAll();
        foreach ($externalRows as $r) {
            $provider = (string) $r['provider'];
            if ($provider === 'test') {
                continue;
            }
            $state = (string) $r['state'];
            $paidAt = (int) ($r['paid_at'] ?? $r['created_at']);
            $cents = (int) $r['cents'];
            $isPromoFree = $provider === 'promo';
            $records[] = [
                'user_id' => $r['claimed_by'] !== null ? (int) $r['claimed_by'] : null,
                'paid_at' => $paidAt,
                'refunded_at' => $state === 'refunded' ? $paidAt : null,
                'revoked_at' => $state === 'revoked' ? $paidAt : null,
                'state' => $state,
                'currency' => $isPromoFree ? '' : strtoupper((string) ($r['currency'] ?: 'USD')),
                'amount' => $isPromoFree ? 0 : $cents,
                'monetary' => ! $isPromoFree && $cents > 0,
                'promo' => $r['promo_id'] !== null || ($r['promo_code'] ?? '') !== '' || $isPromoFree,
                'promo_code' => $r['promo_code'] ?? null,
                'is_donation' => false,
                'method' => $isPromoFree ? 'Promo' : (CheckoutService::PROVIDERS[$provider] ?? $provider),
                'item' => $itemLabels(
                    $r['product_id'] !== null ? (int) $r['product_id'] : null,
                    $r['tariff_id'] !== null ? (int) $r['tariff_id'] : null,
                    $r['course_id'] !== null ? (int) $r['course_id'] : null,
                    trim((string) $r['course_title'].((string) ($r['tariff_title'] ?? '') !== '' ? ' — '.$r['tariff_title'] : '')),
                ),
                'source' => 'external:'.$r['id'],
            ];
        }

        // 3. In-bot Manual Pay orders
        $manualRows = $this->query(
            "SELECT * FROM {{read:manual_orders}} WHERE state = 'paid'",
        )->fetchAll();
        foreach ($manualRows as $r) {
            $amount = (int) $r['amount'];
            $records[] = [
                'user_id' => (int) $r['user_id'],
                'paid_at' => (int) ($r['reviewed_at'] ?? $r['created_at']),
                'refunded_at' => null,
                'revoked_at' => null,
                'state' => 'paid',
                'currency' => strtoupper((string) $r['currency']),
                'amount' => $amount,
                'monetary' => $amount > 0,
                'promo' => $r['promo_id'] !== null || ($r['promo_code'] ?? '') !== '',
                'promo_code' => $r['promo_code'] ?? null,
                'is_donation' => false,
                'method' => (string) $r['payment_title'],
                'item' => $itemLabels((int) $r['product_id'], (int) $r['tariff_id'], null),
                'source' => 'manual_order:'.$r['id'],
            ];
        }

        // 4. In-bot CryptoBot orders
        $cryptoRows = $this->query(
            "SELECT * FROM {{read:crypto_orders}} WHERE state = 'paid'",
        )->fetchAll();
        foreach ($cryptoRows as $r) {
            $amount = (int) $r['amount'];
            $records[] = [
                'user_id' => (int) $r['user_id'],
                'paid_at' => (int) ($r['paid_at'] ?? $r['created_at']),
                'refunded_at' => null,
                'revoked_at' => null,
                'state' => 'paid',
                'currency' => strtoupper((string) $r['currency']),
                'amount' => $amount,
                'monetary' => $amount > 0,
                'promo' => $r['promo_id'] !== null || ($r['promo_code'] ?? '') !== '',
                'promo_code' => $r['promo_code'] ?? null,
                'is_donation' => false,
                'method' => (string) ($r['payment_title'] ?: 'CryptoBot'),
                'item' => $itemLabels((int) $r['product_id'], (int) $r['tariff_id'], null),
                'source' => 'crypto_order:'.$r['id'],
            ];
        }

        // 5. All 9 full-lifecycle in-bot hosted gateways
        foreach (self::STATS_PROVIDER_TABLES as $table => $defaultMethod) {
            $sourcePrefix = str_replace('_orders', '_order', $table);
            $rows = $this->query("SELECT * FROM {{read:{$table}}} WHERE state IN ('paid', 'refunded')")->fetchAll();
            foreach ($rows as $r) {
                $paidAt = (int) ($r['paid_at'] ?? $r['created_at']);
                $state = (string) $r['state'];
                $amount = (int) $r['amount'];
                $refundedAt = $state === 'refunded' ? (int) ($r['refunded_at'] ?? $paidAt) : null;
                $records[] = [
                    'user_id' => (int) $r['user_id'],
                    'paid_at' => $paidAt,
                    'refunded_at' => $refundedAt,
                    'revoked_at' => null,
                    'state' => $state,
                    'currency' => strtoupper((string) $r['currency']),
                    'amount' => $amount,
                    'monetary' => $amount > 0,
                    'promo' => $r['promo_id'] !== null || ($r['promo_code'] ?? '') !== '',
                    'promo_code' => $r['promo_code'] ?? null,
                    'is_donation' => false,
                    'method' => (string) ($r['payment_title'] ?: $defaultMethod),
                    'item' => $itemLabels((int) $r['product_id'], (int) $r['tariff_id'], null),
                    'source' => "{$sourcePrefix}:{$r['id']}",
                ];
            }
        }

        // 6. Paid and refunded donations
        $donationRows = $this->query(
            "SELECT * FROM {{read:donations}} WHERE state IN ('paid', 'refunded')",
        )->fetchAll();
        foreach ($donationRows as $r) {
            if (($r['provider'] ?? '') === 'test' || strtoupper((string) ($r['currency'] ?? '')) === 'TEST') {
                continue;
            }
            $paidAt = (int) ($r['paid_at'] ?? $r['created_at']);
            $state = (string) $r['state'];
            $amount = (int) $r['amount'];
            $cur = strtoupper((string) $r['currency']);
            $method = ($r['channel'] ?? '') === 'stars'
                ? 'Telegram Stars'
                : (CheckoutService::PROVIDERS[$r['provider']] ?? (string) $r['provider']);
            $records[] = [
                'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
                'paid_at' => $paidAt,
                'refunded_at' => $state === 'refunded' ? $paidAt : null,
                'revoked_at' => null,
                'state' => $state,
                'currency' => $cur,
                'amount' => $amount,
                'monetary' => $amount > 0,
                'promo' => false,
                'promo_code' => null,
                'is_donation' => true,
                'method' => $method,
                'item' => 'Donate',
                'source' => 'donation:'.$r['id'],
            ];
        }

        return $records;
    }

    private function statsItemLabelResolver(): callable
    {
        $products = [];
        foreach ($this->query('SELECT id, title FROM {{read:products}}')->fetchAll() as $p) {
            $products[(int) $p['id']] = (string) $p['title'];
        }
        $tariffs = [];
        foreach ($this->query('SELECT id, title FROM {{read:tariffs}}')->fetchAll() as $t) {
            $tariffs[(int) $t['id']] = (string) $t['title'];
        }
        $courses = [];
        foreach ($this->query('SELECT id, title FROM {{read:courses}}')->fetchAll() as $c) {
            $courses[(int) $c['id']] = (string) $c['title'];
        }

        return static function (?int $productId, ?int $tariffId, ?int $courseId, ?string $fallback = null) use ($products, $tariffs, $courses): string {
            if ($productId !== null && isset($products[$productId])) {
                $title = $products[$productId];
                if ($tariffId !== null && isset($tariffs[$tariffId])) {
                    return $title.' — '.$tariffs[$tariffId];
                }

                return $title;
            }
            if ($courseId !== null && isset($courses[$courseId])) {
                return $courses[$courseId];
            }

            return $fallback !== null && $fallback !== '' ? $fallback : '—';
        };
    }

    /**
     * Order currency totals deterministically (tariff currency order first, then alphabetical).
     *
     * @param  array<string, int>  $totals
     * @return array<string, int>
     */
    private function sortCurrencyTotals(array $totals): array
    {
        $order = array_flip(self::TARIFF_CURRENCIES);
        uksort($totals, static function (string $a, string $b) use ($order): int {
            $posA = $order[$a] ?? PHP_INT_MAX;
            $posB = $order[$b] ?? PHP_INT_MAX;

            return $posA !== $posB ? ($posA <=> $posB) : strcmp($a, $b);
        });

        return $totals;
    }

    private function statsHeaderPrefix(int $user): string
    {
        return $this->project !== null
            ? $this->adminUi($user, 'stats_project_line', ['name' => $this->projectTitle()])
            : '';
    }

    private function statisticsMetricGroups(array $data): array
    {
        return [
            ['stats_sec_audience', [
                ...($this->project !== null ? [
                    ['stats_lbl_telegram_clicks', $data['telegram_clicks']],
                    ['stats_lbl_telegram_starts', $data['telegram_starts']],
                    ['stats_lbl_new_subscribers', $data['visits']],
                ] : [['stats_lbl_visits', $data['visits']]]),
                ['stats_lbl_active_clients', $data['active_clients']],
                ['stats_lbl_first_buyers', $data['first_time_buyers']],
                ['stats_lbl_repeat_buyers', $data['repeat_buyers']],
                ['stats_lbl_not_renewed', $data['not_renewed']],
                ['stats_lbl_never_bought', $data['never_bought']],
            ]],
            ['stats_sec_trial', [
                ['stats_lbl_trial_activated', $data['trial_activations']],
            ]],
            ['stats_sec_promos', [
                ['stats_lbl_promo_applied', $data['promo_applied']],
            ]],
            ['stats_sec_sales', [
                ['stats_lbl_sales_customers', $data['sales_customers']],
                ['stats_lbl_sales_payments', $data['sales_payments']],
            ]],
            ['stats_sec_payments', [
                ['stats_lbl_pay_onetime', $data['one_time_payments']],
                ['stats_lbl_pay_recurring', $data['recurring_payments']],
            ]],
            ['stats_sec_donations', [
                ['stats_lbl_donations', $data['donations_count']],
            ]],
            ['stats_sec_cancellations', [
                ['stats_lbl_cancel_refund', $data['cancel_with_refund']],
                ['stats_lbl_cancel_no_refund', $data['cancel_without_refund']],
            ]],
        ];
    }

    /**
     * Format the multi-section Statistics message and compute exact UTF-16 bold/italic entities.
     *
     * @return array{0: string, 1: list<array<string, int|string>>}
     */
    private function formatStatisticsMessage(int $user, array $period, array $data): array
    {
        $text = '';
        $entities = [];
        $appendStyled = static function (string $chunk, ?string $style = null) use (&$text, &$entities): void {
            if ($chunk === '') {
                return;
            }
            if ($style !== null) {
                $entities[] = [
                    'type' => $style,
                    'offset' => TelegramApi::utf16Length($text),
                    'length' => TelegramApi::utf16Length($chunk),
                ];
            }
            $text .= $chunk;
        };

        $projectLine = $this->statsHeaderPrefix($user);
        if ($projectLine !== '') {
            $appendStyled($projectLine."\n\n");
        }

        $appendStyled($this->adminUi($user, 'stats_title'), 'bold');
        $appendStyled("\n\n".$this->adminUi($user, 'stats_intro')."\n\n");
        $appendStyled($this->adminUi($user, 'stats_period_prefix').' ');
        $appendStyled($period['label'], 'bold');

        foreach ($this->statisticsMetricGroups($data) as [$headingKey, $rows]) {
            $appendStyled("\n\n");
            $appendStyled($this->adminUi($user, $headingKey), 'bold');
            foreach ($rows as [$labelKey, $value]) {
                $appendStyled("\n— ");
                $appendStyled($this->adminUi($user, $labelKey).':', 'italic');
                $appendStyled(' '.$value);
            }
        }

        // Refunds currency breakdown
        $appendStyled("\n\n");
        $appendStyled($this->adminUi($user, 'stats_sec_refunds'), 'bold');
        if ($data['refund_totals'] === []) {
            $appendStyled("\n".$this->adminUi($user, 'stats_refunds_empty'));
        } else {
            foreach ($data['refund_totals'] as $currency => $amount) {
                $formatted = $this->formatMoneyAmount((string) $currency, (int) $amount) ?: "{$amount} {$currency}";
                $appendStyled("\n— {$formatted}");
            }
        }

        // Revenue currency breakdown
        $appendStyled("\n\n");
        $appendStyled($this->adminUi($user, 'stats_sec_revenue'), 'bold');
        if ($data['revenue_totals'] === []) {
            $appendStyled("\n".$this->adminUi($user, 'stats_revenue_empty'));
        } else {
            foreach ($data['revenue_totals'] as $currency => $amount) {
                $formatted = $this->formatMoneyAmount((string) $currency, (int) $amount) ?: "{$amount} {$currency}";
                $appendStyled("\n— {$formatted}");
            }
        }

        return [$text, $entities];
    }

    private function buildStatisticsXlsx(int $user, array $period, array $data): string
    {
        $tz = $this->storeTimezone();
        $generated = (new DateTimeImmutable('@'.$period['now']))->setTimezone($tz)->format('d.m.Y H:i T');
        $projectTitle = $this->project !== null ? $this->projectTitle() : ('@'.$this->botUsername());

        $summaryRows = [
            [$this->adminUi($user, 'stats_excel_col_section'), $this->adminUi($user, 'stats_excel_col_metric'), $this->adminUi($user, 'stats_excel_col_value')],
            [$this->adminUi($user, 'stats_excel_meta'), $this->adminUi($user, 'stats_excel_project'), $projectTitle],
            [$this->adminUi($user, 'stats_excel_meta'), $this->adminUi($user, 'stats_excel_period'), $period['label']],
            [$this->adminUi($user, 'stats_excel_meta'), $this->adminUi($user, 'stats_excel_generated'), $generated],
        ];

        foreach ($this->statisticsMetricGroups($data) as [$secKey, $rows]) {
            $secName = rtrim($this->adminUi($user, $secKey), ':');
            foreach ($rows as [$lblKey, $val]) {
                $summaryRows[] = [$secName, $this->adminUi($user, $lblKey), $val];
            }
        }

        $refundSec = rtrim($this->adminUi($user, 'stats_sec_refunds'), ':');
        if ($data['refund_totals'] === []) {
            $summaryRows[] = [$refundSec, '—', 0];
        } else {
            foreach ($data['refund_totals'] as $currency => $amount) {
                $summaryRows[] = [$refundSec, (string) $currency, $this->statsSpreadsheetNumericAmount((string) $currency, (int) $amount)];
            }
        }

        $revSec = rtrim($this->adminUi($user, 'stats_sec_revenue'), ':');
        if ($data['revenue_totals'] === []) {
            $summaryRows[] = [$revSec, '—', 0];
        } else {
            foreach ($data['revenue_totals'] as $currency => $amount) {
                $summaryRows[] = [$revSec, (string) $currency, $this->statsSpreadsheetNumericAmount((string) $currency, (int) $amount)];
            }
        }

        $txRows = [[
            $this->adminUi($user, 'stats_excel_tx_date'),
            $this->adminUi($user, 'stats_excel_tx_type'),
            $this->adminUi($user, 'stats_excel_tx_method'),
            $this->adminUi($user, 'stats_excel_tx_status'),
            $this->adminUi($user, 'stats_excel_tx_user'),
            $this->adminUi($user, 'stats_excel_tx_item'),
            $this->adminUi($user, 'stats_excel_tx_promo'),
            $this->adminUi($user, 'stats_excel_tx_amount'),
            $this->adminUi($user, 'stats_excel_tx_currency'),
        ]];
        foreach ($data['transactions'] as $tx) {
            $dateText = (new DateTimeImmutable('@'.$tx['ts']))->setTimezone($tz)->format('Y-m-d H:i:s');
            $typeLabel = $this->adminUi($user, 'stats_tx_kind_'.$tx['kind']);
            $statusLabel = $this->externalState($user, $tx['state']);
            $itemLabel = $tx['kind'] === 'donation' ? $this->adminUi($user, 'stats_tx_kind_donation') : (string) $tx['item'];
            $txRows[] = [
                $dateText,
                $typeLabel,
                (string) $tx['method'],
                $statusLabel,
                $tx['user_id'] !== null ? (string) $tx['user_id'] : '—',
                $itemLabel,
                (string) ($tx['promo_code'] ?: '—'),
                $this->statsSpreadsheetNumericAmount((string) $tx['currency'], (int) $tx['amount']),
                (string) ($tx['currency'] ?: '—'),
            ];
        }

        return SimpleXlsx::fromSheets([
            ['name' => $this->adminUi($user, 'stats_excel_sheet_summary'), 'rows' => $summaryRows],
            ['name' => $this->adminUi($user, 'stats_excel_sheet_tx'), 'rows' => $txRows],
        ]);
    }

    private function statsSpreadsheetNumericAmount(string $currency, int $amount): int|float
    {
        if ($currency === '' || $currency === 'XTR') {
            return $amount;
        }
        if ($amount % 100 === 0) {
            return intdiv($amount, 100);
        }

        return round($amount / 100, 2);
    }
}
