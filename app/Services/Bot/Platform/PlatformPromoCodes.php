<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Platform-level promo codes that grant a seller subscription plan for a given duration.
 */
trait PlatformPromoCodes
{
    private function isSellerPromoCallback(string $data): bool
    {
        return $data === 'acc_promo';
    }

    private function isAdminPromoCallback(string $data): bool
    {
        return in_array($data, ['admin_promos', 'admin_promo_new'], true)
            || preg_match('/^admin_promo_plan:([1-9][0-9]{0,17})$/D', $data) === 1
            || preg_match('/^admin_promo_days:([1-9][0-9]{0,17}):([0-9]{1,4})$/D', $data) === 1
            || preg_match('/^admin_promo_max:([1-9][0-9]{0,17}):([0-9]{1,4}):([0-9]{1,6})$/D', $data) === 1
            || preg_match('/^admin_promo_(?:info|toggle|del):([1-9][0-9]{0,17})$/D', $data) === 1;
    }

    private function handleSellerPromoCallback(int $user, string $data, ?array $callback): bool
    {
        if (! $this->isSellerPromoCallback($data)) {
            return false;
        }
        $this->answer($callback);
        $this->setAuthorInputState($user, 'seller_promo_redeem');
        $this->send($user, $this->authorUi($user, 'pp_redeem_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_subscription']],
        ]);

        return true;
    }

    private function handleSellerPromoInput(int $user, string $state, string $text): bool
    {
        if ($state !== 'seller_promo_redeem') {
            return false;
        }
        $result = RevenueLimitService::redeemPlatformPromo($user, $text);
        if (! $result['ok']) {
            $errKey = match ($result['error'] ?? 'not_found') {
                'disabled' => 'pp_err_disabled',
                'expired' => 'pp_err_expired',
                'limit_reached' => 'pp_err_limit',
                'already_used' => 'pp_err_used',
                default => 'pp_err_not_found',
            };
            $this->send($user, $this->authorUi($user, $errKey), [
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'acc_subscription']],
            ]);

            return true;
        }

        $this->setAuthorInputState($user, null);
        $planName = (string) ($result['plan']['name'] ?? '—');
        if ($result['duration_days'] !== null) {
            $date = (new DateTimeImmutable('@'.(int) $result['period_end']))->setTimezone(new DateTimeZone('UTC'))->format('d.m.Y');
            $msg = $this->authorUi($user, 'pp_redeem_ok_days', [
                'code' => (string) $result['code'],
                'plan' => $planName,
                'days' => (string) $result['duration_days'],
                'date' => $date,
            ]);
        } else {
            $msg = $this->authorUi($user, 'pp_redeem_ok_forever', [
                'code' => (string) $result['code'],
                'plan' => $planName,
            ]);
        }
        $this->send($user, $msg, [
            [['text' => $this->authorUi($user, 'btn_rev_my_sub'), 'callback_data' => 'acc_subscription']],
        ]);

        return true;
    }

    private function handleAdminPromoCallback(int $admin, string $data, ?array $callback): bool
    {
        if (! $this->isAdminPromoCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if ($data === 'admin_promos') {
            $this->showAdminPromosMenu($admin);

            return true;
        }
        if ($data === 'admin_promo_new') {
            $this->showAdminPromoPlanPicker($admin);

            return true;
        }
        if (preg_match('/^admin_promo_plan:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $this->showAdminPromoDaysPicker($admin, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_promo_days:([1-9][0-9]{0,17}):([0-9]{1,4})$/D', $data, $m)) {
            $this->showAdminPromoMaxUsesPicker($admin, (int) $m[1], (int) $m[2]);

            return true;
        }
        if (preg_match('/^admin_promo_max:([1-9][0-9]{0,17}):([0-9]{1,4}):([0-9]{1,6})$/D', $data, $m)) {
            $planId = (int) $m[1];
            $days = (int) $m[2];
            $maxUses = (int) $m[3];
            $plan = RevenueLimitService::planById($planId);
            if ($plan === null) {
                $this->showAdminPromosMenu($admin);

                return true;
            }
            $this->setAuthorInputState($admin, "admin_promo_code:{$planId}:{$days}:{$maxUses}");
            $this->send($admin, $this->authorUi($admin, 'pp_admin_code_prompt', [
                'plan' => (string) $plan['name'],
                'duration' => $this->formatPromoDuration($admin, $days),
                'max' => $maxUses > 0 ? (string) $maxUses : $this->authorUi($admin, 'pp_unlimited'),
            ]), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']],
            ]);

            return true;
        }
        if (preg_match('/^admin_promo_info:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $this->showAdminPromoCard($admin, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_promo_toggle:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $id = (int) $m[1];
            $promo = $this->query('SELECT * FROM bot_platform_promo_codes WHERE id = ?', [$id])->fetch();
            if ($promo) {
                $next = (int) $promo['enabled'] === 1 ? 0 : 1;
                $this->query('UPDATE bot_platform_promo_codes SET enabled = ?, updated_at = ? WHERE id = ?', [$next, time(), $id]);
            }
            $this->showAdminPromoCard($admin, $id);

            return true;
        }
        if (preg_match('/^admin_promo_del:([1-9][0-9]{0,17})$/D', $data, $m)) {
            $id = (int) $m[1];
            $this->query('DELETE FROM bot_platform_promo_codes WHERE id = ?', [$id]);
            $this->showAdminPromosMenu($admin);

            return true;
        }

        return false;
    }

    private function handleAdminPromoInput(int $admin, string $state, string $text): bool
    {
        if (! preg_match('/^admin_promo_code:([1-9][0-9]{0,17}):([0-9]{1,4}):([0-9]{1,6})$/D', $state, $m)) {
            return false;
        }
        $planId = (int) $m[1];
        $days = (int) $m[2];
        $maxUses = (int) $m[3];
        $code = strtoupper(trim($text));
        if (! preg_match('/^[A-Z0-9_-]{2,64}$/D', $code)) {
            $this->send($admin, $this->authorUi($admin, 'pp_admin_code_invalid'), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']],
            ]);

            return true;
        }
        $exists = $this->query('SELECT 1 FROM bot_platform_promo_codes WHERE code = ?', [$code])->fetchColumn();
        if ($exists !== false) {
            $this->send($admin, $this->authorUi($admin, 'pp_admin_code_exists', ['code' => $code]), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']],
            ]);

            return true;
        }

        $now = time();
        $this->query(
            'INSERT INTO bot_platform_promo_codes (code, plan_id, duration_days, max_uses, uses, expires_at, enabled, note, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, NULL, 1, NULL, ?, ?, ?)',
            [$code, $planId, $days, $maxUses, $admin, $now, $now],
        );
        $promoId = (int) $this->query('SELECT id FROM bot_platform_promo_codes WHERE code = ?', [$code])->fetchColumn();
        $this->setAuthorInputState($admin, null);
        $this->showAdminPromoCard($admin, $promoId);

        return true;
    }

    private function showAdminPromosMenu(int $admin): void
    {
        $this->setAuthorInputState($admin, null);
        $rows = $this->query(
            'SELECT p.*, pl.name AS plan_name
             FROM bot_platform_promo_codes p
             LEFT JOIN bot_platform_plans pl ON pl.id = p.plan_id
             ORDER BY p.id DESC
             LIMIT 30',
        )->fetchAll();

        $buttons = [
            [['text' => $this->authorUi($admin, 'btn_pp_new'), 'callback_data' => 'admin_promo_new']],
        ];
        $lines = [$this->authorUi($admin, 'pp_admin_title')];
        if ($rows === []) {
            $lines[] = $this->authorUi($admin, 'pp_admin_empty');
        } else {
            foreach ($rows as $row) {
                $status = (int) $row['enabled'] === 1 ? '●' : '○';
                $max = (int) $row['max_uses'] > 0 ? (string) $row['max_uses'] : '∞';
                $dur = $this->formatPromoDuration($admin, (int) $row['duration_days']);
                $label = "{$status} {$row['code']} · {$row['plan_name']} · {$dur} ({$row['uses']}/{$max})";
                $buttons[] = [['text' => $label, 'callback_data' => "admin_promo_info:{$row['id']}"]];
            }
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'platform_admin']];
        $this->send($admin, implode("\n\n", $lines), $buttons);
    }

    private function showAdminPromoPlanPicker(int $admin): void
    {
        $buttons = [];
        foreach (RevenueLimitService::plans(false) as $plan) {
            $buttons[] = [['text' => (string) $plan['name'], 'callback_data' => "admin_promo_plan:{$plan['id']}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']];
        $this->send($admin, $this->authorUi($admin, 'pp_admin_pick_plan'), $buttons);
    }

    private function showAdminPromoDaysPicker(int $admin, int $planId): void
    {
        $plan = RevenueLimitService::planById($planId);
        if ($plan === null) {
            $this->showAdminPromosMenu($admin);

            return;
        }
        $presets = [7, 14, 30, 90, 180, 365, 0];
        $buttons = [];
        $row = [];
        foreach ($presets as $days) {
            $row[] = ['text' => $this->formatPromoDuration($admin, $days), 'callback_data' => "admin_promo_days:{$planId}:{$days}"];
            if (count($row) === 2) {
                $buttons[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $buttons[] = $row;
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']];
        $this->send($admin, $this->authorUi($admin, 'pp_admin_pick_days', ['plan' => (string) $plan['name']]), $buttons);
    }

    private function showAdminPromoMaxUsesPicker(int $admin, int $planId, int $days): void
    {
        $plan = RevenueLimitService::planById($planId);
        if ($plan === null) {
            $this->showAdminPromosMenu($admin);

            return;
        }
        $buttons = [
            [
                ['text' => '1', 'callback_data' => "admin_promo_max:{$planId}:{$days}:1"],
                ['text' => '10', 'callback_data' => "admin_promo_max:{$planId}:{$days}:10"],
            ],
            [
                ['text' => '50', 'callback_data' => "admin_promo_max:{$planId}:{$days}:50"],
                ['text' => '100', 'callback_data' => "admin_promo_max:{$planId}:{$days}:100"],
            ],
            [['text' => $this->authorUi($admin, 'pp_unlimited'), 'callback_data' => "admin_promo_max:{$planId}:{$days}:0"]],
            [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_promos']],
        ];
        $this->send($admin, $this->authorUi($admin, 'pp_admin_pick_max', [
            'plan' => (string) $plan['name'],
            'duration' => $this->formatPromoDuration($admin, $days),
        ]), $buttons);
    }

    private function showAdminPromoCard(int $admin, int $promoId): void
    {
        $row = $this->query(
            'SELECT p.*, pl.name AS plan_name
             FROM bot_platform_promo_codes p
             LEFT JOIN bot_platform_plans pl ON pl.id = p.plan_id
             WHERE p.id = ?',
            [$promoId],
        )->fetch();
        if (! $row) {
            $this->showAdminPromosMenu($admin);

            return;
        }
        $enabled = (int) $row['enabled'] === 1;
        $max = (int) $row['max_uses'] > 0 ? (string) $row['max_uses'] : $this->authorUi($admin, 'pp_unlimited');
        $text = $this->authorUi($admin, 'pp_admin_card', [
            'code' => (string) $row['code'],
            'plan' => (string) ($row['plan_name'] ?? '—'),
            'duration' => $this->formatPromoDuration($admin, (int) $row['duration_days']),
            'uses' => (string) $row['uses'],
            'max' => $max,
            'status' => $this->authorUi($admin, $enabled ? 'pp_status_on' : 'pp_status_off'),
        ]);
        $this->send($admin, $text, [
            [
                ['text' => $this->authorUi($admin, $enabled ? 'btn_rev_disable' : 'btn_rev_enable'), 'callback_data' => "admin_promo_toggle:{$promoId}"],
                ['text' => $this->authorUi($admin, 'btn_pp_delete'), 'callback_data' => "admin_promo_del:{$promoId}"],
            ],
            [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'admin_promos']],
        ]);
    }

    private function formatPromoDuration(int $user, int $days): string
    {
        return $days > 0
            ? $this->authorUi($user, 'pp_days', ['days' => (string) $days])
            : $this->authorUi($user, 'pp_forever');
    }
}
