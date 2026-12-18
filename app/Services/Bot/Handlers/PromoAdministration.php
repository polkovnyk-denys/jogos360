<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\Payments\CheckoutService;
use PDO;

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
            'SELECT 1 FROM {{read:promo_codes:p}}
             WHERE p.enabled = 1 AND p.course_id IN (0, ?)
               AND NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id)
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
             LIMIT 1',
            [$courseId, $now],
        ) !== null;
    }

    private function hasActiveProductPromos(int $productId, int $tariffId = 0): bool
    {
        if ($tariffId > 0) {
            return $this->row(
                'SELECT 1 FROM {{read:promo_codes:p}}
                 WHERE p.enabled = 1 AND p.course_id = 0
                   AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
                   AND (
                       EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id AND pt.tariff_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
                   )
                 LIMIT 1',
                [time(), $tariffId, $productId],
            ) !== null;
        }

        return $this->row(
            'SELECT 1 FROM {{read:promo_codes:p}}
             WHERE p.enabled = 1 AND p.course_id = 0
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
               AND (
                   EXISTS (
                       SELECT 1 FROM {{read:promo_tariffs:pt}}
                       JOIN {{read:tariffs:t}} ON t.id = pt.tariff_id
                       WHERE pt.promo_id = p.id AND t.product_id = ? AND t.enabled = 1
                   )
                   OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
               )
             LIMIT 1',
            [time(), $productId, $productId],
        ) !== null;
    }

    private function findValidPromo(string $code, int $courseId): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }

        return $this->row(
            'SELECT * FROM {{read:promo_codes:p}}
             WHERE p.code = ? AND p.enabled = 1 AND p.course_id IN (0, ?)
               AND NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id)
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)',
            [$normalized, $courseId, time()],
        );
    }

    /** Return an associative map of restricted tariff IDs for a promo, or null when unrestricted. */
    private function promoTariffIds(int $promoId): ?array
    {
        $ids = $this->query(
            'SELECT tariff_id FROM {{read:promo_tariffs}} WHERE promo_id = ?',
            [$promoId],
        )->fetchAll(PDO::FETCH_COLUMN);

        return $ids === [] ? null : array_flip(array_map('intval', $ids));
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
            $nextSession = [...$session, 'step' => 'tariffs', 'percent' => $percent, 'tariff_ids' => [], 'page' => 0];
            $this->saveSession($user, $nextSession);
            $this->showPromoCreationTariffs($user, $nextSession, 0);

            return;
        }
        if ($session['step'] === 'tariffs') {
            $this->showPromoCreationTariffs(
                $user,
                $session,
                (int) ($session['page'] ?? 0),
                notice: $this->adminUi($user, 'promo_tariffs_use_buttons'),
            );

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
            $selectedIds = array_values(array_unique(array_filter(
                array_map('intval', $session['tariff_ids'] ?? []),
                static fn (int $tid): bool => $tid > 0,
            )));
            $id = $this->transaction(function () use ($session, $expiresAt, $selectedIds): int {
                $this->query(
                    'INSERT INTO bot_promo_codes (store_id, id, code, percent, course_id, product_id, max_uses, uses, expires_at, enabled, created_at)
                     VALUES ({{store}}, {{next:promo_codes}}, ?, ?, 0, 0, ?, 0, ?, 1, ?)',
                    [$session['code'], $session['percent'], $session['max_uses'], $expiresAt, time()],
                );
                $promoId = (int) $this->database->lastInsertId();
                foreach ($selectedIds as $tariffId) {
                    if ($this->getTariff($tariffId)) {
                        $this->query(
                            'INSERT OR IGNORE INTO bot_promo_tariffs (store_id, promo_id, tariff_id) VALUES ({{store}}, ?, ?)',
                            [$promoId, $tariffId],
                        );
                    }
                }

                return $promoId;
            });
            $this->saveSession($user, null);
            $this->promoInfo($user, $id);
        }
    }

    private function handlePromoTargetAction(int $user, string $argument): void
    {
        $session = $this->promoSession($user, 'tariffs');
        if (! $session) {
            return;
        }
        if ($argument === '0') {
            $this->saveSession($user, [...$session, 'step' => 'max_uses', 'tariff_ids' => []]);
            $this->send($user, $this->adminUi($user, 'promo_uses_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if ($argument === 'done') {
            $selectedIds = array_values(array_filter(array_map('intval', $session['tariff_ids'] ?? [])));
            if ($selectedIds === []) {
                $this->showPromoCreationTariffs(
                    $user,
                    $session,
                    (int) ($session['page'] ?? 0),
                    notice: $this->adminUi($user, 'promo_tariffs_need_pick'),
                );

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'max_uses', 'tariff_ids' => $selectedIds]);
            $this->send($user, $this->adminUi($user, 'promo_uses_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_promo:0')],
            ]);

            return;
        }
        if (preg_match('/^p([0-9]{1,6})$/D', $argument, $match)) {
            $page = (int) $match[1];
            $next = [...$session, 'page' => $page];
            $this->saveSession($user, $next);
            $this->showPromoCreationTariffs($user, $next, $page);

            return;
        }
        if (preg_match('/^t([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $tariffId = (int) $match[1];
            $page = (int) $match[2];
            if (! $this->getTariff($tariffId)) {
                return;
            }
            $current = array_map('intval', $session['tariff_ids'] ?? []);
            $updated = in_array($tariffId, $current, true)
                ? array_values(array_filter($current, static fn (int $tid): bool => $tid !== $tariffId))
                : array_values(array_unique([...$current, $tariffId]));
            $next = [...$session, 'tariff_ids' => $updated, 'page' => $page];
            $this->saveSession($user, $next);
            $this->showPromoCreationTariffs($user, $next, $page);
        }
    }

    private function showPromoCreationTariffs(int $user, array $session, int $page, ?string $notice = null): void
    {
        $selected = array_flip(array_map('intval', $session['tariff_ids'] ?? []));
        $header = $this->adminUi($user, 'promo_target_prompt', [
            'code' => (string) ($session['code'] ?? ''),
            'percent' => (int) ($session['percent'] ?? 0),
        ]);
        $this->renderPromoTariffPicker(
            user: $user,
            page: $page,
            selected: $selected,
            header: $notice !== null ? $notice."\n\n".$header : $header,
            togglePrefix: 'cb_promo_target:t',
            pagePrefix: 'cb_promo_target:p',
            allAction: 'cb_promo_target:0',
            confirmAction: 'cb_promo_target:done',
            backLabel: $this->adminUi($user, 'btn_cancel'),
            backAction: 'cb_promo:0',
        );
    }

    private function promoTariffsPair(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $this->showPromoEditTariffs($user, (int) $match[1], (int) $match[2]);
        }
    }

    private function showPromoEditTariffs(int $user, int $promoId, int $page): void
    {
        $promo = $this->row('SELECT * FROM {{read:promo_codes}} WHERE id = ?', [$promoId]);
        if (! $promo) {
            $this->promoList($user, 0);

            return;
        }
        $selected = $this->promoTariffIds($promoId) ?? [];
        $this->renderPromoTariffPicker(
            user: $user,
            page: $page,
            selected: $selected,
            header: $this->adminUi($user, 'promo_tariffs_edit_title', [
                'code' => $promo['code'],
                'percent' => $promo['percent'],
            ]),
            togglePrefix: "cb_promo_tariff_toggle:{$promoId}.",
            pagePrefix: "cb_promo_tariffs:{$promoId}.",
            allAction: $selected !== [] ? "cb_promo_tariffs_all:{$promoId}" : null,
            confirmAction: null,
            backLabel: $this->adminUi($user, 'btn_back'),
            backAction: "cb_promo_info:{$promoId}",
        );
    }

    private function togglePromoTariff(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            return;
        }
        $promoId = (int) $match[1];
        $tariffId = (int) $match[2];
        $page = (int) $match[3];
        if (! $this->row('SELECT 1 FROM {{read:promo_codes}} WHERE id = ?', [$promoId]) || ! $this->getTariff($tariffId)) {
            return;
        }
        $exists = $this->row(
            'SELECT 1 FROM {{read:promo_tariffs}} WHERE promo_id = ? AND tariff_id = ?',
            [$promoId, $tariffId],
        );
        $this->transaction(function () use ($promoId, $tariffId, $exists): void {
            if ($exists) {
                $this->query(
                    'DELETE FROM bot_promo_tariffs WHERE {{store}} = store_id AND promo_id = ? AND tariff_id = ?',
                    [$promoId, $tariffId],
                );
            } else {
                $this->query(
                    'INSERT OR IGNORE INTO bot_promo_tariffs (store_id, promo_id, tariff_id) VALUES ({{store}}, ?, ?)',
                    [$promoId, $tariffId],
                );
            }
            $this->query('UPDATE bot_promo_codes SET course_id = 0, product_id = 0 WHERE {{store}} = store_id AND id = ?', [$promoId]);
        });
        $this->showPromoEditTariffs($user, $promoId, $page);
    }

    private function resetPromoTariffs(int $user, int $promoId): void
    {
        if (! $this->row('SELECT 1 FROM {{read:promo_codes}} WHERE id = ?', [$promoId])) {
            return;
        }
        $this->transaction(function () use ($promoId): void {
            $this->query('DELETE FROM bot_promo_tariffs WHERE {{store}} = store_id AND promo_id = ?', [$promoId]);
            $this->query('UPDATE bot_promo_codes SET course_id = 0, product_id = 0 WHERE {{store}} = store_id AND id = ?', [$promoId]);
        });
        $this->showPromoEditTariffs($user, $promoId, 0);
    }

    /** Render a paginated multi-select tariff checklist for promo management or targeted broadcasts. */
    private function renderPromoTariffPicker(
        int $user,
        int $page,
        array $selected,
        string $header,
        string $togglePrefix,
        string $pagePrefix,
        ?string $allAction,
        ?string $confirmAction,
        string $backLabel,
        string $backAction,
        string $emptyKey = 'promo_tariffs_empty',
        string $confirmKey = 'btn_promo_tariffs_done',
        ?array $counts = null,
    ): void {
        $limit = BotConfig::PAGE + 1;
        $tariffs = $this->query(
            'SELECT t.id, t.title, t.product_id, p.title AS product_title
             FROM {{read:tariffs:t}}
             JOIN {{read:products:p}} ON p.id = t.product_id
             ORDER BY p.id DESC, t.sort_order ASC, t.id DESC
             LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $multiProduct = (int) ($this->row('SELECT COUNT(DISTINCT product_id) AS cnt FROM {{read:tariffs}}')['cnt'] ?? 0) > 1;

        $buttons = [];
        foreach (array_slice($tariffs, 0, BotConfig::PAGE) as $tariff) {
            $tid = (int) $tariff['id'];
            $prefix = isset($selected[$tid]) ? '✅ ' : '⬜ ';
            $suffix = $counts !== null ? ' ('.(int) ($counts[$tid] ?? 0).')' : '';
            $baseTitle = $multiProduct ? $tariff['product_title'].' · '.$tariff['title'] : $tariff['title'];
            $label = $multiProduct || $suffix !== ''
                ? mb_strimwidth($baseTitle, 0, $suffix !== '' ? 46 : 56, '…')
                : $baseTitle;
            $buttons[] = [$this->button($prefix.$label.$suffix, $togglePrefix.$tid.'.'.$page)];
        }
        if ($confirmAction !== null && $selected !== []) {
            $buttons[] = [$this->button($this->adminUi($user, $confirmKey, ['count' => count($selected)]), $confirmAction)];
        }
        if ($allAction !== null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_promo_all'), $allAction)];
        }

        $text = ($tariffs === [] && $page === 0)
            ? $header."\n\n".$this->adminUi($user, $emptyKey)
            : $header;
        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, $pagePrefix, $page, count($tariffs) === $limit, [$this->button($backLabel, $backAction)], true),
        );
    }

    private function promoInfo(int $user, int $id): void
    {
        $promo = $this->row('SELECT * FROM {{read:promo_codes}} WHERE id = ?', [$id]);
        if (! $promo) {
            $this->promoList($user, 0);

            return;
        }
        $status = $this->adminUi($user, $promo['enabled'] ? 'promo_enabled' : 'promo_disabled');
        $linkedTariffs = $this->query(
            'SELECT t.id, t.title, p.title AS product_title
             FROM {{read:promo_tariffs:pt}}
             JOIN {{read:tariffs:t}} ON t.id = pt.tariff_id
             JOIN {{read:products:p}} ON p.id = t.product_id
             WHERE pt.promo_id = ?
             ORDER BY p.id DESC, t.sort_order ASC, t.id DESC',
            [$id],
        )->fetchAll();
        if ($linkedTariffs !== []) {
            $multiProduct = count(array_unique(array_column($linkedTariffs, 'product_title'))) > 1;
            $target = implode(', ', array_map(
                static fn (array $t): string => $multiProduct ? "{$t['product_title']} · {$t['title']}" : $t['title'],
                $linkedTariffs,
            ));
        } elseif ((int) ($promo['course_id'] ?? 0) > 0) {
            $target = $this->adminUi($user, 'promo_target_course', ['id' => $promo['course_id']]);
        } elseif ((int) ($promo['product_id'] ?? 0) > 0) {
            $prodTitle = (string) ($this->getProduct((int) $promo['product_id'])['title'] ?? '#'.$promo['product_id']);
            $target = $prodTitle;
        } else {
            $target = $this->adminUi($user, 'promo_all_courses');
        }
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
            [$this->button($this->adminUi($user, 'btn_promo_tariffs'), "cb_promo_tariffs:{$id}.0")],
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
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_promo_tariffs WHERE {{store}} = store_id AND promo_id = ?', [$id]);
            $this->query('DELETE FROM bot_promo_codes WHERE {{store}} = store_id AND id = ?', [$id]);
        });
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

    private function findValidProductPromo(string $code, int $productId, int $tariffId = 0): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }
        if ($tariffId > 0) {
            return $this->row(
                'SELECT * FROM {{read:promo_codes:p}}
                 WHERE p.code = ? AND p.enabled = 1 AND p.course_id = 0
                   AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
                   AND (
                       EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id AND pt.tariff_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
                   )',
                [$normalized, time(), $tariffId, $productId],
            );
        }

        return $this->row(
            'SELECT * FROM {{read:promo_codes:p}}
             WHERE p.code = ? AND p.enabled = 1 AND p.course_id = 0
               AND (p.max_uses = 0 OR p.uses < p.max_uses) AND (p.expires_at IS NULL OR p.expires_at > ?)
               AND (
                   EXISTS (
                       SELECT 1 FROM {{read:promo_tariffs:pt}}
                       JOIN {{read:tariffs:t}} ON t.id = pt.tariff_id
                       WHERE pt.promo_id = p.id AND t.product_id = ? AND t.enabled = 1
                   )
                   OR (NOT EXISTS (SELECT 1 FROM {{read:promo_tariffs:pt}} WHERE pt.promo_id = p.id) AND p.product_id IN (0, ?))
               )',
            [$normalized, time(), $productId, $productId],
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
