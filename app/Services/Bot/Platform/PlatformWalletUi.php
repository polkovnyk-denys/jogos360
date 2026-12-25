<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Seller Jogos Balance UI (balance overview, top-up flow, paginated transaction history,
 * auto-renewal toggle, prorated upgrade confirmation) and admin wallet controls.
 */
trait PlatformWalletUi
{
    private function isWalletCallback(string $data): bool
    {
        return in_array($data, ['wal_home', 'wal_add', 'wal_custom', 'wal_autorenew_toggle'], true)
            || preg_match('/^wal_amt:([0-9]{1,8})$/D', $data) === 1
            || preg_match('/^wal_pay:([0-9]{1,8}):([a-z0-9_]+)$/D', $data) === 1
            || preg_match('/^wal_tx:([0-9]{1,6})$/D', $data) === 1
            || preg_match('/^wal_up_preview:([1-9][0-9]{0,17})$/D', $data) === 1
            || preg_match('/^wal_up_confirm:([1-9][0-9]{0,17})$/D', $data) === 1;
    }

    private function isAdminWalletCallback(string $data): bool
    {
        return preg_match('/^admin_wal_(credit|debit|bonus|grace|tx):([1-9][0-9]{0,17})$/D', $data) === 1;
    }

    private function handleWalletCallback(int $user, string $data, ?array $callback): bool
    {
        if (! $this->isWalletCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if ($data === 'wal_home') {
            $this->showWalletHome($user);

            return true;
        }
        if ($data === 'wal_add') {
            $this->showWalletAddFunds($user);

            return true;
        }
        if ($data === 'wal_custom') {
            $this->setAuthorInputState($user, 'wal_custom_amount');
            $min = RevenueLimitService::formatUsdShort((int) config('bot.wallet_topup_min_cents', 500));
            $max = RevenueLimitService::formatUsdShort((int) config('bot.wallet_topup_max_cents', 500000));
            $this->send($user, $this->authorUi($user, 'wal_custom_prompt', ['min' => $min, 'max' => $max]), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'wal_add']],
            ]);

            return true;
        }
        if ($data === 'wal_autorenew_toggle') {
            $sub = RevenueLimitService::ensureSubscription($user);
            $next = (int) $sub['auto_renew'] === 1 ? 0 : 1;
            $this->query('UPDATE bot_platform_subscriptions SET auto_renew = ?, updated_at = ? WHERE id = ?', [$next, time(), (int) $sub['id']]);
            $this->showSubscription($user);

            return true;
        }
        if (preg_match('/^wal_amt:([0-9]{1,8})$/D', $data, $m)) {
            $this->showWalletProviders($user, (int) $m[1]);

            return true;
        }
        if (preg_match('/^wal_pay:([0-9]{1,8}):([a-z0-9_]+)$/D', $data, $m)) {
            $this->createWalletTopUpInvoice($user, (int) $m[1], $m[2]);

            return true;
        }
        if (preg_match('/^wal_tx:([0-9]{1,6})$/D', $data, $m)) {
            $this->showWalletTransactions($user, max(1, (int) $m[1]));

            return true;
        }
        if (preg_match('/^wal_up_preview:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $this->showUpgradePreview($user, (int) $m[1]);

            return true;
        }
        if (preg_match('/^wal_up_confirm:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $res = WalletService::processUpgrade($user, (int) $m[1]);
            if (! ($res['ok'] ?? false)) {
                $this->send($user, $this->authorUi($user, 'wal_upgrade_insufficient'), [
                    [['text' => $this->authorUi($user, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']],
                    [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_subscription']],
                ]);

                return true;
            }
            $this->send($user, $this->authorUi($user, 'rev_upgraded_confirm', [
                'plan' => (string) $res['plan']['name'],
                'price' => RevenueLimitService::formatUsdShort((int) $res['plan']['monthly_price_cents']),
            ]), [
                [['text' => $this->authorUi($user, 'btn_rev_my_sub'), 'callback_data' => 'acc_subscription']],
            ]);

            return true;
        }

        return false;
    }

    private function handleWalletInput(int $user, string $state, string $text): bool
    {
        if ($state !== 'wal_custom_amount') {
            return false;
        }
        $cents = $this->parseUsdInputToCents($text);
        $min = (int) config('bot.wallet_topup_min_cents', 500);
        $max = (int) config('bot.wallet_topup_max_cents', 500000);
        if ($cents === null || $cents < $min || $cents > $max) {
            $this->send($user, $this->authorUi($user, 'wal_custom_invalid', [
                'min' => RevenueLimitService::formatUsdShort($min),
                'max' => RevenueLimitService::formatUsdShort($max),
            ]), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'wal_add']],
            ]);

            return true;
        }
        $this->setAuthorInputState($user, null);
        $this->showWalletProviders($user, $cents);

        return true;
    }

    private function showWalletHome(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $wallet = WalletService::ensureWallet($user);
        $balance = (int) $wallet['balance_minor'];
        $debt = (int) $wallet['debt_minor'];
        $sub = RevenueLimitService::ensureSubscription($user);
        $plan = RevenueLimitService::planById((int) $sub['plan_id']);
        $planName = (string) ($plan['name'] ?? 'Free');
        $price = (int) ($plan['monthly_price_cents'] ?? 0);
        $nextDate = (new DateTimeImmutable('@'.(int) $sub['period_end']))->setTimezone(new DateTimeZone('UTC'))->format('F j, Y');
        $autoText = (int) $sub['auto_renew'] === 1
            ? $this->authorUi($user, 'wal_enabled')
            : $this->authorUi($user, 'wal_disabled');

        $text = $this->authorUi($user, 'wal_home', [
            'balance' => RevenueLimitService::formatUsd($balance),
            'plan' => $planName,
            'price' => RevenueLimitService::formatUsd($price),
            'next' => $nextDate,
            'auto' => $autoText,
        ]);

        if ($debt > 0) {
            $text .= "\n\n".$this->authorUi($user, 'wal_debt_warning', ['debt' => RevenueLimitService::formatUsd($debt)]);
        } elseif ($balance < $price && (int) $sub['auto_renew'] === 1) {
            $text .= "\n\n".$this->authorUi($user, 'wal_shortfall_warning', [
                'required' => RevenueLimitService::formatUsd($price - $balance),
            ]);
        }

        $buttons = [
            [['text' => $this->authorUi($user, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']],
            [['text' => $this->authorUi($user, 'btn_wal_history'), 'callback_data' => 'wal_tx:1']],
            [['text' => $this->authorUi($user, 'btn_wal_manage_sub'), 'callback_data' => 'acc_subscription']],
            [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_home']],
        ];
        $this->send($user, $text, $buttons);
    }

    private function showWalletAddFunds(int $user): void
    {
        $presets = (array) config('bot.wallet_preset_amounts', [10, 20, 30, 50, 100, 200]);
        $min = RevenueLimitService::formatUsdShort((int) config('bot.wallet_topup_min_cents', 500));
        $buttons = [];
        foreach (array_chunk($presets, 3) as $chunk) {
            $row = [];
            foreach ($chunk as $dollars) {
                $cents = ((int) $dollars) * 100;
                $row[] = ['text' => '$'.(int) $dollars, 'callback_data' => "wal_amt:{$cents}"];
            }
            $buttons[] = $row;
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_wal_custom'), 'callback_data' => 'wal_custom']];
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'wal_home']];
        $this->send($user, $this->authorUi($user, 'wal_add_title', ['min' => $min]), $buttons);
    }

    private function showWalletProviders(int $user, int $usdCents): void
    {
        $systems = $this->query(
            'SELECT id, provider, title FROM bot_payment_systems WHERE store_id = 0 AND enabled = 1 ORDER BY id',
        )->fetchAll();
        $buttons = [];
        foreach ($systems as $sys) {
            $provider = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $sys['provider'])) ?: 'external';
            $buttons[] = [['text' => (string) $sys['title'], 'callback_data' => "wal_pay:{$usdCents}:{$provider}"]];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'wal_add']];
        $msgKey = $systems !== [] ? 'wal_choose_provider' : 'wal_no_providers';
        $this->send($user, $this->authorUi($user, $msgKey, ['amount' => RevenueLimitService::formatUsd($usdCents)]), $buttons);
    }

    private function createWalletTopUpInvoice(int $user, int $usdCents, string $provider): void
    {
        $wallet = WalletService::ensureWallet($user);
        $ref = 'topup_'.bin2hex(random_bytes(8));
        $now = time();
        $this->query(
            'INSERT INTO bot_platform_topups (user_id, wallet_id, provider, reference, usd_cents, original_amount_minor, original_currency, fx_rate_per_usd, fee_cents, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [$user, (int) $wallet['id'], $provider, $ref, $usdCents, $usdCents, 'USD', '1.0000000000', 'pending', $now, $now],
        );
        $this->send($user, $this->authorUi($user, 'wal_topup_created', [
            'ref' => $ref,
            'amount' => RevenueLimitService::formatUsd($usdCents),
            'provider' => $provider,
        ]), [
            [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'wal_home']],
        ]);
    }

    private function showWalletTransactions(int $user, int $page): void
    {
        $data = WalletService::getTransactions($user, $page, 8);
        $lines = [$this->authorUi($user, 'wal_history_title')];
        if ($data['items'] === []) {
            $lines[] = $this->authorUi($user, 'wal_history_empty');
        } else {
            foreach ($data['items'] as $tx) {
                $date = (new DateTimeImmutable('@'.(int) $tx['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('F j');
                $sign = in_array($tx['type'], WalletService::CREDIT_TYPES, true) ? '+' : '-';
                $amt = RevenueLimitService::formatUsd((int) $tx['amount_minor']);
                $desc = trim((string) ($tx['description'] ?? $tx['type']));
                $lines[] = "{$date}\n{$sign} {$amt} — {$desc}";
            }
        }
        $nav = [];
        if ($data['page'] > 1) {
            $nav[] = ['text' => '⬅️', 'callback_data' => 'wal_tx:'.($data['page'] - 1)];
        }
        if ($data['page'] < $data['pages']) {
            $nav[] = ['text' => '➡️', 'callback_data' => 'wal_tx:'.($data['page'] + 1)];
        }
        $buttons = [];
        if ($nav !== []) {
            $buttons[] = $nav;
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'wal_home']];
        $this->send($user, implode("\n\n", $lines), $buttons);
    }

    private function showUpgradePreview(int $user, int $newPlanId): void
    {
        $quote = WalletService::calculateUpgradeProration($user, $newPlanId);
        if (! ($quote['ok'] ?? false)) {
            $this->showPlanSelector($user);

            return;
        }
        $nextDate = (new DateTimeImmutable('@'.(int) $quote['period_end']))->setTimezone(new DateTimeZone('UTC'))->format('F j, Y');
        $text = $this->authorUi($user, 'wal_upgrade_preview', [
            'from' => (string) $quote['current_plan']['name'],
            'to' => (string) $quote['new_plan']['name'],
            'cost' => RevenueLimitService::formatUsd((int) $quote['cost_cents']),
            'balance' => RevenueLimitService::formatUsd((int) $quote['current_balance']),
            'after' => RevenueLimitService::formatUsd((int) $quote['balance_after']),
            'next' => $nextDate,
        ]);
        $buttons = [];
        if ($quote['can_afford']) {
            $buttons[] = [['text' => $this->authorUi($user, 'btn_wal_confirm_upgrade'), 'callback_data' => "wal_up_confirm:{$newPlanId}"]];
        } else {
            $text .= "\n\n".$this->authorUi($user, 'wal_shortfall_warning', [
                'required' => RevenueLimitService::formatUsd((int) $quote['shortfall_cents']),
            ]);
            $buttons[] = [['text' => $this->authorUi($user, 'btn_wal_add_funds'), 'callback_data' => 'wal_add']];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'rev_upgrade']];
        $this->send($user, $text, $buttons);
    }

    // ───────────────────────── Admin Wallet Controls ─────────────────────────

    private function handleAdminWalletCallback(int $admin, string $data, ?array $callback): bool
    {
        if (! preg_match('/^admin_wal_(credit|debit|bonus|grace|tx):([1-9][0-9]{0,17})$/D', $data, $m)) {
            return false;
        }
        $this->answer($callback);
        $action = $m[1];
        $target = (int) $m[2];
        if ($action === 'tx') {
            $hist = WalletService::getTransactions($target, 1, 10);
            $lines = ["📋 Transactions for {$target}:"];
            foreach ($hist['items'] as $tx) {
                $sign = in_array($tx['type'], WalletService::CREDIT_TYPES, true) ? '+' : '-';
                $lines[] = "#{$tx['id']} {$sign}".RevenueLimitService::formatUsd((int) $tx['amount_minor'])." ({$tx['type']}, {$tx['status']}) — {$tx['description']}";
            }
            if ($hist['items'] === []) {
                $lines[] = '—';
            }
            $this->send($admin, implode("\n", $lines), [
                [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'admin_plans']],
            ]);

            return true;
        }
        $this->setAuthorInputState($admin, "admin_wal_{$action}:{$target}");
        $prompt = $action === 'grace'
            ? "Send custom grace period days for user {$target} (e.g. 5)."
            : "Send amount and mandatory reason for {$action} on user {$target}\nFormat: 25.00 Reason text";
        $this->send($admin, $prompt, [
            [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
        ]);

        return true;
    }

    private function handleAdminWalletInput(int $admin, string $state, string $text): bool
    {
        if (! preg_match('/^admin_wal_(credit|debit|bonus|grace):([1-9][0-9]{0,17})$/D', $state, $m)) {
            return false;
        }
        $action = $m[1];
        $target = (int) $m[2];
        if ($action === 'grace') {
            if (! preg_match('/^[0-9]{1,3}$/D', trim($text))) {
                return true;
            }
            $sub = RevenueLimitService::ensureSubscription($target);
            $this->query('UPDATE bot_platform_subscriptions SET custom_grace_days = ?, updated_at = ? WHERE id = ?', [(int) trim($text), time(), (int) $sub['id']]);
            $this->setAuthorInputState($admin, null);
            $this->showAdminUserBillingCard($admin, $target);

            return true;
        }
        if (! preg_match('/^\$?([0-9]{1,7}(?:\.[0-9]{1,2})?)\s+(.+)$/sD', trim($text), $parts)) {
            $this->send($admin, 'Please provide BOTH amount and mandatory reason. Example: 25.00 Compensation', [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
            ]);

            return true;
        }
        $cents = $this->parseUsdInputToCents($parts[1]);
        $reason = trim($parts[2]);
        if ($cents === null || $cents <= 0 || $reason === '') {
            return true;
        }
        $this->setAuthorInputState($admin, null);
        if ($action === 'debit') {
            WalletService::debit($target, $cents, 'admin_debit', $reason, null, ['reason' => $reason], $admin);
        } elseif ($action === 'bonus') {
            WalletService::credit($target, $cents, 'bonus', $reason, null, ['reason' => $reason], $admin);
        } else {
            WalletService::credit($target, $cents, 'admin_credit', $reason, null, ['reason' => $reason], $admin);
        }
        $this->showAdminUserBillingCard($admin, $target);

        return true;
    }
}
