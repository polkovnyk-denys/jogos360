<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Payments\CheckoutService;

trait PromoAdministration
{
    private function hasActivePromos(?int $courseId = null): bool
    {
        $now = time();
        if ($courseId === null) {
            return $this->row(
                'SELECT 1 FROM {{read:promo_codes}} WHERE enabled = 1 AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
                [$now],
            ) !== null;
        }

        return $this->row(
            'SELECT 1 FROM {{read:promo_codes}} WHERE enabled = 1 AND course_id IN (0, ?) AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [$courseId, $now],
        ) !== null;
    }

    private function hasActiveProductPromos(int $productId): bool
    {
        return $this->row(
            'SELECT 1 FROM {{read:promo_codes}}
             WHERE enabled = 1 AND product_id IN (0, ?) AND course_id = 0
               AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [$productId, time()],
        ) !== null;
    }

    private function findValidPromo(string $code, int $courseId): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }

        return $this->row(
            'SELECT * FROM {{read:promo_codes}}
             WHERE code = ? AND enabled = 1 AND course_id IN (0, ?)
               AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?)',
            [$normalized, $courseId, time()],
        );
    }

    private function promoList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $promos = $this->query(
            'SELECT * FROM {{read:promo_codes}} ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_promo_new'), 'cb_promo_new')]];
        foreach (array_slice($promos, 0, BotConfig::PAGE) as $promo) {
            $status = $promo['enabled'] ? '●' : '○';
            $limitText = $promo['max_uses'] ? "{$promo['uses']}/{$promo['max_uses']}" : (string) $promo['uses'];
            $buttons[] = [$this->button("{$status} {$promo['code']} · -{$promo['percent']}% · {$limitText}", "cb_promo_info:{$promo['id']}")];
        }
        $this->send($user, $this->adminUi($user, 'promo_title'), $this->pages(
            $user, $buttons, 'cb_promo:', $page, count($promos) === $limit, [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')], true,
        ));
    }

    private function beginPromoCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'promo', 'step' => 'code']);
        $this->send($user, $this->adminUi($user, 'promo_code_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
        ]);
    }

    private function promoSession(int $user, string $step): ?array
    {
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'promo' && ($session['step'] ?? '') === $step ? $session : null;
    }

    private function promoInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'code') {
            $code = mb_strtoupper(trim($text));
            if (! preg_match('/^[A-Z0-9_-]{2,32}$/D', $code)) {
                $this->send($user, $this->adminUi($user, 'promo_code_invalid'));

                return;
            }
            if ($this->row('SELECT 1 FROM {{read:promo_codes}} WHERE code = ?', [$code])) {
                $this->send($user, $this->adminUi($user, 'promo_code_exists'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'percent', 'code' => $code]);
            $this->send($user, $this->adminUi($user, 'promo_percent_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'percent') {
            $percent = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            if ($percent === false) {
                $this->send($user, $this->adminUi($user, 'promo_percent_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'course', 'percent' => $percent]);
            $this->send($user, $this->adminUi($user, 'promo_target_prompt'), [
                [$this->button($this->adminUi($user, 'btn_promo_all'), 'cb_promo_target:0')],
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'course') {
            if (! ctype_digit($text) || ((int) $text > 0 && ! $this->getCourse((int) $text))) {
                $this->send($user, $this->adminUi($user, 'utm_course_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'max_uses', 'course_id' => (int) $text]);
            $this->send($user, $this->adminUi($user, 'promo_uses_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'max_uses') {
            $maxUses = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
            if ($maxUses === false) {
                $this->send($user, $this->adminUi($user, 'promo_uses_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'days', 'max_uses' => $maxUses]);
            $this->send($user, $this->adminUi($user, 'promo_days_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'promo_days_invalid'));

                return;
            }
            $expiresAt = $days > 0 ? time() + $days * BotConfig::DAY : null;
            $id = $this->transaction(function () use ($session, $expiresAt): int {
                $this->query(
                    'INSERT INTO bot_promo_codes (store_id, id, code, percent, course_id, max_uses, uses, expires_at, enabled, created_at)
                     VALUES ({{store}}, {{next:promo_codes}}, ?, ?, ?, ?, 0, ?, 1, ?)',
                    [$session['code'], $session['percent'], $session['course_id'], $session['max_uses'], $expiresAt, time()],
                );

                return (int) $this->database->lastInsertId();
            });
            $this->saveSession($user, null);
            $this->promoInfo($user, $id);
        }
    }

    private function selectPromoTarget(int $user, int $course): void
    {
        $session = $this->promoSession($user, 'course');
        if (! $session || ($course > 0 && ! $this->getCourse($course))) {
            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'max_uses', 'course_id' => $course]);
        $this->send($user, $this->adminUi($user, 'promo_uses_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
        ]);
    }

    private function promoInfo(int $user, int $id): void
    {
        $promo = $this->row('SELECT * FROM {{read:promo_codes}} WHERE id = ?', [$id]);
        if (! $promo) {
            $this->promoList($user, 0);

            return;
        }
        $status = $this->adminUi($user, $promo['enabled'] ? 'promo_enabled' : 'promo_disabled');
        $target = $promo['course_id']
            ? $this->adminUi($user, 'promo_target_course', ['id' => $promo['course_id']])
            : $this->adminUi($user, 'promo_all_courses');
        $limit = $promo['max_uses']
            ? $this->adminUi($user, 'promo_limited_uses', ['uses' => $promo['uses'], 'max' => $promo['max_uses']])
            : $this->adminUi($user, 'promo_unlimited_uses', ['uses' => $promo['uses']]);
        $expires = $promo['expires_at'] ? $this->date((int) $promo['expires_at']) : $this->adminUi($user, 'promo_no_expiry');
        $text = $this->adminUi($user, 'promo_card', [
            'code' => $promo['code'],
            'percent' => $promo['percent'],
            'status' => $status,
            'target' => $target,
            'limit' => $limit,
            'expires' => $expires,
        ]);
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $promo['enabled'] ? 'btn_disable' : 'btn_enable'), "cb_promo_toggle:{$id}")],
            [$this->button($this->adminUi($user, 'btn_delete'), "cb_promo_del:{$id}")],
            [$this->button($this->adminUi($user, 'btn_to_promos'), 'cb_promo:0')],
        ]);
    }

    private function togglePromo(int $user, int $id): void
    {
        $this->query('UPDATE bot_promo_codes SET enabled = 1 - enabled WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->promoInfo($user, $id);
    }

    private function deletePromo(int $user, int $id): void
    {
        $this->query('DELETE FROM bot_promo_codes WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->promoList($user, 0);
    }

    private function beginEnterPromo(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || ! $course['published'] || ! $this->hasActivePromos($courseId)) {
            $this->course($user, $courseId);

            return;
        }
        $this->saveSubscriberState($user, ['type' => 'buyer_promo', 'course' => $courseId]);
        $this->send($user, $this->ui($user, 'promo_prompt'), [
            [$this->button($this->ui($user, 'back_course'), "course:{$courseId}")],
        ]);
    }

    private function findValidProductPromo(string $code, int $productId): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }

        return $this->row(
            'SELECT * FROM {{read:promo_codes}}
             WHERE code = ? AND enabled = 1 AND product_id IN (0, ?) AND course_id = 0
               AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?)',
            [$normalized, $productId, time()],
        );
    }

    private function beginEnterProductPromo(int $user, int $productId): void
    {
        $product = $this->getProduct($productId);
        if (! $product || ! $product['published'] || ! $this->hasActiveProductPromos($productId)) {
            $this->product($user, $productId);

            return;
        }
        $this->saveSubscriberState($user, ['type' => 'buyer_prod_promo', 'product' => $productId]);
        $this->send($user, $this->ui($user, 'promo_prompt'), [
            [$this->button($this->ui($user, 'back'), "product:{$productId}")],
        ]);
    }

    private function submitBuyerPromo(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $state = $this->subscriberState($user);
        $type = $state['type'] ?? '';
        if ($type === 'buyer_prod_promo') {
            $productId = (int) ($state['product'] ?? 0);
            $promo = $this->findValidProductPromo($text, $productId);
            if (! $promo) {
                $this->send($user, $this->ui($user, 'promo_invalid'), [
                    [$this->button($this->ui($user, 'back'), "product:{$productId}")],
                ]);

                return true;
            }
            $this->clearSubscriberState($user);
            $this->product($user, $productId, 0, false, $promo);

            return true;
        }
        if ($type !== 'buyer_promo') {
            return false;
        }
        $courseId = (int) $state['course'];
        $promo = $this->findValidPromo($text, $courseId);
        if (! $promo) {
            $this->send($user, $this->ui($user, 'promo_invalid'), [
                [$this->button($this->ui($user, 'back_course'), "course:{$courseId}")],
            ]);

            return true;
        }
        $this->clearSubscriberState($user);
        $this->purchaseTerms($user, $courseId, $promo);

        return true;
    }

    private static function discountedAmount(int $amount, int $percent): int
    {
        return CheckoutService::discountedAmount($amount, $percent);
    }
}
