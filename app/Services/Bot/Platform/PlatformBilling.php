<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Seller subscription/usage UI and platform-admin plan/limit management inside the main bot.
 */
trait PlatformBilling
{
    private function isBillingCallback(string $data): bool
    {
        return in_array($data, ['acc_subscription', 'rev_upgrade'], true)
            || str_starts_with($data, 'rev_plan_up:')
            || str_starts_with($data, 'rev_plan_down:');
    }

    private function isAdminBillingCallback(string $data): bool
    {
        return in_array($data, ['admin_plans', 'admin_billing_user'], true)
            || preg_match('/^admin_plan(?:_toggle|_unlim|_edit)?:([1-9][0-9]{0,17})(?::([a-z_]+))?$/D', $data) === 1
            || preg_match('/^admin_user_plan:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D', $data) === 1
            || preg_match('/^admin_user_limit:([1-9][0-9]{0,17})$/D', $data) === 1
            || preg_match('/^admin_user_unlim:([1-9][0-9]{0,17})$/D', $data) === 1
            || preg_match('/^admin_user_reset_limit:([1-9][0-9]{0,17})$/D', $data) === 1;
    }

    private function handleBillingCallback(int $user, string $data, ?array $callback): bool
    {
        if (! $this->isBillingCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if ($data === 'acc_subscription') {
            $this->showSubscription($user);

            return true;
        }
        if ($data === 'rev_upgrade') {
            $this->showPlanSelector($user);

            return true;
        }
        if (str_starts_with($data, 'rev_plan_up:')) {
            $planId = (int) substr($data, strlen('rev_plan_up:'));
            $plan = RevenueLimitService::planById($planId);
            if ($plan === null || (int) $plan['is_active'] !== 1) {
                $this->showPlanSelector($user);

                return true;
            }
            RevenueLimitService::upgradePlan($user, $planId, $user, 'User plan upgrade');
            $this->send($user, $this->authorUi($user, 'rev_upgraded_confirm', [
                'plan' => (string) $plan['name'],
                'price' => RevenueLimitService::formatUsdShort((int) $plan['monthly_price_cents']),
            ]), [
                [['text' => $this->authorUi($user, 'btn_rev_my_sub'), 'callback_data' => 'acc_subscription']],
            ]);

            return true;
        }
        if (str_starts_with($data, 'rev_plan_down:')) {
            $planId = (int) substr($data, strlen('rev_plan_down:'));
            $plan = RevenueLimitService::planById($planId);
            if ($plan === null || (int) $plan['is_active'] !== 1) {
                $this->showPlanSelector($user);

                return true;
            }
            $result = RevenueLimitService::scheduleDowngrade($user, $planId, $user, 'User scheduled downgrade');
            $date = (new DateTimeImmutable('@'.(int) $result['effective_at']))->setTimezone($this->timezone)->format('F j');
            $this->send($user, $this->authorUi($user, 'rev_downgrade_scheduled', [
                'plan' => (string) $plan['name'],
                'date' => $date,
            ]), [
                [['text' => $this->authorUi($user, 'btn_rev_my_sub'), 'callback_data' => 'acc_subscription']],
            ]);

            return true;
        }

        return false;
    }

    private function showSubscription(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $summary = RevenueLimitService::usageSummary($user);
        $plan = $summary['plan'];
        $planName = (string) ($plan['name'] ?? 'Free');
        $volume = RevenueLimitService::formatUsd((int) $summary['revenue_cents']);
        $resetDate = (new DateTimeImmutable('@'.(int) $summary['reset_at']))->setTimezone(new DateTimeZone('UTC'))->format('F j');

        if ($summary['is_unlimited']) {
            $text = $this->authorUi($user, 'rev_sub_unlimited', [
                'plan' => $planName,
                'volume' => $volume,
            ]);
        } else {
            $indicator = match ($summary['color']) {
                'limit' => '⛔',
                'red' => '🔴',
                'orange' => '🟠',
                default => '🟢',
            };
            $text = $this->authorUi($user, 'rev_sub_limited', [
                'plan' => $planName,
                'volume' => $volume,
                'limit' => RevenueLimitService::formatUsd((int) $summary['limit_cents']),
                'bar' => $indicator.' '.$summary['progress_bar'],
                'remaining' => RevenueLimitService::formatUsd((int) $summary['remaining_cents']),
                'reset' => $resetDate,
            ]);
        }

        if ($summary['pending_plan'] !== null) {
            $text .= "\n\n".$this->authorUi($user, 'rev_pending_downgrade_note', [
                'plan' => (string) $summary['pending_plan']['name'],
                'date' => $resetDate,
            ]);
        }

        // Inline Jogos Balance block to avoid an extra navigation level.
        $wallet = WalletService::ensureWallet($user);
        $balance = (int) $wallet['balance_minor'];
        $debt = (int) $wallet['debt_minor'];
        $sub = $summary['subscription'];
        $price = (int) ($plan['monthly_price_cents'] ?? 0);
        $nextDate = (new DateTimeImmutable('@'.(int) $sub['period_end']))->setTimezone(new DateTimeZone('UTC'))->format('F j, Y');
        $autoText = (int) $sub['auto_renew'] === 1
            ? $this->authorUi($user, 'wal_enabled')
            : $this->authorUi($user, 'wal_disabled');

        $isFreePlan = ($plan['slug'] ?? '') === 'free' || $price <= 0;
        $text .= "\n\n".$this->authorUi($user, $isFreePlan ? 'wal_home_free' : 'wal_home', [
            'balance' => RevenueLimitService::formatUsd($balance),
            'plan' => $planName,
            'price' => RevenueLimitService::formatUsd($price),
            'next' => $nextDate,
            'auto' => $autoText,
        ]);

        if ($debt > 0) {
            $text .= "\n\n".$this->authorUi($user, 'wal_debt_warning', ['debt' => RevenueLimitService::formatUsd($debt)]);
        } elseif (! $isFreePlan && $balance < $price && (int) $sub['auto_renew'] === 1) {
            $text .= "\n\n".$this->authorUi($user, 'wal_shortfall_warning', [
                'required' => RevenueLimitService::formatUsd($price - $balance),
            ]);
        }

        $buttons = [
            [['text' => $this->authorUi($user, 'btn_rev_upgrade'), 'callback_data' => 'rev_upgrade']],
            [['text' => $this->authorUi($user, 'btn_pp_redeem'), 'callback_data' => 'acc_promo']],
            [
                ['text' => $this->authorUi($user, 'btn_wal_add_funds'), 'callback_data' => 'wal_add'],
                ['text' => $this->authorUi($user, 'btn_wal_history'), 'callback_data' => 'wal_tx:1'],
            ],
            [['text' => $this->authorUi($user, (int) $sub['auto_renew'] === 1 ? 'btn_wal_autorenew_off' : 'btn_wal_autorenew_on'), 'callback_data' => 'wal_autorenew_toggle']],
            [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_home']],
        ];
        $entities = \App\Services\Bot\Telegram\TelegramApi::boldHeadingEntities($text);
        $balanceHeading = $this->authorUi($user, 'kb_balance');
        $pos = strpos($text, $balanceHeading);
        if ($pos !== false) {
            $utf16Offset = intdiv(strlen(mb_convert_encoding(substr($text, 0, $pos), 'UTF-16LE', 'UTF-8')), 2);
            $utf16Length = intdiv(strlen(mb_convert_encoding($balanceHeading, 'UTF-16LE', 'UTF-8')), 2);
            $entities[] = ['type' => 'bold', 'offset' => $utf16Offset, 'length' => $utf16Length];
        }
        ($this->controller)('sendMessage', [
            'chat_id' => $user,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $buttons],
            'entities' => $entities,
        ]);
    }

    private function showPlanSelector(int $user): void
    {
        $summary = RevenueLimitService::usageSummary($user);
        $currentPlan = $summary['plan'];
        $currentPrice = (int) ($currentPlan['monthly_price_cents'] ?? 0);
        $currentId = (int) ($currentPlan['id'] ?? 0);
        $perMonth = $this->authorUi($user, 'rev_per_month');
        $priceLabel = $this->authorUi($user, 'rev_plan_price_label');
        $limitLabel = $this->authorUi($user, 'rev_plan_limit_label');
        $currentBadge = $this->authorUi($user, 'rev_plan_current_badge');

        $blocks = [$this->authorUi($user, 'rev_plans_title')];
        $buttons = [];
        $boldPlanHeaders = [];
        foreach (RevenueLimitService::plans(true) as $plan) {
            $pid = (int) $plan['id'];
            $price = RevenueLimitService::formatUsdShort((int) $plan['monthly_price_cents']).$perMonth;
            $limitText = (int) $plan['is_unlimited'] === 1 || $plan['monthly_revenue_limit_cents'] === null
                ? $this->authorUi($user, 'rev_unlimited_label')
                : RevenueLimitService::formatUsdShort((int) $plan['monthly_revenue_limit_cents']).$perMonth;
            $isCurrent = $pid === $currentId;
            $header = ($isCurrent ? '● ' : '').$plan['name'].($isCurrent ? $currentBadge : '');
            $boldPlanHeaders[] = $header;
            $blocks[] = "{$header}\n{$priceLabel}: {$price}\n{$limitLabel}: {$limitText}";
            if ($isCurrent) {
                continue;
            }
            $isUpgrade = (int) $plan['monthly_price_cents'] >= $currentPrice;
            $label = ($isUpgrade ? '⬆️ ' : '⬇️ ')."{$plan['name']} ({$price})";
            $buttons[] = [['text' => $label, 'callback_data' => ($isUpgrade ? 'wal_up_preview:' : 'rev_plan_down:').$pid]];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'acc_subscription']];
        $text = implode("\n\n", $blocks);
        $entities = \App\Services\Bot\Telegram\TelegramApi::boldHeadingEntities($text);
        foreach ($boldPlanHeaders as $header) {
            $pos = strpos($text, $header);
            if ($pos !== false) {
                $utf16Offset = intdiv(strlen(mb_convert_encoding(substr($text, 0, $pos), 'UTF-16LE', 'UTF-8')), 2);
                $utf16Length = intdiv(strlen(mb_convert_encoding($header, 'UTF-16LE', 'UTF-8')), 2);
                $entities[] = ['type' => 'bold', 'offset' => $utf16Offset, 'length' => $utf16Length];
            }
        }
        ($this->controller)('sendMessage', [
            'chat_id' => $user,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $buttons],
            'entities' => $entities,
        ]);
    }

    // ───────────────────────── Platform Admin Billing ─────────────────────────

    private function handleAdminBillingCallback(int $admin, string $data, ?array $callback): bool
    {
        if (! $this->isAdminBillingCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if ($data === 'admin_plans') {
            $this->showAdminPlansMenu($admin);

            return true;
        }
        if ($data === 'admin_billing_user') {
            $this->setAuthorInputState($admin, 'admin_billing_user');
            $this->send($admin, $this->authorUi($admin, 'rev_admin_user_prompt'), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
            ]);

            return true;
        }
        if (preg_match('/^admin_plan:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $this->showAdminPlanCard($admin, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_plan_toggle:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $plan = RevenueLimitService::planById((int) $m[1]);
            if ($plan) {
                $this->query(
                    'UPDATE bot_platform_plans SET is_active = ?, updated_at = ? WHERE id = ?',
                    [(int) $plan['is_active'] === 1 ? 0 : 1, time(), (int) $plan['id']],
                );
            }
            $this->showAdminPlanCard($admin, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_plan_unlim:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $plan = RevenueLimitService::planById((int) $m[1]);
            if ($plan) {
                $next = (int) $plan['is_unlimited'] === 1 ? 0 : 1;
                $this->query(
                    'UPDATE bot_platform_plans SET is_unlimited = ?, monthly_revenue_limit_cents = ?, updated_at = ? WHERE id = ?',
                    [$next, $next === 1 ? null : ($plan['monthly_revenue_limit_cents'] ?? 5000), time(), (int) $plan['id']],
                );
            }
            $this->showAdminPlanCard($admin, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_plan_edit:([1-9][0-9]{0,17}):(name|price|limit|sort)$/D', $data, $m)) {
            $this->setAuthorInputState($admin, "admin_plan_edit:{$m[1]}:{$m[2]}");
            $fieldLabel = $this->authorUi($admin, 'rev_field_'.$m[2]);
            $this->send($admin, $this->authorUi($admin, 'rev_admin_plan_edit_prompt', ['field' => $fieldLabel]), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => "admin_plan:{$m[1]}"]],
            ]);

            return true;
        }
        if (preg_match('/^admin_user_plan:([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D', $data, $m)) {
            $targetUser = (int) $m[1];
            $planId = (int) $m[2];
            RevenueLimitService::upgradePlan($targetUser, $planId, $admin, 'Admin changed user plan');
            $this->showAdminUserBillingCard($admin, $targetUser);

            return true;
        }
        if (preg_match('/^admin_user_limit:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $this->setAuthorInputState($admin, "admin_user_limit:{$m[1]}");
            $this->send($admin, $this->authorUi($admin, 'rev_admin_limit_prompt', ['user' => $m[1]]), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
            ]);

            return true;
        }
        if (preg_match('/^admin_user_unlim:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $targetUser = (int) $m[1];
            RevenueLimitService::setCustomLimit($targetUser, null, true, $admin, 'Admin granted custom unlimited');
            $this->showAdminUserBillingCard($admin, $targetUser);

            return true;
        }
        if (preg_match('/^admin_user_reset_limit:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $targetUser = (int) $m[1];
            RevenueLimitService::setCustomLimit($targetUser, null, null, $admin, 'Admin cleared custom limit');
            $this->showAdminUserBillingCard($admin, $targetUser);

            return true;
        }

        return false;
    }

    private function handleAdminBillingInput(int $admin, string $state, string $text): bool
    {
        if ($state === 'admin_billing_user') {
            if (! preg_match('/^[1-9][0-9]{0,17}$/D', trim($text))) {
                $this->send($admin, $this->authorUi($admin, 'rev_admin_user_prompt'), [
                    [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
                ]);

                return true;
            }
            $this->setAuthorInputState($admin, null);
            $this->showAdminUserBillingCard($admin, (int) trim($text));

            return true;
        }
        if (preg_match('/^admin_plan_edit:([1-9][0-9]{0,17}):(name|price|limit|sort)$/D', $state, $m)) {
            $planId = (int) $m[1];
            $field = $m[2];
            $now = time();
            if ($field === 'name') {
                $value = trim($text);
                if ($value !== '') {
                    $this->query('UPDATE bot_platform_plans SET name = ?, updated_at = ? WHERE id = ?', [mb_substr($value, 0, 64), $now, $planId]);
                }
            } elseif ($field === 'price') {
                $cents = $this->parseUsdInputToCents($text);
                if ($cents !== null) {
                    $this->query('UPDATE bot_platform_plans SET monthly_price_cents = ?, updated_at = ? WHERE id = ?', [$cents, $now, $planId]);
                }
            } elseif ($field === 'limit') {
                $cents = $this->parseUsdInputToCents($text);
                if ($cents !== null) {
                    $this->query('UPDATE bot_platform_plans SET monthly_revenue_limit_cents = ?, is_unlimited = 0, updated_at = ? WHERE id = ?', [$cents, $now, $planId]);
                }
            } elseif ($field === 'sort' && preg_match('/^[0-9]{1,4}$/D', trim($text))) {
                $this->query('UPDATE bot_platform_plans SET sort_order = ?, updated_at = ? WHERE id = ?', [(int) trim($text), $now, $planId]);
            }
            $this->setAuthorInputState($admin, null);
            $this->showAdminPlanCard($admin, $planId);

            return true;
        }
        if (preg_match('/^admin_user_limit:([1-9][0-9]{0,17})$/D', $state, $m)) {
            $targetUser = (int) $m[1];
            $cents = $this->parseUsdInputToCents($text);
            if ($cents === null) {
                $this->send($admin, $this->authorUi($admin, 'rev_admin_limit_prompt', ['user' => (string) $targetUser]), [
                    [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_plans']],
                ]);

                return true;
            }
            $this->setAuthorInputState($admin, null);
            RevenueLimitService::setCustomLimit($targetUser, $cents, false, $admin, 'Admin set custom monthly limit');
            $this->showAdminUserBillingCard($admin, $targetUser);

            return true;
        }

        return false;
    }

    private function showAdminPlansMenu(int $admin): void
    {
        $this->setAuthorInputState($admin, null);
        $lines = [$this->authorUi($admin, 'rev_admin_plans_title')];
        $buttons = [];
        foreach (RevenueLimitService::plans(false) as $plan) {
            $status = (int) $plan['is_active'] === 1 ? '✅' : '🚫';
            $price = RevenueLimitService::formatUsdShort((int) $plan['monthly_price_cents']);
            $limit = (int) $plan['is_unlimited'] === 1 || $plan['monthly_revenue_limit_cents'] === null
                ? $this->authorUi($admin, 'rev_unlimited_label')
                : RevenueLimitService::formatUsdShort((int) $plan['monthly_revenue_limit_cents']);
            $lines[] = "{$status} {$plan['name']} — {$price}".$this->authorUi($admin, 'rev_per_month')." · {$limit} (#{$plan['sort_order']})";
            $buttons[] = [['text' => "{$status} {$plan['name']}", 'callback_data' => "admin_plan:{$plan['id']}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_rev_admin_user'), 'callback_data' => 'admin_billing_user']];
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_to_admin'), 'callback_data' => 'platform_admin']];
        $this->send($admin, implode("\n", $lines), $buttons);
    }

    private function showAdminPlanCard(int $admin, int $planId): void
    {
        $plan = RevenueLimitService::planById($planId);
        if (! $plan) {
            $this->showAdminPlansMenu($admin);

            return;
        }
        $limit = (int) $plan['is_unlimited'] === 1 || $plan['monthly_revenue_limit_cents'] === null
            ? $this->authorUi($admin, 'rev_unlimited_label')
            : RevenueLimitService::formatUsd((int) $plan['monthly_revenue_limit_cents']);
        $text = implode("\n", [
            "💳 {$plan['name']} ({$plan['slug']})",
            $this->authorUi($admin, 'rev_plan_price_label').': '.RevenueLimitService::formatUsd((int) $plan['monthly_price_cents']).$this->authorUi($admin, 'rev_per_month'),
            $this->authorUi($admin, 'rev_plan_card_limit').": {$limit}",
            $this->authorUi($admin, 'rev_plan_card_active').': '.$this->authorUi($admin, (int) $plan['is_active'] === 1 ? 'rev_yes' : 'rev_no'),
            $this->authorUi($admin, 'rev_plan_card_sort').": {$plan['sort_order']}",
        ]);
        $buttons = [
            [
                ['text' => '✏️ '.$this->authorUi($admin, 'rev_field_name'), 'callback_data' => "admin_plan_edit:{$planId}:name"],
                ['text' => '💵 '.$this->authorUi($admin, 'rev_field_price'), 'callback_data' => "admin_plan_edit:{$planId}:price"],
            ],
            [
                ['text' => '📊 '.$this->authorUi($admin, 'rev_field_limit'), 'callback_data' => "admin_plan_edit:{$planId}:limit"],
                ['text' => '🔢 '.$this->authorUi($admin, 'rev_field_sort'), 'callback_data' => "admin_plan_edit:{$planId}:sort"],
            ],
            [
                ['text' => $this->authorUi($admin, (int) $plan['is_unlimited'] === 1 ? 'btn_rev_set_limited' : 'btn_rev_set_unlimited'), 'callback_data' => "admin_plan_unlim:{$planId}"],
                ['text' => $this->authorUi($admin, (int) $plan['is_active'] === 1 ? 'btn_rev_disable' : 'btn_rev_enable'), 'callback_data' => "admin_plan_toggle:{$planId}"],
            ],
            [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'admin_plans']],
        ];
        $this->send($admin, $text, $buttons);
    }

    private function showAdminUserBillingCard(int $admin, int $targetUser): void
    {
        $summary = RevenueLimitService::usageSummary($targetUser);
        $plan = $summary['plan'];
        $limitStr = $summary['is_unlimited'] ? 'Unlimited' : RevenueLimitService::formatUsd((int) $summary['limit_cents']);
        $usageStr = $summary['is_unlimited'] ? '—' : number_format((float) $summary['percent'], 1, '.', '').'%';
        $resetDate = (new DateTimeImmutable('@'.(int) $summary['reset_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $history = $this->query(
            'SELECT action, from_plan_id, to_plan_id, old_limit_cents, new_limit_cents, created_at FROM bot_platform_plan_changes WHERE user_id = ? ORDER BY id DESC LIMIT 5',
            [$targetUser],
        )->fetchAll();
        $historyLines = [];
        foreach ($history as $row) {
            $when = (new DateTimeImmutable('@'.(int) $row['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i');
            $historyLines[] = "— {$when}: {$row['action']}";
        }
        $wallet = WalletService::ensureWallet($targetUser);
        $sub = $summary['subscription'];
        $totalTopUps = (int) $this->query("SELECT COALESCE(SUM(amount_minor), 0) FROM bot_platform_wallet_transactions WHERE user_id = ? AND type = 'top_up' AND status IN ('completed', 'reversed')", [$targetUser])->fetchColumn();
        $totalDebits = (int) $this->query("SELECT COALESCE(SUM(amount_minor), 0) FROM bot_platform_wallet_transactions WHERE user_id = ? AND type IN ('subscription_payment', 'subscription_upgrade', 'service_payment', 'admin_debit', 'payment_reversal') AND status IN ('completed', 'reversed')", [$targetUser])->fetchColumn();
        $text = implode("\n", [
            "👤 User ID: {$targetUser}",
            'Balance: '.RevenueLimitService::formatUsd((int) $wallet['balance_minor']).((int) $wallet['debt_minor'] > 0 ? ' (Debt: '.RevenueLimitService::formatUsd((int) $wallet['debt_minor']).')' : ''),
            'Total top-ups: '.RevenueLimitService::formatUsd($totalTopUps),
            'Total debits: '.RevenueLimitService::formatUsd($totalDebits),
            'Plan: '.($plan['name'] ?? '—')." ({$sub['status']})",
            'Auto-renew: '.((int) $sub['auto_renew'] === 1 ? 'Enabled' : 'Disabled'),
            'Lifetime revenue: '.RevenueLimitService::formatUsd((int) $summary['lifetime_cents']),
            'Period revenue: '.RevenueLimitService::formatUsd((int) $summary['revenue_cents'])." / {$limitStr}",
            "Usage: {$usageStr}",
            "Next reset: {$resetDate}",
            'Can accept payments: '.($summary['can_accept_payments'] ? 'Yes' : 'No'),
            ($sub['last_failure_reason'] ?? '') !== '' ? 'Last failure: '.$sub['last_failure_reason'] : '',
            '',
            'Plan history:',
            $historyLines !== [] ? implode("\n", $historyLines) : '—',
        ]);

        $planButtons = [];
        foreach (RevenueLimitService::plans(true) as $p) {
            $planButtons[] = ['text' => (string) $p['name'], 'callback_data' => "admin_user_plan:{$targetUser}:{$p['id']}"];
        }
        $buttons = array_chunk($planButtons, 2);
        $buttons[] = [
            ['text' => '➕ Credit', 'callback_data' => "admin_wal_credit:{$targetUser}"],
            ['text' => '➖ Debit', 'callback_data' => "admin_wal_debit:{$targetUser}"],
            ['text' => '🎁 Bonus', 'callback_data' => "admin_wal_bonus:{$targetUser}"],
        ];
        $buttons[] = [
            ['text' => '📋 Wallet TX', 'callback_data' => "admin_wal_tx:{$targetUser}"],
            ['text' => '⏳ Grace days', 'callback_data' => "admin_wal_grace:{$targetUser}"],
        ];
        $buttons[] = [
            ['text' => 'Custom limit', 'callback_data' => "admin_user_limit:{$targetUser}"],
            ['text' => 'Unlimited', 'callback_data' => "admin_user_unlim:{$targetUser}"],
        ];
        $buttons[] = [['text' => 'Clear custom limit', 'callback_data' => "admin_user_reset_limit:{$targetUser}"]];
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'admin_plans']];
        $this->send($admin, $text, $buttons);
    }

    private function parseUsdInputToCents(string $input): ?int
    {
        $clean = str_replace(['$', ',', ' '], '', trim($input));
        if (! preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', $clean, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
