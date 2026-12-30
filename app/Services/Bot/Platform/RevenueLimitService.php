<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\CurrencyConverter;
use App\Services\Bot\Persistence\StoreDatabase;
use App\Services\Bot\Telegram\TelegramApi;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Centralized platform subscription plans, monthly USD revenue limits, FX snapshots,
 * atomic reservations, threshold notifications, and admin audit trail.
 *
 * The source of truth for plans is `bot_platform_plans`; the source of truth for revenue
 * is confirmed rows in `bot_platform_revenue_transactions`.
 */
final class RevenueLimitService
{
    public const DEFAULT_RESERVATION_TTL = 3600;

    public const DEFAULT_PLAN_SLUG = 'free';

    /** Calculate calendar month end matching activation day (e.g. Jan 15 -> Feb 15). */
    public static function addOneBillingMonth(int $timestamp): int
    {
        $dt = (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('UTC'));
        $year = (int) $dt->format('Y');
        $month = (int) $dt->format('n') + 1;
        if ($month > 12) {
            $month = 1;
            $year++;
        }
        $day = (int) $dt->format('j');
        $daysInTarget = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), new DateTimeZone('UTC')))->format('t');
        $clampedDay = min($day, $daysInTarget);

        return (new DateTimeImmutable(
            sprintf('%04d-%02d-%02d %s', $year, $month, $clampedDay, $dt->format('H:i:s')),
            new DateTimeZone('UTC'),
        ))->getTimestamp();
    }

    public static function formatUsd(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);

        return ($negative ? '-' : '').'$'.number_format($abs / 100, 2, '.', ',');
    }

    public static function formatUsdShort(int $cents): string
    {
        if ($cents % 100 === 0) {
            return '$'.number_format(intdiv($cents, 100), 0, '.', ',');
        }

        return self::formatUsd($cents);
    }

    /** @return list<array<string, mixed>> */
    public static function plans(bool $onlyActive = false): array
    {
        $db = StoreDatabase::platform();
        $sql = $onlyActive
            ? 'SELECT * FROM bot_platform_plans WHERE is_active = 1 ORDER BY sort_order, id'
            : 'SELECT * FROM bot_platform_plans ORDER BY sort_order, id';

        return $db->query($sql)->fetchAll();
    }

    public static function planById(int $planId): ?array
    {
        $row = StoreDatabase::platform()->query(
            'SELECT * FROM bot_platform_plans WHERE id = ?',
            [$planId],
        )->fetch();

        return $row ?: null;
    }

    public static function planBySlug(string $slug): ?array
    {
        $row = StoreDatabase::platform()->query(
            'SELECT * FROM bot_platform_plans WHERE slug = ?',
            [strtolower(trim($slug))],
        )->fetch();

        return $row ?: null;
    }

    public static function ownerForStore(int $storeId): ?int
    {
        if ($storeId <= 0) {
            return null;
        }
        $owner = StoreDatabase::platform()->query(
            'SELECT user_id FROM bot_project_owners WHERE project_id = ? LIMIT 1',
            [$storeId],
        )->fetchColumn();

        return $owner !== false ? (int) $owner : null;
    }

    /** Ensure a seller account has a subscription row (defaults to active Launch plan). */
    public static function ensureSubscription(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $sub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE user_id = ?', [$userId])->fetch();
        if (! $sub) {
            $defaultSlug = (string) config('bot.default_plan_slug', self::DEFAULT_PLAN_SLUG);
            $plan = self::planBySlug($defaultSlug) ?? self::planBySlug(self::DEFAULT_PLAN_SLUG) ?? (self::plans()[0] ?? null);
            if ($plan === null) {
                throw new \RuntimeException('Platform plans are not seeded.');
            }
            $periodEnd = self::addOneBillingMonth($now);
            $db->query(
                'INSERT OR IGNORE INTO bot_platform_subscriptions
                    (user_id, plan_id, pending_plan_id, status, price_cents, currency, custom_revenue_limit_cents, custom_is_unlimited, period_start, period_end, auto_renew, created_at, updated_at)
                 VALUES (?, ?, NULL, ?, ?, ?, NULL, NULL, ?, ?, 0, ?, ?)',
                [$userId, (int) $plan['id'], 'active', (int) $plan['monthly_price_cents'], (string) $plan['currency'], $now, $periodEnd, $now, $now],
            );
            $sub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE user_id = ?', [$userId])->fetch();
            if ($sub) {
                self::ensurePeriodRow($sub, $now);
                self::logPlanChange(
                    $userId,
                    null,
                    'subscribe',
                    null,
                    (int) $plan['id'],
                    null,
                    $plan['is_unlimited'] ? null : (int) $plan['monthly_revenue_limit_cents'],
                    'Initial subscription',
                    $now,
                );
            }
        }

        $sub = self::rolloverPeriodIfNeeded($sub, $now);
        WalletService::ensureWallet($userId, $now);

        return $sub;
    }

    /** Advance billing period when expired, applying any scheduled downgrade and preserving history. */
    public static function rolloverPeriodIfNeeded(array $sub, ?int $now = null): array
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $periodStart = (int) $sub['period_start'];
        $periodEnd = (int) $sub['period_end'];
        if ($now < $periodEnd) {
            self::ensurePeriodRow($sub, $now);

            return $sub;
        }

        $oldPlanId = (int) $sub['plan_id'];
        $newPlanId = $oldPlanId;
        $newPrice = (int) $sub['price_cents'];
        $pendingPlanId = $sub['pending_plan_id'] !== null ? (int) $sub['pending_plan_id'] : null;
        if ($pendingPlanId !== null && $pendingPlan = self::planById($pendingPlanId)) {
            $newPlanId = (int) $pendingPlan['id'];
            $newPrice = (int) $pendingPlan['monthly_price_cents'];
        }

        while ($now >= $periodEnd) {
            $periodStart = $periodEnd;
            $periodEnd = self::addOneBillingMonth($periodStart);
        }

        $db->query(
            'UPDATE bot_platform_subscriptions
             SET plan_id = ?, pending_plan_id = NULL, price_cents = ?, period_start = ?, period_end = ?, updated_at = ?
             WHERE id = ?',
            [$newPlanId, $newPrice, $periodStart, $periodEnd, $now, (int) $sub['id']],
        );

        $updated = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
        self::ensurePeriodRow($updated, $now);

        if ($pendingPlanId !== null && $newPlanId !== $oldPlanId) {
            $oldPlan = self::planById($oldPlanId);
            $newPlan = self::planById($newPlanId);
            self::logPlanChange(
                (int) $sub['user_id'],
                null,
                'downgrade_applied',
                $oldPlanId,
                $newPlanId,
                $oldPlan && ! $oldPlan['is_unlimited'] ? (int) $oldPlan['monthly_revenue_limit_cents'] : null,
                $newPlan && ! $newPlan['is_unlimited'] ? (int) $newPlan['monthly_revenue_limit_cents'] : null,
                'Scheduled downgrade applied on billing period reset',
                $now,
            );
        } else {
            self::logPlanChange((int) $sub['user_id'], null, 'period_reset', $oldPlanId, $newPlanId, null, null, null, $now);
        }

        return $updated;
    }

    public static function ensurePeriodRow(array $sub, ?int $now = null): array
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $userId = (int) $sub['user_id'];
        $start = (int) $sub['period_start'];
        $end = (int) $sub['period_end'];
        $row = $db->query(
            'SELECT * FROM bot_platform_revenue_periods WHERE user_id = ? AND period_start = ? AND period_end = ?',
            [$userId, $start, $end],
        )->fetch();
        if (! $row) {
            $db->query(
                'INSERT OR IGNORE INTO bot_platform_revenue_periods
                    (user_id, subscription_id, period_start, period_end, revenue_usd_cents, reserved_revenue_usd_cents, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 0, 0, ?, ?)',
                [$userId, (int) $sub['id'], $start, $end, $now, $now],
            );
            $row = $db->query(
                'SELECT * FROM bot_platform_revenue_periods WHERE user_id = ? AND period_start = ? AND period_end = ?',
                [$userId, $start, $end],
            )->fetch();
        }

        return $row;
    }

    /** Returns effective monthly limit in USD cents, or null when unlimited. */
    public static function effectiveLimitCents(array $sub, ?array $plan = null): ?int
    {
        if ($sub['custom_is_unlimited'] !== null && (int) $sub['custom_is_unlimited'] === 1) {
            return null;
        }
        if ($sub['custom_revenue_limit_cents'] !== null) {
            return max(0, (int) $sub['custom_revenue_limit_cents']);
        }
        $plan ??= self::planById((int) $sub['plan_id']);
        if ($plan === null || (int) $plan['is_unlimited'] === 1 || $plan['monthly_revenue_limit_cents'] === null) {
            return null;
        }

        return max(0, (int) $plan['monthly_revenue_limit_cents']);
    }

    /**
     * Convert an integer minor-unit amount (or whole Stars for XTR) to USD cents using exact stored FX rates.
     * Never invents arbitrary fallback rates; returns null when the rate is unavailable.
     *
     * @return array{usd_cents: int, rate_per_usd: string, fetched_at: int}|null
     */
    public static function convertToUsd(int $minorAmount, string $currency, ?int $now = null): ?array
    {
        $now ??= time();
        $code = strtoupper(trim($currency));
        if ($minorAmount < 0 || $code === '') {
            return null;
        }
        if ($code === 'FREE' || $minorAmount === 0) {
            return ['usd_cents' => 0, 'rate_per_usd' => '1.0000000000', 'fetched_at' => $now];
        }
        if ($code === 'USD') {
            return ['usd_cents' => $minorAmount, 'rate_per_usd' => '1.0000000000', 'fetched_at' => $now];
        }
        if ($code === 'XTR') {
            $rateX1000 = CurrencyConverter::starsUsdRateX1000();
            // $rateX1000 = USD cents per 1000 Stars => usd_cents = round(stars * rateX1000 / 1000)
            $usdCents = intdiv($minorAmount * $rateX1000 + 500, 1000);
            $starsPerUsd = 100000.0 / max(1, $rateX1000);

            return [
                'usd_cents' => $usdCents,
                'rate_per_usd' => number_format($starsPerUsd, 10, '.', ''),
                'fetched_at' => $now,
            ];
        }

        $row = StoreDatabase::platform()->query(
            'SELECT rate_per_usd, updated_at FROM bot_currency_rates WHERE code = ?',
            [$code],
        )->fetch();
        if (! $row || ! is_numeric($row['rate_per_usd'])) {
            return null;
        }
        $rateStr = (string) $row['rate_per_usd'];
        $rateFloat = (float) $rateStr;
        if ($rateFloat <= 0.0 || ! is_finite($rateFloat)) {
            return null;
        }

        // Convert using bcmath when available to avoid binary float drift.
        if (function_exists('bcdiv')) {
            $exact = bcdiv((string) $minorAmount, $rateStr, 6);
            $parts = explode('.', $exact);
            $intPart = (int) $parts[0];
            $frac = str_pad($parts[1] ?? '0', 6, '0');
            $usdCents = $intPart + ((int) $frac >= 500000 ? 1 : 0);
        } else {
            $usdCents = (int) round(((float) $minorAmount) / $rateFloat);
        }

        return [
            'usd_cents' => max(0, $usdCents),
            'rate_per_usd' => number_format($rateFloat, 10, '.', ''),
            'fetched_at' => (int) ($row['updated_at'] ?? $now),
        ];
    }

    /** Release expired reserved transactions and free their reserved volume. */
    public static function releaseExpiredReservations(?int $now = null): int
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $expired = $db->query(
            "SELECT * FROM bot_platform_revenue_transactions WHERE status = 'reserved' AND reserved_expires_at IS NOT NULL AND reserved_expires_at <= ?",
            [$now],
        )->fetchAll();
        $count = 0;
        foreach ($expired as $tx) {
            $updated = $db->query(
                "UPDATE bot_platform_revenue_transactions SET status = 'released', updated_at = ? WHERE id = ? AND status = 'reserved'",
                [$now, (int) $tx['id']],
            )->rowCount();
            if ($updated > 0 && $tx['period_id'] !== null && $tx['usd_cents'] !== null) {
                $db->query(
                    'UPDATE bot_platform_revenue_periods
                     SET reserved_revenue_usd_cents = CASE WHEN reserved_revenue_usd_cents >= ? THEN reserved_revenue_usd_cents - ? ELSE 0 END,
                         updated_at = ?
                     WHERE id = ?',
                    [(int) $tx['usd_cents'], (int) $tx['usd_cents'], $now, (int) $tx['period_id']],
                );
                $count++;
            }
        }

        return $count;
    }

    /**
     * Atomically verify subscription & monthly limit and reserve the payment amount in USD cents.
     *
     * @return array{allowed: bool, reason: ?string, owner_id: ?int, usd_cents: ?int, tx_id: ?int}
     */
    public static function checkAndReserve(
        int $storeId,
        string $sourceType,
        string $sourceId,
        int $minorAmount,
        string $currency,
        int $ttlSeconds = self::DEFAULT_RESERVATION_TTL,
        ?int $now = null,
    ): array {
        if ($minorAmount <= 0 || strtoupper(trim($currency)) === 'FREE') {
            return ['allowed' => true, 'reason' => null, 'owner_id' => null, 'usd_cents' => 0, 'tx_id' => null];
        }
        $ownerId = self::ownerForStore($storeId);
        if ($ownerId === null) {
            // Platform main bot (store_id = 0) or store without owner is never capped.
            return ['allowed' => true, 'reason' => 'no_owner', 'owner_id' => null, 'usd_cents' => null, 'tx_id' => null];
        }

        $now ??= time();
        $result = DB::transaction(function () use ($ownerId, $storeId, $sourceType, $sourceId, $minorAmount, $currency, $ttlSeconds, $now): array {
            $db = StoreDatabase::platform();
            $existing = $db->query(
                'SELECT * FROM bot_platform_revenue_transactions WHERE store_id = ? AND source_type = ? AND source_id = ?',
                [$storeId, $sourceType, $sourceId],
            )->fetch();
            if ($existing) {
                $allowed = in_array($existing['status'], ['reserved', 'paid'], true);

                return [
                    'allowed' => $allowed,
                    'reason' => $allowed ? null : 'duplicate_closed',
                    'owner_id' => $ownerId,
                    'usd_cents' => $existing['usd_cents'] !== null ? (int) $existing['usd_cents'] : null,
                    'tx_id' => (int) $existing['id'],
                ];
            }

            $sub = self::ensureSubscription($ownerId, $now);
            if (! in_array($sub['status'], ['active', 'past_due'], true) || WalletService::getDebt($ownerId) > 0) {
                return ['allowed' => false, 'reason' => 'inactive_subscription', 'owner_id' => $ownerId, 'usd_cents' => null, 'tx_id' => null];
            }

            self::releaseExpiredReservations($now);
            $period = self::ensurePeriodRow($sub, $now);
            $fx = self::convertToUsd($minorAmount, $currency, $now);
            if ($fx === null) {
                Log::warning('RevenueLimitService: FX rate unavailable, blocking reservation safely', [
                    'store_id' => $storeId,
                    'owner_id' => $ownerId,
                    'currency' => $currency,
                    'source' => "{$sourceType}:{$sourceId}",
                ]);

                return ['allowed' => false, 'reason' => 'fx_unavailable', 'owner_id' => $ownerId, 'usd_cents' => null, 'tx_id' => null];
            }

            $limitCents = self::effectiveLimitCents($sub);
            $usedCents = (int) $period['revenue_usd_cents'] + (int) $period['reserved_revenue_usd_cents'];
            if ($limitCents !== null && ($usedCents + $fx['usd_cents']) > $limitCents) {
                return [
                    'allowed' => false,
                    'reason' => 'limit_exceeded',
                    'owner_id' => $ownerId,
                    'usd_cents' => $fx['usd_cents'],
                    'tx_id' => null,
                    'limit_cents' => $limitCents,
                    'used_cents' => $usedCents,
                ];
            }

            $db->query(
                'INSERT INTO bot_platform_revenue_transactions
                    (user_id, store_id, subscription_id, period_id, source_type, source_id, original_amount_minor, original_currency, fx_rate_per_usd, usd_cents, rate_fetched_at, status, reserved_expires_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $ownerId,
                    $storeId,
                    (int) $sub['id'],
                    (int) $period['id'],
                    $sourceType,
                    $sourceId,
                    $minorAmount,
                    strtoupper(trim($currency)),
                    $fx['rate_per_usd'],
                    $fx['usd_cents'],
                    $fx['fetched_at'],
                    'reserved',
                    $ttlSeconds > 0 ? $now + $ttlSeconds : null,
                    $now,
                    $now,
                ],
            );
            $txId = (int) $db->lastInsertId();
            $db->query(
                'UPDATE bot_platform_revenue_periods SET reserved_revenue_usd_cents = reserved_revenue_usd_cents + ?, updated_at = ? WHERE id = ?',
                [$fx['usd_cents'], $now, (int) $period['id']],
            );

            return ['allowed' => true, 'reason' => null, 'owner_id' => $ownerId, 'usd_cents' => $fx['usd_cents'], 'tx_id' => $txId];
        });

        if (! $result['allowed'] && ($result['reason'] ?? null) === 'limit_exceeded') {
            self::notifyBlockedAttempt($ownerId, (int) ($result['used_cents'] ?? 0), (int) ($result['limit_cents'] ?? 0), (int) ($result['usd_cents'] ?? 0));
        }

        return $result;
    }

    /**
     * Check if a payment could fit within the owner's remaining limit without creating a reservation.
     */
    public static function canAcceptAmount(int $storeId, int $minorAmount, string $currency, ?int $now = null): array
    {
        if ($minorAmount <= 0 || strtoupper(trim($currency)) === 'FREE') {
            return ['allowed' => true, 'reason' => null];
        }
        $ownerId = self::ownerForStore($storeId);
        if ($ownerId === null) {
            return ['allowed' => true, 'reason' => 'no_owner'];
        }
        $now ??= time();
        $sub = self::ensureSubscription($ownerId, $now);
        if (! in_array($sub['status'], ['active', 'past_due'], true) || WalletService::getDebt($ownerId) > 0) {
            return ['allowed' => false, 'reason' => 'inactive_subscription'];
        }
        self::releaseExpiredReservations($now);
        $period = self::ensurePeriodRow($sub, $now);
        $fx = self::convertToUsd($minorAmount, $currency, $now);
        if ($fx === null) {
            return ['allowed' => false, 'reason' => 'fx_unavailable'];
        }
        $limitCents = self::effectiveLimitCents($sub);
        $usedCents = (int) $period['revenue_usd_cents'] + (int) $period['reserved_revenue_usd_cents'];
        if ($limitCents !== null && ($usedCents + $fx['usd_cents']) > $limitCents) {
            return ['allowed' => false, 'reason' => 'limit_exceeded'];
        }

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * Record a confirmed paid transaction. Idempotent and NEVER rejects an already-charged payment.
     */
    public static function recordPaid(
        int $storeId,
        string $sourceType,
        string $sourceId,
        int $minorAmount,
        string $currency,
        ?int $paidAt = null,
    ): void {
        if ($minorAmount <= 0 || strtoupper(trim($currency)) === 'FREE') {
            return;
        }
        $ownerId = self::ownerForStore($storeId);
        if ($ownerId === null) {
            return;
        }
        $now = $paidAt ?? time();
        $shouldNotify = false;

        DB::transaction(function () use ($ownerId, $storeId, $sourceType, $sourceId, $minorAmount, $currency, $now, &$shouldNotify): void {
            $db = StoreDatabase::platform();
            $existing = $db->query(
                'SELECT * FROM bot_platform_revenue_transactions WHERE store_id = ? AND source_type = ? AND source_id = ?',
                [$storeId, $sourceType, $sourceId],
            )->fetch();

            if ($existing) {
                if (in_array($existing['status'], ['paid', 'refunded'], true)) {
                    return; // Webhook idempotency: already accounted for.
                }
                $wasReserved = $existing['status'] === 'reserved';
                $usdCents = $existing['usd_cents'] !== null ? (int) $existing['usd_cents'] : null;
                $periodId = $existing['period_id'] !== null ? (int) $existing['period_id'] : null;

                // Move released/expired transactions into current active period if needed.
                if (! $wasReserved || $periodId === null) {
                    $sub = self::ensureSubscription($ownerId, $now);
                    $period = self::ensurePeriodRow($sub, $now);
                    $periodId = (int) $period['id'];
                }
                if ($usdCents === null) {
                    $fx = self::convertToUsd($minorAmount, $currency, $now);
                    $usdCents = $fx['usd_cents'] ?? null;
                }

                $db->query(
                    "UPDATE bot_platform_revenue_transactions
                     SET status = 'paid', period_id = ?, usd_cents = COALESCE(?, usd_cents), paid_at = ?, reserved_expires_at = NULL, updated_at = ?
                     WHERE id = ?",
                    [$periodId, $usdCents, $now, $now, (int) $existing['id']],
                );

                if ($usdCents !== null && $periodId !== null) {
                    if ($wasReserved) {
                        $db->query(
                            'UPDATE bot_platform_revenue_periods
                             SET reserved_revenue_usd_cents = CASE WHEN reserved_revenue_usd_cents >= ? THEN reserved_revenue_usd_cents - ? ELSE 0 END,
                                 revenue_usd_cents = revenue_usd_cents + ?,
                                 updated_at = ?
                             WHERE id = ?',
                            [$usdCents, $usdCents, $usdCents, $now, $periodId],
                        );
                    } else {
                        $db->query(
                            'UPDATE bot_platform_revenue_periods SET revenue_usd_cents = revenue_usd_cents + ?, updated_at = ? WHERE id = ?',
                            [$usdCents, $now, $periodId],
                        );
                    }
                    $shouldNotify = true;
                }

                return;
            }

            // No prior reservation (e.g. recurring auto-renewal or late webhook): record at current FX rate.
            $sub = self::ensureSubscription($ownerId, $now);
            $period = self::ensurePeriodRow($sub, $now);
            $fx = self::convertToUsd($minorAmount, $currency, $now);
            if ($fx === null) {
                Log::error('RevenueLimitService: confirmed payment missing FX rate; logged without arbitrary conversion', [
                    'store_id' => $storeId,
                    'owner_id' => $ownerId,
                    'currency' => $currency,
                    'amount' => $minorAmount,
                    'source' => "{$sourceType}:{$sourceId}",
                ]);
            }

            $db->query(
                'INSERT INTO bot_platform_revenue_transactions
                    (user_id, store_id, subscription_id, period_id, source_type, source_id, original_amount_minor, original_currency, fx_rate_per_usd, usd_cents, rate_fetched_at, status, paid_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $ownerId,
                    $storeId,
                    (int) $sub['id'],
                    (int) $period['id'],
                    $sourceType,
                    $sourceId,
                    $minorAmount,
                    strtoupper(trim($currency)),
                    $fx['rate_per_usd'] ?? null,
                    $fx['usd_cents'] ?? null,
                    $fx['fetched_at'] ?? null,
                    'paid',
                    $now,
                    $now,
                    $now,
                ],
            );

            if ($fx !== null) {
                $db->query(
                    'UPDATE bot_platform_revenue_periods SET revenue_usd_cents = revenue_usd_cents + ?, updated_at = ? WHERE id = ?',
                    [$fx['usd_cents'], $now, (int) $period['id']],
                );
                $shouldNotify = true;
            }
        });

        if ($shouldNotify) {
            self::evaluateAndSendNotifications($ownerId, $now);
        }
    }

    /** Release a reservation when an order expires or is cancelled before payment. */
    public static function releaseReservation(int $storeId, string $sourceType, string $sourceId, ?int $now = null): void
    {
        $now ??= time();
        DB::transaction(function () use ($storeId, $sourceType, $sourceId, $now): void {
            $db = StoreDatabase::platform();
            $tx = $db->query(
                "SELECT * FROM bot_platform_revenue_transactions WHERE store_id = ? AND source_type = ? AND source_id = ? AND status = 'reserved'",
                [$storeId, $sourceType, $sourceId],
            )->fetch();
            if (! $tx) {
                return;
            }
            $updated = $db->query(
                "UPDATE bot_platform_revenue_transactions SET status = 'released', updated_at = ? WHERE id = ? AND status = 'reserved'",
                [$now, (int) $tx['id']],
            )->rowCount();
            if ($updated > 0 && $tx['period_id'] !== null && $tx['usd_cents'] !== null) {
                $db->query(
                    'UPDATE bot_platform_revenue_periods
                     SET reserved_revenue_usd_cents = CASE WHEN reserved_revenue_usd_cents >= ? THEN reserved_revenue_usd_cents - ? ELSE 0 END,
                         updated_at = ?
                     WHERE id = ?',
                    [(int) $tx['usd_cents'], (int) $tx['usd_cents'], $now, (int) $tx['period_id']],
                );
            }
        });
    }

    /** Record a payment-system-confirmed refund, reducing revenue only within that transaction's billing period. */
    public static function recordRefund(int $storeId, string $sourceType, string $sourceId, ?int $refundedAt = null): void
    {
        $now = $refundedAt ?? time();
        DB::transaction(function () use ($storeId, $sourceType, $sourceId, $now): void {
            $db = StoreDatabase::platform();
            $tx = $db->query(
                "SELECT * FROM bot_platform_revenue_transactions WHERE store_id = ? AND source_type = ? AND source_id = ? AND status = 'paid'",
                [$storeId, $sourceType, $sourceId],
            )->fetch();
            if (! $tx) {
                return;
            }
            $updated = $db->query(
                "UPDATE bot_platform_revenue_transactions SET status = 'refunded', refunded_at = ?, updated_at = ? WHERE id = ? AND status = 'paid'",
                [$now, $now, (int) $tx['id']],
            )->rowCount();
            if ($updated > 0 && $tx['period_id'] !== null && $tx['usd_cents'] !== null) {
                $db->query(
                    'UPDATE bot_platform_revenue_periods
                     SET revenue_usd_cents = CASE WHEN revenue_usd_cents >= ? THEN revenue_usd_cents - ? ELSE 0 END,
                         updated_at = ?
                     WHERE id = ?',
                    [(int) $tx['usd_cents'], (int) $tx['usd_cents'], $now, (int) $tx['period_id']],
                );
            }
        });
    }

    /** Reconcile a period's cached totals against confirmed transactions (source of truth). */
    public static function reconcilePeriod(int $periodId, bool $repair = false): array
    {
        $db = StoreDatabase::platform();
        $period = $db->query('SELECT * FROM bot_platform_revenue_periods WHERE id = ?', [$periodId])->fetch();
        if (! $period) {
            return ['ok' => false, 'error' => 'period_not_found'];
        }
        $paidSum = (int) $db->query(
            "SELECT COALESCE(SUM(usd_cents), 0) FROM bot_platform_revenue_transactions WHERE period_id = ? AND status = 'paid'",
            [$periodId],
        )->fetchColumn();
        $reservedSum = (int) $db->query(
            "SELECT COALESCE(SUM(usd_cents), 0) FROM bot_platform_revenue_transactions WHERE period_id = ? AND status = 'reserved'",
            [$periodId],
        )->fetchColumn();
        $cachedPaid = (int) $period['revenue_usd_cents'];
        $cachedReserved = (int) $period['reserved_revenue_usd_cents'];
        $drift = $paidSum !== $cachedPaid || $reservedSum !== $cachedReserved;
        if ($repair && $drift) {
            $db->query(
                'UPDATE bot_platform_revenue_periods SET revenue_usd_cents = ?, reserved_revenue_usd_cents = ?, updated_at = ? WHERE id = ?',
                [$paidSum, $reservedSum, time(), $periodId],
            );
        }

        return [
            'ok' => true,
            'drift' => $drift,
            'cached_paid' => $cachedPaid,
            'actual_paid' => $paidSum,
            'cached_reserved' => $cachedReserved,
            'actual_reserved' => $reservedSum,
        ];
    }

    /** Upgrade immediately, keeping accumulated revenue and recalculating notification flags. */
    public static function upgradePlan(int $userId, int $newPlanId, ?int $actorId = null, ?string $note = null, ?int $now = null): array
    {
        $now ??= time();
        $newPlan = self::planById($newPlanId);
        if ($newPlan === null) {
            return ['ok' => false, 'error' => 'plan_not_found'];
        }
        $sub = self::ensureSubscription($userId, $now);
        $oldPlanId = (int) $sub['plan_id'];
        $oldLimit = self::effectiveLimitCents($sub);

        $db = StoreDatabase::platform();
        $db->query(
            'UPDATE bot_platform_subscriptions
             SET plan_id = ?, pending_plan_id = NULL, price_cents = ?, status = ?, updated_at = ?
             WHERE id = ?',
            [(int) $newPlan['id'], (int) $newPlan['monthly_price_cents'], 'active', $now, (int) $sub['id']],
        );
        $updatedSub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
        $newLimit = self::effectiveLimitCents($updatedSub, $newPlan);
        self::recalculateNotificationFlags($updatedSub, $now);
        self::logPlanChange(
            $userId,
            $actorId ?? $userId,
            $actorId !== null && $actorId !== $userId ? 'admin_plan' : 'upgrade',
            $oldPlanId,
            (int) $newPlan['id'],
            $oldLimit,
            $newLimit,
            $note,
            $now,
        );

        if ($actorId === null || $actorId === $userId) {
            AdminNotificationSettings::notifyAdmins(AdminNotificationSettings::TYPE_SUBSCRIPTION_PURCHASE, [
                'user_id' => (string) $userId,
                'plan' => (string) $newPlan['name'],
                'price' => self::formatUsdShort((int) $newPlan['monthly_price_cents']),
            ]);
        }

        return ['ok' => true, 'subscription' => $updatedSub, 'plan' => $newPlan];
    }

    /** Schedule a downgrade to take effect at the end of the current paid period. */
    public static function scheduleDowngrade(int $userId, int $newPlanId, ?int $actorId = null, ?string $note = null, ?int $now = null): array
    {
        $now ??= time();
        $newPlan = self::planById($newPlanId);
        if ($newPlan === null) {
            return ['ok' => false, 'error' => 'plan_not_found'];
        }
        $sub = self::ensureSubscription($userId, $now);
        $oldPlanId = (int) $sub['plan_id'];
        $oldLimit = self::effectiveLimitCents($sub);
        $newLimit = (int) $newPlan['is_unlimited'] === 1 ? null : (int) $newPlan['monthly_revenue_limit_cents'];

        StoreDatabase::platform()->query(
            'UPDATE bot_platform_subscriptions SET pending_plan_id = ?, updated_at = ? WHERE id = ?',
            [(int) $newPlan['id'], $now, (int) $sub['id']],
        );
        self::logPlanChange(
            $userId,
            $actorId ?? $userId,
            'downgrade_scheduled',
            $oldPlanId,
            (int) $newPlan['id'],
            $oldLimit,
            $newLimit,
            $note,
            $now,
        );

        return ['ok' => true, 'effective_at' => (int) $sub['period_end'], 'plan' => $newPlan];
    }

    /** Set or clear an admin custom monthly limit override with full audit trail. */
    public static function setCustomLimit(int $userId, ?int $limitCents, ?bool $isUnlimited, int $adminId, ?string $note = null, ?int $now = null): void
    {
        $now ??= time();
        $sub = self::ensureSubscription($userId, $now);
        $oldLimit = self::effectiveLimitCents($sub);
        $db = StoreDatabase::platform();
        $db->query(
            'UPDATE bot_platform_subscriptions SET custom_revenue_limit_cents = ?, custom_is_unlimited = ?, updated_at = ? WHERE id = ?',
            [
                $isUnlimited === true ? null : $limitCents,
                $isUnlimited === null ? null : ($isUnlimited ? 1 : 0),
                $now,
                (int) $sub['id'],
            ],
        );
        $updated = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
        $newLimit = self::effectiveLimitCents($updated);
        self::recalculateNotificationFlags($updated, $now);
        self::logPlanChange($userId, $adminId, 'admin_limit', (int) $sub['plan_id'], (int) $sub['plan_id'], $oldLimit, $newLimit, $note, $now);
    }

    /** Reset notification flags for thresholds that are no longer reached under a new limit. */
    public static function recalculateNotificationFlags(array $sub, ?int $now = null): void
    {
        $now ??= time();
        $period = self::ensurePeriodRow($sub, $now);
        $limit = self::effectiveLimitCents($sub);
        $revenue = (int) $period['revenue_usd_cents'];

        if ($limit === null) {
            StoreDatabase::platform()->query(
                'UPDATE bot_platform_revenue_periods SET notified_70_at = NULL, notified_90_at = NULL, notified_100_at = NULL, updated_at = ? WHERE id = ?',
                [$now, (int) $period['id']],
            );

            return;
        }
        $pct = $limit > 0 ? ($revenue * 100.0 / $limit) : 100.0;
        $n70 = $pct >= 70.0 ? $period['notified_70_at'] : null;
        $n90 = $pct >= 90.0 ? $period['notified_90_at'] : null;
        $n100 = $pct >= 100.0 ? $period['notified_100_at'] : null;
        StoreDatabase::platform()->query(
            'UPDATE bot_platform_revenue_periods SET notified_70_at = ?, notified_90_at = ?, notified_100_at = ?, updated_at = ? WHERE id = ?',
            [$n70, $n90, $n100, $now, (int) $period['id']],
        );
    }

    /** Check and send 70%, 90%, and 100% threshold notifications once per billing period. */
    public static function evaluateAndSendNotifications(int $userId, ?int $now = null): void
    {
        $now ??= time();
        $sub = self::ensureSubscription($userId, $now);
        $limit = self::effectiveLimitCents($sub);
        if ($limit === null || $limit <= 0) {
            return;
        }
        $period = self::ensurePeriodRow($sub, $now);
        $revenue = (int) $period['revenue_usd_cents'];
        $pct = ($revenue * 100.0) / $limit;
        $db = StoreDatabase::platform();
        $locale = self::ownerLocale($userId);

        $thresholds = [
            [100, 'notified_100_at', 'rev_notify_100', [
                [['text' => BotLocale::adminText($locale, 'btn_rev_upgrade'), 'callback_data' => 'rev_upgrade']],
                [['text' => BotLocale::adminText($locale, 'btn_rev_my_sub'), 'callback_data' => 'acc_subscription']],
            ]],
            [90, 'notified_90_at', 'rev_notify_90', [
                [['text' => BotLocale::adminText($locale, 'btn_rev_upgrade'), 'callback_data' => 'rev_upgrade']],
            ]],
            [70, 'notified_70_at', 'rev_notify_70', []],
        ];

        foreach ($thresholds as [$level, $column, $textKey, $buttons]) {
            if ($pct < $level || $period[$column] !== null) {
                continue;
            }
            $updated = $db->query(
                "UPDATE bot_platform_revenue_periods SET {$column} = ?, updated_at = ? WHERE id = ? AND {$column} IS NULL",
                [$now, $now, (int) $period['id']],
            )->rowCount();
            if ($updated === 0) {
                continue;
            }
            $text = BotLocale::adminText($locale, $textKey, [
                'current' => self::formatUsdShort($revenue),
                'limit' => self::formatUsdShort($limit),
            ]);
            self::notifyOwner($userId, $text, $buttons);
            // Only send the highest crossed threshold in a single event to avoid duplicate spam.
            break;
        }
    }

    /** Compute display summary for seller subscription screen and admin user card. */
    public static function usageSummary(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $sub = self::ensureSubscription($userId, $now);
        self::releaseExpiredReservations($now);
        $plan = self::planById((int) $sub['plan_id']);
        $pendingPlan = $sub['pending_plan_id'] !== null ? self::planById((int) $sub['pending_plan_id']) : null;
        $period = self::ensurePeriodRow($sub, $now);
        $revenue = (int) $period['revenue_usd_cents'];
        $reserved = (int) $period['reserved_revenue_usd_cents'];
        $limit = self::effectiveLimitCents($sub, $plan);
        $isUnlimited = $limit === null;
        $totalLifetime = (int) StoreDatabase::platform()->query(
            "SELECT COALESCE(SUM(usd_cents), 0) FROM bot_platform_revenue_transactions WHERE user_id = ? AND status = 'paid'",
            [$userId],
        )->fetchColumn();

        $pct = null;
        $remaining = null;
        $bar = null;
        $color = 'unlimited';
        if (! $isUnlimited) {
            $pct = $limit > 0 ? round(($revenue * 100.0) / $limit, 1) : 100.0;
            $remaining = max(0, $limit - $revenue - $reserved);
            $filled = max(0, min(20, (int) round(($pct / 100.0) * 20)));
            $bar = '['.str_repeat('█', $filled).str_repeat('░', 20 - $filled).'] '.number_format($pct, 1, '.', '').'%';
            $color = match (true) {
                $pct >= 100.0 => 'limit',
                $pct >= 90.0 => 'red',
                $pct >= 70.0 => 'orange',
                default => 'primary',
            };
        }

        return [
            'subscription' => $sub,
            'plan' => $plan,
            'pending_plan' => $pendingPlan,
            'period' => $period,
            'revenue_cents' => $revenue,
            'reserved_cents' => $reserved,
            'lifetime_cents' => $totalLifetime,
            'limit_cents' => $limit,
            'remaining_cents' => $remaining,
            'is_unlimited' => $isUnlimited,
            'percent' => $pct,
            'progress_bar' => $bar,
            'color' => $color,
            'can_accept_payments' => $sub['status'] === 'active' && ($isUnlimited || ($revenue + $reserved) < $limit),
            'reset_at' => (int) $sub['period_end'],
        ];
    }

    /** Build a dynamic markdown knowledge-base section from live plan records. */
    public static function knowledgeBaseSection(): string
    {
        $plans = self::plans(true);
        if ($plans === []) {
            return '';
        }
        $lines = [
            '## Тарифы платформы Jogos и лимиты месячного оборота',
            '',
            'Актуальные тарифы (валюта — USD, расчётный период — 1 месяц от даты активации):',
        ];
        foreach ($plans as $plan) {
            $price = self::formatUsdShort((int) $plan['monthly_price_cents']);
            $limit = (int) $plan['is_unlimited'] === 1 || $plan['monthly_revenue_limit_cents'] === null
                ? 'без лимита оборота'
                : 'лимит оборота '.self::formatUsdShort((int) $plan['monthly_revenue_limit_cents']).'/мес';
            $lines[] = "- **{$plan['name']}** — {$price}/мес, {$limit}.";
        }
        $lines[] = '';
        $lines[] = 'Принцип расчёта: учитываются все успешные оплаты покупателей по всем проектам владельца (до вычета комиссий платёжных систем), конвертированные в USD по курсу на момент оплаты. Возвраты уменьшают оборот только после подтверждения платёжной системой в рамках того же периода.';
        $lines[] = 'При достижении 100% лимита ограничиваются только новые платежи. Боты, проекты, админка и доступ существующих покупателей к купленным продуктам продолжают работать.';
        $lines[] = 'Повысить тариф можно в разделе «Мой аккаунт» → «Моя подписка» → «Повысить тариф». При повышении уже накопленный оборот сохраняется. Понижение вступает в силу после окончания текущего оплаченного периода.';

        return implode("\n", $lines);
    }

    public static function logPlanChange(
        int $userId,
        ?int $actorId,
        string $action,
        ?int $fromPlanId,
        ?int $toPlanId,
        ?int $oldLimitCents,
        ?int $newLimitCents,
        ?string $note = null,
        ?int $now = null,
    ): void {
        StoreDatabase::platform()->query(
            'INSERT INTO bot_platform_plan_changes
                (user_id, actor_user_id, action, from_plan_id, to_plan_id, old_limit_cents, new_limit_cents, note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $actorId, $action, $fromPlanId, $toPlanId, $oldLimitCents, $newLimitCents, $note, $now ?? time()],
        );
    }

    /**
     * Gift a platform subscription plan to a seller for a given number of days (null/0 = permanent).
     * When a finite duration is set on a paid plan, pending_plan_id is set to Free so rollover
     * automatically downgrades after period_end.
     *
     * @return array{subscription: array<string, mixed>, plan: array<string, mixed>, duration_days: ?int, period_end: int}
     */
    public static function grantGiftedPlan(
        int $userId,
        int $planId,
        ?int $durationDays,
        ?int $actorUserId = null,
        string $action = 'gift',
        ?string $note = null,
        ?int $now = null,
    ): array {
        $now ??= time();
        $db = StoreDatabase::platform();
        $sub = self::ensureSubscription($userId, $now);
        $oldPlanId = (int) $sub['plan_id'];
        $oldPlan = self::planById($oldPlanId);
        $newPlan = self::planById($planId);
        if ($newPlan === null) {
            throw new \InvalidArgumentException('Platform plan not found.');
        }

        $freePlan = self::planBySlug(self::DEFAULT_PLAN_SLUG);
        $isFinite = $durationDays !== null && $durationDays > 0;
        $periodEnd = $isFinite
            ? $now + ($durationDays * 86400)
            : self::addOneBillingMonth($now);
        $pendingPlanId = ($isFinite && $freePlan !== null && (int) $freePlan['id'] !== $planId)
            ? (int) $freePlan['id']
            : null;

        $db->query(
            'UPDATE bot_platform_subscriptions
             SET plan_id = ?, pending_plan_id = ?, status = ?, price_cents = 0,
                 custom_revenue_limit_cents = NULL, custom_is_unlimited = NULL,
                 period_start = ?, period_end = ?, auto_renew = 0, updated_at = ?
             WHERE id = ?',
            [$planId, $pendingPlanId, 'active', $now, $periodEnd, $now, (int) $sub['id']],
        );

        $updated = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
        self::ensurePeriodRow($updated, $now);

        $auditNote = trim((string) ($note ?? ''));
        if ($auditNote === '') {
            $auditNote = $isFinite
                ? "Gifted {$newPlan['name']} for {$durationDays} days"
                : "Gifted {$newPlan['name']} (unlimited duration)";
        }

        self::logPlanChange(
            $userId,
            $actorUserId,
            $action,
            $oldPlanId,
            $planId,
            $oldPlan && ! $oldPlan['is_unlimited'] ? (int) $oldPlan['monthly_revenue_limit_cents'] : null,
            ! $newPlan['is_unlimited'] ? (int) $newPlan['monthly_revenue_limit_cents'] : null,
            $auditNote,
            $now,
        );

        return [
            'subscription' => $updated,
            'plan' => $newPlan,
            'duration_days' => $isFinite ? $durationDays : null,
            'period_end' => $periodEnd,
        ];
    }

    /**
     * Redeem a platform promo code for a seller account.
     *
     * @return array{ok: bool, error?: string, code?: string, plan?: array<string, mixed>, duration_days?: ?int, period_end?: int}
     */
    public static function redeemPlatformPromo(int $userId, string $rawCode, ?int $now = null): array
    {
        $now ??= time();
        $code = strtoupper(trim($rawCode));
        if ($code === '' || ! preg_match('/^[A-Z0-9_-]{2,64}$/D', $code)) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $db = StoreDatabase::platform();
        $promo = $db->query('SELECT * FROM bot_platform_promo_codes WHERE code = ?', [$code])->fetch();
        if (! $promo) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ((int) $promo['enabled'] !== 1) {
            return ['ok' => false, 'error' => 'disabled'];
        }
        if ($promo['expires_at'] !== null && (int) $promo['expires_at'] <= $now) {
            return ['ok' => false, 'error' => 'expired'];
        }
        $maxUses = (int) $promo['max_uses'];
        if ($maxUses > 0 && (int) $promo['uses'] >= $maxUses) {
            return ['ok' => false, 'error' => 'limit_reached'];
        }

        $alreadyUsed = $db->query(
            'SELECT 1 FROM bot_platform_promo_redemptions WHERE promo_id = ? AND user_id = ? LIMIT 1',
            [(int) $promo['id'], $userId],
        )->fetchColumn();
        if ($alreadyUsed !== false) {
            return ['ok' => false, 'error' => 'already_used'];
        }

        $plan = self::planById((int) $promo['plan_id']);
        if ($plan === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }

        $durationDays = (int) $promo['duration_days'] > 0 ? (int) $promo['duration_days'] : null;

        $db->query(
            'UPDATE bot_platform_promo_codes SET uses = uses + 1, updated_at = ? WHERE id = ?',
            [$now, (int) $promo['id']],
        );

        $grant = self::grantGiftedPlan(
            $userId,
            (int) $plan['id'],
            $durationDays,
            null,
            'promo',
            "Promo code {$code}",
            $now,
        );

        $db->query(
            'INSERT INTO bot_platform_promo_redemptions (promo_id, user_id, plan_id, duration_days, period_end, redeemed_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $promo['id'], $userId, (int) $plan['id'], $durationDays ?? 0, $durationDays !== null ? $grant['period_end'] : null, $now],
        );

        return [
            'ok' => true,
            'code' => $code,
            'plan' => $grant['plan'],
            'duration_days' => $grant['duration_days'],
            'period_end' => $grant['period_end'],
        ];
    }

    public static function ownerLocale(int $userId): string
    {
        $lang = StoreDatabase::platform()->query('SELECT lang FROM bot_platform_authors WHERE user_id = ?', [$userId])->fetchColumn();

        return BotLocale::resolve(is_string($lang) ? $lang : 'en');
    }

    private static function notifyBlockedAttempt(int $ownerId, int $usedCents, int $limitCents, int $attemptCents): void
    {
        $locale = self::ownerLocale($ownerId);
        $text = BotLocale::adminText($locale, 'rev_payment_blocked_owner', [
            'current' => self::formatUsd($usedCents),
            'limit' => self::formatUsd($limitCents),
            'amount' => self::formatUsd($attemptCents),
        ]);
        self::notifyOwner($ownerId, $text, [
            [['text' => BotLocale::adminText($locale, 'btn_rev_upgrade'), 'callback_data' => 'rev_upgrade']],
        ]);
    }

    public static function notifyOwner(int $userId, string $text, array $buttons = []): bool
    {
        $token = (string) config('bot.bot_token', '');
        if (! preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token)) {
            return false;
        }
        try {
            $payload = ['chat_id' => $userId, 'text' => $text];
            if ($buttons !== []) {
                $payload['reply_markup'] = ['inline_keyboard' => $buttons];
            }
            (new TelegramApi($token))('sendMessage', $payload);

            return true;
        } catch (Throwable $exception) {
            Log::warning('RevenueLimitService: failed to send Telegram notification', [
                'user_id' => $userId,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
