<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Persistence\StoreDatabase;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Centralized Jogos Balance (internal USD wallet) service.
 *
 * All wallet mutations happen atomically inside DB transactions with idempotency keys
 * and an append-only ledger (`bot_platform_wallet_transactions`) as the source of truth.
 * Never uses float arithmetic for financial amounts; all amounts are integer USD cents.
 */
final class WalletService
{
    public const CREDIT_TYPES = ['top_up', 'refund', 'bonus', 'admin_credit'];

    public const DEBIT_TYPES = ['subscription_payment', 'subscription_upgrade', 'service_payment', 'admin_debit', 'payment_reversal'];

    /** Ensure a wallet exists for the seller account (starts at $0.00 USD). */
    public static function ensureWallet(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $wallet = $db->query('SELECT * FROM bot_platform_wallets WHERE user_id = ?', [$userId])->fetch();
        if (! $wallet) {
            $db->query(
                'INSERT OR IGNORE INTO bot_platform_wallets (user_id, currency, balance_minor, debt_minor, created_at, updated_at)
                 VALUES (?, ?, 0, 0, ?, ?)',
                [$userId, 'USD', $now, $now],
            );
            $wallet = $db->query('SELECT * FROM bot_platform_wallets WHERE user_id = ?', [$userId])->fetch();
        }

        return $wallet;
    }

    public static function getWallet(int $userId): array
    {
        return self::ensureWallet($userId);
    }

    public static function getBalance(int $userId): int
    {
        return (int) self::ensureWallet($userId)['balance_minor'];
    }

    public static function getDebt(int $userId): int
    {
        return (int) self::ensureWallet($userId)['debt_minor'];
    }

    public static function canDebit(int $userId, int $amountMinor): bool
    {
        if ($amountMinor < 0) {
            return false;
        }
        $wallet = self::ensureWallet($userId);

        return (int) $wallet['debt_minor'] === 0 && (int) $wallet['balance_minor'] >= $amountMinor;
    }

    public static function graceDaysFor(array $sub): int
    {
        if (isset($sub['custom_grace_days']) && $sub['custom_grace_days'] !== null) {
            return max(0, (int) $sub['custom_grace_days']);
        }

        return max(0, (int) config('bot.wallet_grace_days', 3));
    }

    /** Atomically credit funds to a wallet with idempotency protection. */
    public static function credit(
        int $userId,
        int $amountMinor,
        string $type,
        string $description,
        ?string $idempotencyKey = null,
        array $meta = [],
        ?int $actorId = null,
        ?int $now = null,
    ): array {
        if ($amountMinor <= 0) {
            return ['ok' => false, 'error' => 'invalid_amount'];
        }
        if (! in_array($type, self::CREDIT_TYPES, true)) {
            return ['ok' => false, 'error' => 'invalid_type'];
        }
        $now ??= time();

        return DB::transaction(function () use ($userId, $amountMinor, $type, $description, $idempotencyKey, $meta, $actorId, $now): array {
            $db = StoreDatabase::platform();
            if ($idempotencyKey !== null) {
                $existing = $db->query('SELECT * FROM bot_platform_wallet_transactions WHERE idempotency_key = ?', [$idempotencyKey])->fetch();
                if ($existing) {
                    return ['ok' => true, 'duplicate' => true, 'transaction' => $existing, 'balance_minor' => self::getBalance($userId)];
                }
            }
            $wallet = self::lockWallet($userId, $now);
            $before = (int) $wallet['balance_minor'];
            $debt = (int) $wallet['debt_minor'];
            $after = $before + $amountMinor;
            $newDebt = $debt;

            // Automatically apply incoming credits to settle any recorded chargeback debt first.
            if ($debt > 0) {
                $settled = min($debt, $amountMinor);
                $newDebt = $debt - $settled;
                $after = $before + ($amountMinor - $settled);
            }

            $db->query(
                'UPDATE bot_platform_wallets SET balance_minor = ?, debt_minor = ?, updated_at = ? WHERE id = ?',
                [$after, $newDebt, $now, (int) $wallet['id']],
            );
            $db->query(
                'INSERT INTO bot_platform_wallet_transactions
                    (wallet_id, user_id, type, status, amount_minor, currency, balance_before_minor, balance_after_minor, description, payment_id, subscription_id, billing_period_id, external_transaction_id, idempotency_key, actor_user_id, metadata, created_at, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int) $wallet['id'],
                    $userId,
                    $type,
                    'completed',
                    $amountMinor,
                    'USD',
                    $before,
                    $after,
                    $description,
                    isset($meta['payment_id']) ? (string) $meta['payment_id'] : null,
                    isset($meta['subscription_id']) ? (int) $meta['subscription_id'] : null,
                    isset($meta['billing_period_id']) ? (int) $meta['billing_period_id'] : null,
                    isset($meta['external_transaction_id']) ? (string) $meta['external_transaction_id'] : null,
                    $idempotencyKey,
                    $actorId,
                    $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                    $now,
                    $now,
                ],
            );
            $txId = (int) $db->lastInsertId();
            $tx = $db->query('SELECT * FROM bot_platform_wallet_transactions WHERE id = ?', [$txId])->fetch();

            return ['ok' => true, 'duplicate' => false, 'transaction' => $tx, 'balance_minor' => $after, 'debt_minor' => $newDebt];
        });
    }

    /** Atomically debit funds from a wallet; never allows negative balance unless $allowDebt is true (chargeback/reversal). */
    public static function debit(
        int $userId,
        int $amountMinor,
        string $type,
        string $description,
        ?string $idempotencyKey = null,
        array $meta = [],
        ?int $actorId = null,
        bool $allowDebt = false,
        ?int $now = null,
    ): array {
        if ($amountMinor < 0) {
            return ['ok' => false, 'error' => 'invalid_amount'];
        }
        if ($amountMinor === 0) {
            return ['ok' => true, 'duplicate' => false, 'transaction' => null, 'balance_minor' => self::getBalance($userId)];
        }
        if (! in_array($type, self::DEBIT_TYPES, true)) {
            return ['ok' => false, 'error' => 'invalid_type'];
        }
        $now ??= time();

        return DB::transaction(function () use ($userId, $amountMinor, $type, $description, $idempotencyKey, $meta, $actorId, $allowDebt, $now): array {
            $db = StoreDatabase::platform();
            if ($idempotencyKey !== null) {
                $existing = $db->query('SELECT * FROM bot_platform_wallet_transactions WHERE idempotency_key = ?', [$idempotencyKey])->fetch();
                if ($existing) {
                    return ['ok' => true, 'duplicate' => true, 'transaction' => $existing, 'balance_minor' => self::getBalance($userId)];
                }
            }
            $wallet = self::lockWallet($userId, $now);
            $before = (int) $wallet['balance_minor'];
            $debt = (int) $wallet['debt_minor'];

            if ($before < $amountMinor && ! $allowDebt) {
                return [
                    'ok' => false,
                    'error' => 'insufficient_balance',
                    'balance_minor' => $before,
                    'required_minor' => $amountMinor,
                    'shortfall_minor' => $amountMinor - $before,
                ];
            }

            if ($before >= $amountMinor) {
                $after = $before - $amountMinor;
                $newDebt = $debt;
            } else {
                $after = 0;
                $newDebt = $debt + ($amountMinor - $before);
            }

            $db->query(
                'UPDATE bot_platform_wallets SET balance_minor = ?, debt_minor = ?, updated_at = ? WHERE id = ?',
                [$after, $newDebt, $now, (int) $wallet['id']],
            );
            $db->query(
                'INSERT INTO bot_platform_wallet_transactions
                    (wallet_id, user_id, type, status, amount_minor, currency, balance_before_minor, balance_after_minor, description, payment_id, subscription_id, billing_period_id, external_transaction_id, idempotency_key, actor_user_id, metadata, created_at, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int) $wallet['id'],
                    $userId,
                    $type,
                    'completed',
                    $amountMinor,
                    'USD',
                    $before,
                    $after,
                    $description,
                    isset($meta['payment_id']) ? (string) $meta['payment_id'] : null,
                    isset($meta['subscription_id']) ? (int) $meta['subscription_id'] : null,
                    isset($meta['billing_period_id']) ? (int) $meta['billing_period_id'] : null,
                    isset($meta['external_transaction_id']) ? (string) $meta['external_transaction_id'] : null,
                    $idempotencyKey,
                    $actorId,
                    $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                    $now,
                    $now,
                ],
            );
            $txId = (int) $db->lastInsertId();
            $tx = $db->query('SELECT * FROM bot_platform_wallet_transactions WHERE id = ?', [$txId])->fetch();

            return ['ok' => true, 'duplicate' => false, 'transaction' => $tx, 'balance_minor' => $after, 'debt_minor' => $newDebt];
        });
    }

    /** Create a reversing transaction without ever editing or deleting completed ledger records. */
    public static function reverseTransaction(
        int $txId,
        string $reason,
        ?int $actorId = null,
        string $type = 'payment_reversal',
        ?int $now = null,
    ): array {
        $now ??= time();
        $db = StoreDatabase::platform();
        $orig = $db->query('SELECT * FROM bot_platform_wallet_transactions WHERE id = ?', [$txId])->fetch();
        if (! $orig || $orig['status'] !== 'completed') {
            return ['ok' => false, 'error' => 'transaction_not_reversible'];
        }
        $userId = (int) $orig['user_id'];
        $amount = (int) $orig['amount_minor'];
        $idem = "reverse:{$txId}";

        if (in_array($orig['type'], self::CREDIT_TYPES, true)) {
            $res = self::debit(
                $userId,
                $amount,
                $type === 'payment_reversal' ? 'payment_reversal' : 'admin_debit',
                $reason,
                $idem,
                ['reversed_transaction_id' => $txId, 'reason' => $reason],
                $actorId,
                allowDebt: true,
                now: $now,
            );
        } else {
            $res = self::credit(
                $userId,
                $amount,
                'refund',
                $reason,
                $idem,
                ['reversed_transaction_id' => $txId, 'reason' => $reason],
                $actorId,
                now: $now,
            );
        }

        if ($res['ok'] && ! ($res['duplicate'] ?? false)) {
            $db->query(
                "UPDATE bot_platform_wallet_transactions SET status = 'reversed' WHERE id = ?",
                [$txId],
            );
        }

        return $res;
    }

    /** Confirm a verified top-up payment, credit wallet atomically, notify user, and attempt recovery. */
    public static function processTopUp(
        string $reference,
        ?string $externalTxId = null,
        ?int $paidAmountMinor = null,
        ?string $paidCurrency = null,
        ?int $now = null,
    ): array {
        $now ??= time();
        $db = StoreDatabase::platform();
        $topup = $db->query('SELECT * FROM bot_platform_topups WHERE reference = ?', [$reference])->fetch();
        if (! $topup) {
            return ['ok' => false, 'error' => 'topup_not_found'];
        }
        if ($topup['status'] === 'paid') {
            return ['ok' => true, 'duplicate' => true, 'topup' => $topup];
        }
        if ($paidAmountMinor !== null && $paidAmountMinor !== (int) $topup['original_amount_minor']) {
            return ['ok' => false, 'error' => 'amount_mismatch'];
        }
        if ($paidCurrency !== null && strtoupper($paidCurrency) !== strtoupper((string) $topup['original_currency'])) {
            return ['ok' => false, 'error' => 'currency_mismatch'];
        }

        $userId = (int) $topup['user_id'];
        $creditRes = DB::transaction(function () use ($db, $topup, $userId, $reference, $externalTxId, $now): array {
            $updated = $db->query(
                "UPDATE bot_platform_topups SET status = 'paid', gateway_payment = COALESCE(?, gateway_payment), paid_at = ?, updated_at = ?
                 WHERE id = ? AND status = 'pending'",
                [$externalTxId, $now, $now, (int) $topup['id']],
            )->rowCount();
            if ($updated === 0) {
                return ['ok' => true, 'duplicate' => true];
            }

            return self::credit(
                $userId,
                (int) $topup['usd_cents'],
                'top_up',
                'Balance top-up',
                "topup:{$reference}",
                [
                    'payment_id' => $reference,
                    'external_transaction_id' => $externalTxId,
                    'original_amount_minor' => (int) $topup['original_amount_minor'],
                    'original_currency' => (string) $topup['original_currency'],
                    'fx_rate_per_usd' => (string) $topup['fx_rate_per_usd'],
                    'fee_cents' => (int) $topup['fee_cents'],
                    'provider' => (string) $topup['provider'],
                ],
                now: $now,
            );
        });

        if (! $creditRes['ok'] || ($creditRes['duplicate'] ?? false)) {
            return $creditRes;
        }

        $locale = RevenueLimitService::ownerLocale($userId);
        $balanceStr = RevenueLimitService::formatUsd((int) $creditRes['balance_minor']);
        RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_topup_success', [
            'amount' => RevenueLimitService::formatUsd((int) $topup['usd_cents']),
            'balance' => $balanceStr,
        ]));

        // Automatically try to recover a past_due or suspended subscription if auto_renew is on.
        $recovery = self::recoverSubscription($userId, $now);

        return [...$creditRes, 'recovery' => $recovery];
    }

    /** Activate or switch a plan by debiting the plan price atomically from the wallet. */
    public static function processSubscriptionPayment(
        int $userId,
        int $planId,
        ?string $idempotencyKey = null,
        ?int $now = null,
    ): array {
        $now ??= time();
        $plan = RevenueLimitService::planById($planId);
        if ($plan === null || (int) $plan['is_active'] !== 1) {
            return ['ok' => false, 'error' => 'plan_not_found'];
        }
        $priceCents = (int) $plan['monthly_price_cents'];

        return DB::transaction(function () use ($userId, $plan, $priceCents, $idempotencyKey, $now): array {
            $sub = RevenueLimitService::ensureSubscription($userId, $now);
            $idem = $idempotencyKey ?? "sub_activate:{$sub['id']}:{$plan['id']}:{$now}";
            $debit = self::debit(
                $userId,
                $priceCents,
                'subscription_payment',
                "{$plan['name']} subscription",
                $idem,
                ['subscription_id' => (int) $sub['id'], 'plan_slug' => (string) $plan['slug']],
                now: $now,
            );
            if (! $debit['ok']) {
                return $debit;
            }

            $periodEnd = RevenueLimitService::addOneBillingMonth($now);
            StoreDatabase::platform()->query(
                'UPDATE bot_platform_subscriptions
                 SET plan_id = ?, pending_plan_id = NULL, status = ?, price_cents = ?,
                     period_start = ?, period_end = ?, grace_period_ends_at = NULL,
                     last_payment_at = ?, last_failure_reason = NULL,
                     notified_due_7_at = NULL, notified_due_3_at = NULL, notified_due_1_at = NULL, notified_grace_end_at = NULL,
                     updated_at = ?
                 WHERE id = ?',
                [(int) $plan['id'], 'active', $priceCents, $now, $periodEnd, $now, $now, (int) $sub['id']],
            );
            $updatedSub = StoreDatabase::platform()->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
            RevenueLimitService::ensurePeriodRow($updatedSub, $now);
            RevenueLimitService::recalculateNotificationFlags($updatedSub, $now);

            return [
                'ok' => true,
                'subscription' => $updatedSub,
                'plan' => $plan,
                'balance_minor' => $debit['balance_minor'],
                'transaction' => $debit['transaction'],
            ];
        });
    }

    /** Calculate integer-cent proration cost for upgrading to a higher-priced plan. */
    public static function calculateUpgradeProration(int $userId, int $newPlanId, ?int $now = null): array
    {
        $now ??= time();
        $sub = RevenueLimitService::ensureSubscription($userId, $now);
        $currentPlan = RevenueLimitService::planById((int) $sub['plan_id']);
        $newPlan = RevenueLimitService::planById($newPlanId);
        if (! $currentPlan || ! $newPlan) {
            return ['ok' => false, 'error' => 'plan_not_found'];
        }
        $currentPrice = (int) $currentPlan['monthly_price_cents'];
        $newPrice = (int) $newPlan['monthly_price_cents'];
        $diff = max(0, $newPrice - $currentPrice);

        $periodStart = (int) $sub['period_start'];
        $periodEnd = (int) $sub['period_end'];
        $totalSec = max(1, $periodEnd - $periodStart);
        $remainingSec = max(0, min($totalSec, $periodEnd - $now));

        // Exact integer math: round(diff * remainingSec / totalSec)
        $costCents = intdiv($diff * $remainingSec + intdiv($totalSec, 2), $totalSec);
        $balance = self::getBalance($userId);

        return [
            'ok' => true,
            'current_plan' => $currentPlan,
            'new_plan' => $newPlan,
            'cost_cents' => $costCents,
            'current_balance' => $balance,
            'balance_after' => max(0, $balance - $costCents),
            'can_afford' => $balance >= $costCents && self::getDebt($userId) === 0,
            'shortfall_cents' => max(0, $costCents - $balance),
            'remaining_percent' => round(($remainingSec * 100.0) / $totalSec, 1),
            'period_end' => $periodEnd,
        ];
    }

    /** Upgrade plan immediately, debiting prorated difference and preserving accumulated revenue. */
    public static function processUpgrade(int $userId, int $newPlanId, ?int $now = null): array
    {
        $now ??= time();
        $quote = self::calculateUpgradeProration($userId, $newPlanId, $now);
        if (! $quote['ok']) {
            return $quote;
        }
        if (! $quote['can_afford']) {
            return ['ok' => false, 'error' => 'insufficient_balance', ...$quote];
        }

        return DB::transaction(function () use ($userId, $newPlanId, $quote, $now): array {
            $sub = RevenueLimitService::ensureSubscription($userId, $now);
            $cost = (int) $quote['cost_cents'];
            $newPlan = $quote['new_plan'];
            if ($cost > 0) {
                $debit = self::debit(
                    $userId,
                    $cost,
                    'subscription_upgrade',
                    "Upgrade to {$newPlan['name']} (prorated)",
                    "sub_upgrade:{$sub['id']}:{$newPlanId}:{$sub['period_end']}:{$cost}",
                    ['subscription_id' => (int) $sub['id'], 'from_plan_id' => (int) $sub['plan_id'], 'to_plan_id' => $newPlanId],
                    now: $now,
                );
                if (! $debit['ok']) {
                    return $debit;
                }
            }
            $up = RevenueLimitService::upgradePlan($userId, $newPlanId, $userId, 'Paid prorated upgrade from wallet', $now);

            return [
                'ok' => true,
                'cost_cents' => $cost,
                'balance_minor' => self::getBalance($userId),
                'subscription' => $up['subscription'],
                'plan' => $newPlan,
            ];
        });
    }

    /** Automatically recover past_due or suspended subscriptions after a top-up if auto_renew is enabled. */
    public static function recoverSubscription(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $sub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE user_id = ?', [$userId])->fetch();
        if (! $sub || ! in_array($sub['status'], ['past_due', 'suspended'], true)) {
            return ['recovered' => false, 'reason' => 'not_recoverable'];
        }
        if ((int) $sub['auto_renew'] !== 1) {
            return ['recovered' => false, 'reason' => 'auto_renew_disabled'];
        }
        $planId = $sub['pending_plan_id'] !== null ? (int) $sub['pending_plan_id'] : (int) $sub['plan_id'];
        $plan = RevenueLimitService::planById($planId);
        if (! $plan) {
            return ['recovered' => false, 'reason' => 'plan_not_found'];
        }
        $price = (int) $plan['monthly_price_cents'];
        if (! self::canDebit($userId, $price)) {
            return ['recovered' => false, 'reason' => 'insufficient_balance'];
        }

        $wasPastDue = $sub['status'] === 'past_due';
        $newStart = $wasPastDue ? (int) $sub['period_end'] : $now;
        $newEnd = RevenueLimitService::addOneBillingMonth($newStart);
        $idem = "sub_renew:{$sub['id']}:{$newStart}";

        $result = DB::transaction(function () use ($db, $sub, $userId, $plan, $price, $newStart, $newEnd, $idem, $now): array {
            $debit = self::debit(
                $userId,
                $price,
                'subscription_payment',
                "{$plan['name']} subscription",
                $idem,
                ['subscription_id' => (int) $sub['id'], 'recovered' => true],
                now: $now,
            );
            if (! $debit['ok']) {
                return ['recovered' => false, 'reason' => $debit['error'] ?? 'debit_failed'];
            }
            $db->query(
                'UPDATE bot_platform_subscriptions
                 SET plan_id = ?, pending_plan_id = NULL, status = ?, price_cents = ?,
                     period_start = ?, period_end = ?, grace_period_ends_at = NULL,
                     last_payment_at = ?, last_failure_reason = NULL,
                     notified_due_7_at = NULL, notified_due_3_at = NULL, notified_due_1_at = NULL, notified_grace_end_at = NULL,
                     updated_at = ?
                 WHERE id = ?',
                [(int) $plan['id'], 'active', $price, $newStart, $newEnd, $now, $now, (int) $sub['id']],
            );
            $updatedSub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
            RevenueLimitService::ensurePeriodRow($updatedSub, $now);

            return ['recovered' => true, 'balance_minor' => $debit['balance_minor'], 'period_end' => $newEnd];
        });

        if ($result['recovered']) {
            $locale = RevenueLimitService::ownerLocale($userId);
            RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_sub_recovered', [
                'plan' => (string) $plan['name'],
                'amount' => RevenueLimitService::formatUsd($price),
                'balance' => RevenueLimitService::formatUsd((int) $result['balance_minor']),
                'next' => (new DateTimeImmutable('@'.(int) $result['period_end']))->setTimezone(new DateTimeZone('UTC'))->format('F j, Y'),
            ]));
        }

        return $result;
    }

    /** Scheduled job (idempotent, lock-protected): process due renewals, grace expiry, and upcoming reminders. */
    public static function processDueRenewals(?int $now = null): array
    {
        $now ??= time();
        $lock = Cache::lock('bot:wallet_billing', 300);
        if (! $lock->get()) {
            return ['ok' => false, 'reason' => 'locked'];
        }
        $stats = ['renewed' => 0, 'past_due' => 0, 'suspended' => 0, 'reminders' => 0];
        try {
            $db = StoreDatabase::platform();
            // 1. Active subscriptions whose period ended
            $due = $db->query(
                "SELECT * FROM bot_platform_subscriptions WHERE status = 'active' AND period_end <= ?",
                [$now],
            )->fetchAll();
            foreach ($due as $sub) {
                $userId = (int) $sub['user_id'];
                if ((int) $sub['auto_renew'] !== 1) {
                    $db->query(
                        "UPDATE bot_platform_subscriptions SET status = 'suspended', last_failure_reason = ?, updated_at = ? WHERE id = ?",
                        ['Auto-renewal disabled', $now, (int) $sub['id']],
                    );
                    $stats['suspended']++;
                    self::notifySuspended($userId);

                    continue;
                }
                $planId = $sub['pending_plan_id'] !== null ? (int) $sub['pending_plan_id'] : (int) $sub['plan_id'];
                $plan = RevenueLimitService::planById($planId);
                if (! $plan) {
                    continue;
                }
                $price = (int) $plan['monthly_price_cents'];
                $oldEnd = (int) $sub['period_end'];
                $newEnd = RevenueLimitService::addOneBillingMonth($oldEnd);
                $idem = "sub_renew:{$sub['id']}:{$oldEnd}";

                $renewed = DB::transaction(function () use ($db, $sub, $userId, $plan, $price, $oldEnd, $newEnd, $idem, $now): array {
                    $debit = self::debit(
                        $userId,
                        $price,
                        'subscription_payment',
                        "{$plan['name']} subscription",
                        $idem,
                        ['subscription_id' => (int) $sub['id']],
                        now: $now,
                    );
                    if (! $debit['ok']) {
                        return $debit;
                    }
                    $db->query(
                        'UPDATE bot_platform_subscriptions
                         SET plan_id = ?, pending_plan_id = NULL, status = ?, price_cents = ?,
                             period_start = ?, period_end = ?, grace_period_ends_at = NULL,
                             last_payment_at = ?, last_failure_reason = NULL,
                             notified_due_7_at = NULL, notified_due_3_at = NULL, notified_due_1_at = NULL, notified_grace_end_at = NULL,
                             updated_at = ?
                         WHERE id = ?',
                        [(int) $plan['id'], 'active', $price, $oldEnd, $newEnd, $now, $now, (int) $sub['id']],
                    );
                    $updatedSub = $db->query('SELECT * FROM bot_platform_subscriptions WHERE id = ?', [(int) $sub['id']])->fetch();
                    RevenueLimitService::ensurePeriodRow($updatedSub, $now);

                    return ['ok' => true, 'balance_minor' => $debit['balance_minor']];
                });

                if ($renewed['ok']) {
                    $stats['renewed']++;
                    $locale = RevenueLimitService::ownerLocale($userId);
                    RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_sub_renewed', [
                        'plan' => (string) $plan['name'],
                        'amount' => RevenueLimitService::formatUsd($price),
                        'balance' => RevenueLimitService::formatUsd((int) $renewed['balance_minor']),
                        'next' => (new DateTimeImmutable('@'.$newEnd))->setTimezone(new DateTimeZone('UTC'))->format('F j, Y'),
                    ]));
                } else {
                    $graceDays = self::graceDaysFor($sub);
                    $graceEnds = $now + ($graceDays * 86400);
                    $db->query(
                        "UPDATE bot_platform_subscriptions SET status = 'past_due', grace_period_ends_at = ?, last_failure_reason = ?, updated_at = ? WHERE id = ?",
                        [$graceEnds, 'Insufficient balance', $now, (int) $sub['id']],
                    );
                    $stats['past_due']++;
                    $balance = self::getBalance($userId);
                    $locale = RevenueLimitService::ownerLocale($userId);
                    RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_insufficient_renewal', [
                        'price' => RevenueLimitService::formatUsd($price),
                        'balance' => RevenueLimitService::formatUsd($balance),
                        'required' => RevenueLimitService::formatUsd(max(0, $price - $balance)),
                    ]), [
                        [['text' => BotLocale::adminText($locale, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']],
                        [['text' => BotLocale::adminText($locale, 'btn_wal_manage_sub'), 'callback_data' => 'acc_subscription']],
                    ]);
                }
            }

            // 2. Past-due subscriptions whose grace period expired
            $expiredGrace = $db->query(
                "SELECT * FROM bot_platform_subscriptions WHERE status = 'past_due' AND grace_period_ends_at IS NOT NULL AND grace_period_ends_at <= ?",
                [$now],
            )->fetchAll();
            foreach ($expiredGrace as $sub) {
                $userId = (int) $sub['user_id'];
                $rec = self::recoverSubscription($userId, $now);
                if ($rec['recovered']) {
                    $stats['renewed']++;

                    continue;
                }
                $db->query(
                    "UPDATE bot_platform_subscriptions SET status = 'suspended', updated_at = ? WHERE id = ?",
                    [$now, (int) $sub['id']],
                );
                $stats['suspended']++;
                self::notifySuspended($userId);
            }

            $stats['reminders'] = self::sendUpcomingPaymentReminders($now);
        } catch (Throwable $exception) {
            Log::error('WalletService::processDueRenewals failed', ['error' => $exception->getMessage()]);
        } finally {
            $lock->release();
        }

        return ['ok' => true, ...$stats];
    }

    /** Send 7d, 3d, 1d upcoming payment warnings ONLY when balance is insufficient (once per period). */
    public static function sendUpcomingPaymentReminders(?int $now = null): int
    {
        $now ??= time();
        $db = StoreDatabase::platform();
        $active = $db->query(
            "SELECT * FROM bot_platform_subscriptions WHERE status = 'active' AND auto_renew = 1 AND period_end > ?",
            [$now],
        )->fetchAll();
        $sent = 0;
        foreach ($active as $sub) {
            $userId = (int) $sub['user_id'];
            $planId = $sub['pending_plan_id'] !== null ? (int) $sub['pending_plan_id'] : (int) $sub['plan_id'];
            $plan = RevenueLimitService::planById($planId);
            if (! $plan) {
                continue;
            }
            $price = (int) $plan['monthly_price_cents'];
            $balance = self::getBalance($userId);
            if ($balance >= $price) {
                continue;
            }
            $daysLeft = (int) ceil(((int) $sub['period_end'] - $now) / 86400);
            $bucket = match (true) {
                $daysLeft <= 1 => [1, 'notified_due_1_at'],
                $daysLeft <= 3 => [3, 'notified_due_3_at'],
                $daysLeft <= 7 => [7, 'notified_due_7_at'],
                default => null,
            };
            if ($bucket === null || $sub[$bucket[1]] !== null) {
                continue;
            }
            $updated = $db->query(
                "UPDATE bot_platform_subscriptions SET {$bucket[1]} = ?, updated_at = ? WHERE id = ? AND {$bucket[1]} IS NULL",
                [$now, $now, (int) $sub['id']],
            )->rowCount();
            if ($updated === 0) {
                continue;
            }
            $locale = RevenueLimitService::ownerLocale($userId);
            RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_upcoming_reminder', [
                'plan' => (string) $plan['name'],
                'days' => (string) $bucket[0],
                'price' => RevenueLimitService::formatUsd($price),
                'balance' => RevenueLimitService::formatUsd($balance),
                'required' => RevenueLimitService::formatUsd($price - $balance),
            ]), [
                [['text' => BotLocale::adminText($locale, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']],
            ]);
            $sent++;
        }

        return $sent;
    }

    /** Paginated transaction history for a user. */
    public static function getTransactions(int $userId, int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $offset = ($page - 1) * $perPage;
        $db = StoreDatabase::platform();
        $total = (int) $db->query('SELECT COUNT(*) FROM bot_platform_wallet_transactions WHERE user_id = ?', [$userId])->fetchColumn();
        $rows = $db->query(
            'SELECT * FROM bot_platform_wallet_transactions WHERE user_id = ? ORDER BY id DESC LIMIT ? OFFSET ?',
            [$userId, $perPage, $offset],
        )->fetchAll();

        return [
            'items' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** Reconcile wallet balance_minor against the immutable transaction ledger. */
    public static function reconcileWallet(int $userId, bool $repair = false): array
    {
        $wallet = self::ensureWallet($userId);
        $db = StoreDatabase::platform();
        $rows = $db->query(
            "SELECT type, amount_minor FROM bot_platform_wallet_transactions WHERE wallet_id = ? AND status IN ('completed', 'reversed')",
            [(int) $wallet['id']],
        )->fetchAll();
        $expected = 0;
        foreach ($rows as $row) {
            if (in_array($row['type'], self::CREDIT_TYPES, true)) {
                $expected += (int) $row['amount_minor'];
            } else {
                $expected -= (int) $row['amount_minor'];
            }
        }
        $actual = (int) $wallet['balance_minor'] - (int) $wallet['debt_minor'];
        $drift = $expected !== $actual;
        if ($repair && $drift) {
            $newBal = max(0, $expected);
            $newDebt = $expected < 0 ? abs($expected) : 0;
            $db->query(
                'UPDATE bot_platform_wallets SET balance_minor = ?, debt_minor = ?, updated_at = ? WHERE id = ?',
                [$newBal, $newDebt, time(), (int) $wallet['id']],
            );
        }

        return [
            'ok' => true,
            'drift' => $drift,
            'ledger_net_minor' => $expected,
            'wallet_net_minor' => $actual,
            'balance_minor' => (int) $wallet['balance_minor'],
            'debt_minor' => (int) $wallet['debt_minor'],
        ];
    }

    /** Build live KB section describing Jogos Balance for AI Support. */
    public static function knowledgeBaseSection(): string
    {
        return implode("\n", [
            '## Внутренний баланс Jogos (Jogos Balance)',
            '',
            '- **Jogos Balance** — это отдельный внутренний баланс аккаунта в USD для оплаты подписки на платформу и будущих услуг Jogos. Он **не** смешивается с доходами от продаж ваших продуктов (`Sales Revenue`).',
            '- При регистрации баланс создаётся автоматически (`$0.00`). Пополнить его можно в разделе **💳 Balance → ➕ Add funds** (минимум `$5`, пресеты `$10–$200` или своя сумма) через доступные платёжные системы. Средства зачисляются только после подтверждения оплаты.',
            '- Подписка списывается автоматически раз в месяц с баланса. При недостатке средств включается льготный период (по умолчанию 3 дня, статус `past_due`): проекты продолжают работать. После его окончания подписка переходит в `suspended` — новые платные заказы приостанавливаются, но доступ существующих покупателей сохраняется.',
            '- После пополнения баланса подписка в `past_due` или `suspended` автоматически восстанавливается (если включено автопродление). При восстановлении после `suspended` начинается новый период от даты восстановления.',
            '- Повышение тарифа рассчитывается пропорционально оставшемуся времени периода (proration). Понижение вступает в силу после окончания текущего оплаченного периода. Историю операций можно посмотреть в **📋 Transaction history**.',
        ]);
    }

    private static function lockWallet(int $userId, int $now): array
    {
        $wallet = self::ensureWallet($userId, $now);
        // Use FOR UPDATE on MySQL/MariaDB/Postgres; SQLite serializes writes automatically.
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $row = DB::table('bot_platform_wallets')->where('id', (int) $wallet['id'])->lockForUpdate()->first();
            if ($row) {
                return (array) $row;
            }
        }

        return $wallet;
    }

    private static function notifySuspended(int $userId): void
    {
        $locale = RevenueLimitService::ownerLocale($userId);
        RevenueLimitService::notifyOwner($userId, BotLocale::adminText($locale, 'wal_sub_suspended'), [
            [['text' => BotLocale::adminText($locale, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']],
            [['text' => BotLocale::adminText($locale, 'btn_wal_manage_sub'), 'callback_data' => 'acc_subscription']],
        ]);
    }
}
