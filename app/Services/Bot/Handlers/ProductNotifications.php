<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramError;

trait ProductNotifications
{
    private function getProductNotification(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:product_notifications}} WHERE id = ?', [$id]);
    }

    private function initDefaultProductNotifications(int $productId, string $locale): void
    {
        $templates = [
            ['before_expiry', 3, 'notify_tpl_3d_title', 'notify_tpl_3d_body'],
            ['before_expiry', 1, 'notify_tpl_1d_title', 'notify_tpl_1d_body'],
            ['on_expiry', 0, 'notify_tpl_end_title', 'notify_tpl_end_body'],
            ['recovery', 1, 'notify_tpl_recovery_title', 'notify_tpl_recovery_body'],
        ];
        foreach ($templates as [$trigger, $days, $titleKey, $bodyKey]) {
            $this->query(
                "INSERT INTO bot_product_notifications (store_id, id, product_id, trigger_type, offset_days, title, kind, file_id, body, enabled, is_default)
                 VALUES ({{store}}, {{next:product_notifications}}, ?, ?, ?, ?, 'text', NULL, ?, 1, 1)",
                [$productId, $trigger, $days, BotLocale::adminText($locale, $titleKey), BotLocale::adminText($locale, $bodyKey)],
            );
        }
    }

    private function productNotifications(int $user, int $productId, int $page = 0): void
    {
        $this->saveSession($user, null);
        $product = $this->getProduct($productId);
        if (! $product) {
            $this->productsList($user, 0);

            return;
        }
        $limit = BotConfig::PAGE + 1;
        $items = $this->query(
            'SELECT * FROM {{read:product_notifications}} WHERE product_id = ? ORDER BY is_default DESC, id ASC LIMIT ? OFFSET ?',
            [$productId, $limit, $page * BotConfig::PAGE],
        )->fetchAll();

        $buttons = [];
        foreach (array_slice($items, 0, BotConfig::PAGE) as $item) {
            $label = $item['enabled'] ? $item['title'] : '⏸ '.$item['title'];
            $buttons[] = [$this->button($label, "prod_notify_card:{$item['id']}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_add'), "prod_notify_new:{$productId}")];

        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'notify_heading')
            ."\n\n".$this->adminUi($user, 'notify_intro');
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '💡']);

        $this->send(
            $user,
            $text,
            $this->pages($user, $buttons, "prod_notify:{$productId}.", $page, count($items) === $limit, [$this->button($this->adminUi($user, 'btn_back'), "admin_product:{$productId}")], true),
            entities: $entities ?: null,
        );
    }

    private function productNotificationCard(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $note = $this->getProductNotification($id);
        if (! $note) {
            return;
        }
        $product = $this->getProduct((int) $note['product_id']);
        if (! $product) {
            return;
        }

        $trigger = match ($note['trigger_type']) {
            'before_expiry' => $this->adminUi($user, 'notify_trigger_before', ['days' => $note['offset_days']]),
            'on_expiry' => $this->adminUi($user, 'notify_trigger_on_end'),
            default => $this->adminUi($user, 'notify_trigger_recovery', ['days' => $note['offset_days']]),
        };
        $status = $this->adminUi($user, $note['enabled'] ? 'tariff_status_on' : 'tariff_status_off');
        $media = $this->productMediaLabel($user, $note['kind'] === 'text' ? null : $note['kind']);

        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'notify_card', [
                'title' => $note['title'],
                'trigger' => $trigger,
                'status' => $status,
                'media' => $media,
                'body' => mb_strimwidth($note['body'], 0, 1200, '…'),
            ]);
        $entities = $this->boldEntitiesForLines($text, ['🗂', '📚', '💡']);

        $buttons = [
            [$this->button($this->adminUi($user, 'btn_notify_edit_msg'), "prod_notify_edit:{$id}")],
        ];
        if ($note['file_id'] !== null && $note['file_id'] !== '') {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_media_del'), "prod_notify_del_media:{$id}")];
        }
        if ($note['trigger_type'] !== 'on_expiry') {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_notify_days'), "prod_notify_days:{$id}")];
        }
        $buttons[] = [
            $this->button($this->adminUi($user, $note['enabled'] ? 'btn_disable' : 'btn_enable'), "prod_notify_toggle:{$id}"),
            $this->button($this->adminUi($user, 'btn_prod_preview'), "prod_notify_preview:{$id}"),
        ];
        if (! $note['is_default']) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_prod_delete'), "prod_notify_del:{$id}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "prod_notify:{$note['product_id']}.0")];

        $this->send($user, $text, $buttons, entities: $entities ?: null);
    }

    private function beginNotificationMessage(int $user, int $id): void
    {
        $note = $this->getProductNotification($id);
        if (! $note) {
            return;
        }
        $this->saveSession($user, ['type' => 'prod_notify_msg', 'notification_id' => $id]);
        $this->send($user, $this->adminUi($user, 'notify_msg_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify_card:{$id}")],
        ]);
    }

    private function saveNotificationMessage(int $user, array $session, array $message, ?array $content = null): void
    {
        $id = (int) ($session['notification_id'] ?? 0);
        $note = $this->getProductNotification($id);
        if (! $note) {
            $this->saveSession($user, null);

            return;
        }
        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, $this->adminUi($user, 'msg_invalid'));

            return;
        }
        [$kind, $fileId, $caption] = $content;
        $body = trim((string) $caption);
        if ($kind === 'text' && ($body === '' || mb_strlen($body) > 4000)) {
            $this->send($user, $this->adminUi($user, 'msg_too_long'));

            return;
        }
        if ($kind !== 'text' && $body === '') {
            $body = $note['body'];
        }
        $this->query(
            'UPDATE bot_product_notifications SET kind = ?, file_id = ?, body = ? WHERE {{store}} = store_id AND id = ?',
            [$kind, $kind === 'text' ? null : $fileId, mb_substr($body, 0, 4000), $id],
        );
        $this->saveSession($user, null);
        $this->productNotificationCard($user, $id);
    }

    private function deleteNotificationMedia(int $user, int $id): void
    {
        $this->query(
            "UPDATE bot_product_notifications SET kind = 'text', file_id = NULL WHERE {{store}} = store_id AND id = ?",
            [$id],
        );
        $this->productNotificationCard($user, $id);
    }

    private function beginNotificationDays(int $user, int $id): void
    {
        $note = $this->getProductNotification($id);
        if (! $note || $note['trigger_type'] === 'on_expiry') {
            return;
        }
        $this->saveSession($user, ['type' => 'prod_notify_days', 'notification_id' => $id]);
        $this->send($user, $this->adminUi($user, 'notify_days_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify_card:{$id}")],
        ]);
    }

    private function saveNotificationDays(int $user, int $id, string $text): void
    {
        $note = $this->getProductNotification($id);
        if (! $note) {
            $this->saveSession($user, null);

            return;
        }
        $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if ($days === false) {
            $this->send($user, $this->adminUi($user, 'tariff_trial_days_invalid'));

            return;
        }
        $this->query('UPDATE bot_product_notifications SET offset_days = ? WHERE {{store}} = store_id AND id = ?', [$days, $id]);
        $this->saveSession($user, null);
        $this->productNotificationCard($user, $id);
    }

    private function toggleProductNotification(int $user, int $id): void
    {
        $this->query('UPDATE bot_product_notifications SET enabled = 1 - enabled WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->productNotificationCard($user, $id);
    }

    private function previewProductNotification(int $user, int $id): void
    {
        $note = $this->getProductNotification($id);
        if (! $note) {
            return;
        }
        $product = $this->getProduct((int) $note['product_id']);
        $text = strtr($note['body'], [
            ':product' => $product['title'] ?? 'Product',
            ':expires' => $this->date(time() + 3 * BotConfig::DAY, $user),
        ]);
        if ($note['kind'] !== 'text' && ($note['file_id'] ?? '') !== '' && $this->hasBot()) {
            $this->sendPreviewMaterial($user, $note['kind'], $note['file_id'], $text);

            return;
        }
        $this->send($user, $text, [], boldHeading: false);
    }

    private function deleteProductNotification(int $user, int $id): void
    {
        $note = $this->getProductNotification($id);
        if (! $note || $note['is_default']) {
            return;
        }
        $productId = (int) $note['product_id'];
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_product_notification_logs WHERE {{store}} = store_id AND notification_id = ?', [$id]);
            $this->query('DELETE FROM bot_product_notifications WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->productNotifications($user, $productId);
    }

    private function beginNotificationCreate(int $user, int $productId): void
    {
        $product = $this->getProduct($productId);
        if (! $product) {
            return;
        }
        $this->saveSession($user, ['type' => 'prod_notify_create', 'step' => 'type', 'product_id' => $productId]);
        $text = $this->productHeader($user, $product)
            ."\n\n".$this->adminUi($user, 'notify_new_heading')
            ."\n\n".$this->adminUi($user, 'notify_choose_trigger');
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_notify_before'), 'prod_notify_type:before_expiry')],
            [$this->button($this->adminUi($user, 'btn_notify_after'), 'prod_notify_type:recovery')],
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify:{$productId}.0")],
        ], entities: $this->boldEntitiesForLines($text, ['🗂', '📚', '🆕']) ?: null);
    }

    private function chooseNotificationTrigger(int $user, string $trigger): void
    {
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'prod_notify_create' || ($session['step'] ?? '') !== 'type'
            || ! in_array($trigger, ['before_expiry', 'recovery'], true)) {
            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'days', 'trigger' => $trigger]);
        $this->send($user, $this->adminUi($user, 'notify_days_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify:{$session['product_id']}.0")],
        ]);
    }

    private function notificationCreateInput(int $user, array $session, string $text): void
    {
        $step = $session['step'] ?? '';
        $productId = (int) ($session['product_id'] ?? 0);
        if ($step === 'days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if ($days === false) {
                $this->send($user, $this->adminUi($user, 'tariff_trial_days_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'title', 'days' => $days]);
            $this->send($user, $this->adminUi($user, 'notify_title_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify:{$productId}.0")],
            ]);

            return;
        }
        if ($step === 'title') {
            if ($text === '' || mb_strlen($text) > 60 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'tariff_title_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'body', 'title' => $text]);
            $this->send($user, $this->adminUi($user, 'notify_msg_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "prod_notify:{$productId}.0")],
            ]);

            return;
        }
        if ($step === 'body') {
            if ($text === '' || mb_strlen($text) > 4000) {
                $this->send($user, $this->adminUi($user, 'msg_too_long'));

                return;
            }
            $id = $this->transaction(function () use ($session, $productId, $text): int {
                $this->query(
                    "INSERT INTO bot_product_notifications (store_id, id, product_id, trigger_type, offset_days, title, kind, file_id, body, enabled, is_default)
                     VALUES ({{store}}, {{next:product_notifications}}, ?, ?, ?, ?, 'text', NULL, ?, 1, 0)",
                    [$productId, $session['trigger'], (int) $session['days'], $session['title'], $text],
                );

                return (int) $this->database->lastInsertId();
            });
            $this->saveSession($user, null);
            $this->productNotificationCard($user, $id);
        }
    }

    private function deliverProductNotifications(): void
    {
        if (! $this->hasBot()) {
            return;
        }
        $now = time();
        $rows = $this->query(
            "SELECT n.id AS notification_id, n.product_id, n.trigger_type, n.offset_days, n.kind, n.file_id, n.body,
                    s.user_id, s.expires_at, p.title AS product_title
             FROM {{read:product_subscriptions:s}}
             JOIN {{read:product_notifications:n}} ON n.product_id = s.product_id AND n.enabled = 1
             JOIN {{read:products:p}} ON p.id = s.product_id
             WHERE s.revoked = 0 AND s.expires_at IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM {{read:subscribers:b}} WHERE b.user_id = s.user_id AND b.blocked = 1)
               AND s.id = (
                   SELECT MAX(sub_latest.id) FROM {{read:product_subscriptions:sub_latest}}
                   WHERE sub_latest.user_id = s.user_id AND sub_latest.product_id = s.product_id AND sub_latest.revoked = 0
               )
               AND NOT EXISTS (
                   SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id
               )
               AND NOT EXISTS (
                   SELECT 1 FROM {{read:product_notification_logs:l}}
                   WHERE l.notification_id = n.id AND l.user_id = s.user_id AND l.target_at = s.expires_at
               )
             LIMIT 100",
        )->fetchAll();

        foreach ($rows as $row) {
            $user = (int) $row['user_id'];
            $expiresAt = (int) $row['expires_at'];
            $offset = (int) $row['offset_days'] * BotConfig::DAY;
            $due = match ($row['trigger_type']) {
                'before_expiry' => $offset > 0 && $now >= $expiresAt - $offset && $now < $expiresAt,
                'on_expiry' => $now >= $expiresAt && $now <= $expiresAt + 7 * BotConfig::DAY,
                default => $offset > 0 && $now >= $expiresAt + $offset && $now <= $expiresAt + $offset + 14 * BotConfig::DAY,
            };
            if (! $due) {
                continue;
            }
            $slotKey = match (true) {
                $row['trigger_type'] === 'before_expiry' && (int) $row['offset_days'] === 3 => 'notify_before_3d',
                $row['trigger_type'] === 'before_expiry' && (int) $row['offset_days'] === 1 => 'notify_before_1d',
                $row['trigger_type'] === 'on_expiry' => 'notify_on_expiry',
                $row['trigger_type'] === 'recovery' => 'notify_recovery',
                default => null,
            };
            $slotOverride = null;
            if ($slotKey !== null && $this->sellerHasFeature('push_notifications')) {
                if (! $this->isSlotEnabled($slotKey)) {
                    continue;
                }
                $buyerLocale = $this->language($user);
                $slotOverride = $this->botMessageSlot($buyerLocale, $slotKey)
                    ?? $this->botMessageSlot($this->sellingLocale(), $slotKey);
            }
            $bodyTemplate = ($slotOverride && ($slotOverride['body'] ?? '') !== '')
                ? (string) $slotOverride['body']
                : (string) $row['body'];
            $sendKind = ($slotOverride && ($slotOverride['media_kind'] ?? '') !== '' && ($slotOverride['file_id'] ?? '') !== '')
                ? (string) $slotOverride['media_kind']
                : (string) $row['kind'];
            $sendFileId = ($slotOverride && ($slotOverride['media_kind'] ?? '') !== '' && ($slotOverride['file_id'] ?? '') !== '')
                ? (string) $slotOverride['file_id']
                : (string) ($row['file_id'] ?? '');
            $text = strtr($bodyTemplate, [
                ':product' => $row['product_title'],
                ':expires' => $this->date($expiresAt, $user),
            ]);
            $buttons = in_array($row['trigger_type'], ['on_expiry', 'recovery'], true)
                ? [[$this->button($this->ui($user, 'btn_renew_product'), "product:{$row['product_id']}")]]
                : [];
            try {
                if ($sendKind !== 'text' && $sendKind !== '' && $sendFileId !== '') {
                    $this->sendMaterial($user, $sendKind, $sendFileId, $text, $buttons, $this->protectContentEnabled());
                } else {
                    $this->send($user, $text, $buttons, protected: $this->protectContentEnabled(), boldHeading: false);
                }
                $this->query(
                    'INSERT OR IGNORE INTO bot_product_notification_logs (store_id, notification_id, user_id, target_at, sent_at)
                     VALUES ({{store}}, ?, ?, ?, ?)',
                    [(int) $row['notification_id'], $user, $expiresAt, $now],
                );
                QueueMonitor::record(
                    'product_notification',
                    'sent',
                    "{$row['product_title']} ({$row['trigger_type']}): отправлено",
                    $this->database->storeId,
                    $user,
                    "notif:{$row['notification_id']}",
                );
                usleep(40_000);
            } catch (TelegramError $exception) {
                error_log($exception->getMessage());
                QueueMonitor::record(
                    'product_notification',
                    'failed',
                    "{$row['product_title']} ({$row['trigger_type']}): {$exception->getMessage()}",
                    $this->database->storeId,
                    $user,
                    "notif:{$row['notification_id']}",
                );
                if (in_array($exception->getCode(), [400, 403], true)) {
                    $this->query('INSERT OR IGNORE INTO bot_muted_users (store_id, user_id) VALUES ({{store}}, ?)', [$user]);
                }
            }
        }
    }
}
