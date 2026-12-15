<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use App\Services\Bot\Telegram\TelegramError;

trait TelegramStars
{
    private function terms(int $user): void
    {
        $legalButtons = $this->legalDocumentButtons($user);
        if ($legalButtons === []) {
            $this->send($user, $this->ui($user, 'terms_unpublished'));

            return;
        }
        $this->send($user, $this->ui($user, 'terms_intro'), [
            ...$legalButtons,
            [$this->button($this->ui($user, 'support'), 'support')],
        ]);
    }

    private function starsEnabledSetting(): bool
    {
        return $this->hasActivePaymentSystem('stars', 'XTR');
    }

    private function starsConfigured(): bool
    {
        return $this->hasActivePaymentSystem('stars', 'XTR');
    }

    private function paymentsEnabled(): bool
    {
        return $this->hasActivePaymentSystem('stars', 'XTR');
    }

    private function purchaseTerms(int $user, int $id, ?array $promo = null): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $course['published'] || ! $course['stars'] || $this->access($user, $id)) {
            $this->course($user, $id);

            return;
        }
        if (! $this->paymentsEnabled()) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'));

            return;
        }

        $stars = $promo !== null ? self::discountedAmount((int) $course['stars'], (int) $promo['percent']) : (int) $course['stars'];
        if ($promo !== null && $stars === 0) {
            $granted = $this->transaction(function () use ($user, $id, $course, $promo): bool {
                if ($this->access($user, $id) || ! $this->findValidPromo((string) $promo['code'], $id)) {
                    return false;
                }
                $now = time();
                $this->query('UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?', [$promo['id']]);
                $this->grant($user, $id, "promo:{$promo['code']}", $now, (int) $course['days']);
                $this->enqueue('purchase', "promo_purchase:{$user}:{$id}:{$now}", $user, $id, $now);

                return true;
            });
            if ($granted) {
                $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), [
                    [$this->button($this->ui($user, 'open_course'), "course:{$id}")],
                ]);
            } else {
                $this->course($user, $id);
            }

            return;
        }

        $payload = bin2hex(random_bytes(16));
        $this->query(
            'INSERT INTO bot_orders (store_id, payload, user_id, course_id, stars, days, issued_at, promo_id, promo_code) VALUES ({{store}}, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$payload, $user, $id, $stars, $course['days'], time(), $promo['id'] ?? null, $promo['code'] ?? null],
        );
        $term = $this->duration($course['days'], $user);
        $prefix = $promo !== null ? $this->ui($user, 'promo_applied', ['code' => $promo['code'], 'percent' => $promo['percent']])."\n" : '';
        $buttons = [
            ...$this->legalDocumentButtons($user),
            [$this->button($this->ui($user, 'accept_invoice'), "invoice:{$payload}")],
        ];
        if ($promo === null && $this->hasActivePromos($id)) {
            $buttons[] = [$this->button($this->ui($user, 'enter_promo'), "enter_promo:{$id}")];
        }
        $buttons[] = [$this->button($this->ui($user, 'back_course'), "course:{$id}")];
        $replace = ['amount' => $stars, 'term' => $term];
        $defaultText = "{$course['title']}\n{$prefix}".BotLocale::text($this->control === null ? $this->language($user) : $this->sellingLocale(), 'stars_offer', $replace);
        $this->sendSlot($user, 'stars_offer', $defaultText, $buttons, replace: $replace);
    }

    private function currentOrder(string $payload, int $user): ?array
    {
        if (! $this->paymentsEnabled()) {
            return null;
        }

        $raw = $this->row(
            'SELECT o.* FROM {{read:orders:o}}
             WHERE o.payload = ? AND o.user_id = ? AND o.issued_at >= ?
               AND NOT EXISTS (SELECT 1 FROM {{read:payments:p}} WHERE p.payload = o.payload)',
            [$payload, $user, time() - 1800],
        );
        if (! $raw) {
            return null;
        }

        if ($raw['product_id'] !== null) {
            $product = $this->getProduct((int) $raw['product_id']);
            $tariff = ! empty($raw['tariff_id']) ? $this->getTariff((int) $raw['tariff_id']) : null;
            if (! $product || ! $product['published'] || ! $tariff || ! $tariff['enabled'] || ! $this->tariffAllowsStars($tariff)
                || ($raw['gift_id'] === null && ! $this->isTariffVisibleToUser($user, $tariff))) {
                return null;
            }
            $expectedDays = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
            if ($expectedDays !== (int) $raw['days']) {
                return null;
            }
            $promo = null;
            if ($raw['promo_id'] !== null) {
                $promo = $this->findValidProductPromo((string) $raw['promo_code'], (int) $raw['product_id']);
                if (! $promo || (int) $promo['id'] !== (int) $raw['promo_id']) {
                    return null;
                }
            }
            $order = $raw + ['title' => $product['title']];
            if ($tariff['currency'] === 'XTR') {
                $baseAmount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
                $expectedStars = $promo !== null ? self::discountedAmount($baseAmount, (int) $promo['percent']) : $baseAmount;

                return $expectedStars > 0 && $expectedStars === (int) $raw['stars']
                    ? ($order + ['course_stars' => $baseAmount])
                    : null;
            }

            $expectedSource = $this->tariffFinalAmount($tariff, $promo);
            if ($expectedSource <= 0) {
                return null;
            }
            if ($raw['quote_currency'] !== null && $raw['quote_amount'] !== null) {
                return $raw['quote_currency'] === $tariff['currency']
                    && (int) $raw['quote_amount'] === $expectedSource
                    && (int) $raw['stars'] > 0
                    ? $order
                    : null;
            }
            $expectedStars = $this->tariffStarsAmount($tariff, $promo);

            return $expectedStars !== null && $expectedStars > 0 && $expectedStars === (int) $raw['stars'] ? $order : null;
        }

        $order = $this->row(
            'SELECT o.*, c.title, c.stars AS course_stars FROM {{read:orders:o}} JOIN {{read:courses:c}} ON c.id = o.course_id
             WHERE o.payload = ? AND o.user_id = ? AND o.issued_at >= ? AND c.published = 1
               AND c.days = o.days
               AND NOT EXISTS (SELECT 1 FROM {{read:payments:p}} WHERE p.payload = o.payload)
               AND (o.gift_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = o.user_id AND a.course_id = o.course_id))',
            [$payload, $user, time() - 1800],
        );
        if (! $order) {
            return null;
        }
        if ($order['promo_id'] === null) {
            return (int) $order['course_stars'] === (int) $order['stars'] ? $order : null;
        }
        $promo = $this->findValidPromo((string) $order['promo_code'], (int) $order['course_id']);
        if (! $promo || (int) $promo['id'] !== (int) $order['promo_id']) {
            return null;
        }

        return self::discountedAmount((int) $order['course_stars'], (int) $promo['percent']) === (int) $order['stars'] ? $order : null;
    }

    private function invoice(int $user, string $payload, bool $skipEmail = false): void
    {
        $order = $this->currentOrder($payload, $user);
        if (! $order) {
            $this->send($user, $this->ui($user, 'expired_offer'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0'), $this->myAccessButton($user)],
            ]);

            return;
        }

        if (ServiceNotifications::enabled() && $this->isSlotEnabled('order_email') && $order['buyer_email'] === null && ! $skipEmail) {
            $savedEmail = ServiceNotifications::email(
                (string) ($this->row('SELECT email FROM {{read:subscribers}} WHERE user_id = ?', [$user])['email'] ?? ''),
            );
            if ($savedEmail !== null) {
                $this->query('UPDATE bot_orders SET buyer_email = ?, email_requested_at = NULL WHERE store_id = {{store}} AND payload = ? AND user_id = ?',
                    [$savedEmail, $payload, $user]);
            } else {
                $this->clearStarsEmailRequest($user);
                $this->query('UPDATE bot_orders SET email_requested_at = ? WHERE store_id = {{store}} AND payload = ? AND user_id = ?',
                    [time(), $payload, $user]);
                $backBtn = $order['product_id'] !== null
                    ? $this->button($this->ui($user, 'back'), "product:{$order['product_id']}")
                    : $this->button($this->ui($user, 'back_course'), "course:{$order['course_id']}");
                $this->sendSlot($user, 'order_email', $this->ui($user, 'order_email'), [
                        [$this->button($this->ui($user, 'skip_email'), "invoice_skip:{$payload}")],
                        [$backBtn],
                    ]);

                return;
            }
        }
        if ($order['email_requested_at'] !== null) {
            $this->clearStarsEmailRequest($user);
        }

        try {
            ($this->api)('sendInvoice', [
                'chat_id' => $user,
                'title' => $order['title'],
                'description' => $this->ui($user, 'course_access_prefix').$this->duration($order['days'], $user).'.',
                'payload' => $payload,
                'start_parameter' => $order['product_id'] !== null ? "product_{$order['product_id']}" : "course_{$order['course_id']}",
                'currency' => 'XTR',
                'prices' => [['label' => $this->ui($user, 'course_access'), 'amount' => $order['stars']]],
            ]);
            if ($this->shouldVanishFor($user)) {
                $this->clearBuyerScreen($user);
            }
        } catch (TelegramError $exception) {
            if ($exception->getCode() !== 400) {
                throw $exception;
            }
            error_log($exception->getMessage());
            $this->send($user, $this->ui($user, 'invoice_failed'),
                [[$this->button($this->ui($user, 'support'), 'support')]]);
        }
    }

    private function clearStarsEmailRequest(int $user): void
    {
        $this->query('UPDATE bot_orders SET email_requested_at = NULL
            WHERE store_id = {{store}} AND user_id = ? AND email_requested_at IS NOT NULL', [$user]);
    }

    private function submitStarsEmail(int $user, string $text): bool
    {
        if (! ServiceNotifications::enabled() || $text === '' || str_starts_with($text, '/')) {
            return false;
        }

        $request = $this->row('SELECT payload FROM {{read:orders}} WHERE user_id = ? AND email_requested_at IS NOT NULL
            AND issued_at >= ? ORDER BY email_requested_at DESC LIMIT 1', [$user, time() - 1800]);
        if (! $request) {
            return false;
        }

        $payload = $request['payload'];
        $email = ServiceNotifications::email($text);
        if ($email === null) {
            $this->send($user, $this->ui($user, 'invalid_email'), [
                    [$this->button($this->ui($user, 'skip_email'), "invoice_skip:{$payload}")],
                ]);

            return true;
        }

        if ($this->currentOrder($payload, $user)) {
            $this->query('UPDATE bot_orders SET buyer_email = ?, email_requested_at = NULL
                WHERE store_id = {{store}} AND payload = ? AND user_id = ?', [$email, $payload, $user]);
            $this->ensureLearnerSubscriber($user);
            $this->query('UPDATE bot_subscribers SET email = COALESCE(email, ?) WHERE {{store}} = store_id AND user_id = ?',
                [$email, $user]);
        } else {
            $this->clearStarsEmailRequest($user);
        }
        $this->invoice($user, $payload);

        return true;
    }

    private function matchesPayment(array $order, array $payment): bool
    {
        return ($payment['currency'] ?? null) === 'XTR' && ($payment['total_amount'] ?? null) === $order['stars'];
    }

    private function checkout(array $checkout): void
    {
        $user = $checkout['from']['id'];
        $payload = $checkout['invoice_payload'];
        $queryId = $checkout['id'];
        if (str_starts_with($payload, 'donate_')) {
            $approved = $this->paymentsEnabled()
                && ($checkout['currency'] ?? null) === 'XTR'
                && $this->row(
                    "SELECT 1 FROM {{read:donations}} WHERE reference = ? AND user_id = ? AND channel = 'stars' AND state = 'pending' AND amount = ?",
                    [$payload, $user, (int) ($checkout['total_amount'] ?? -1)],
                ) !== null;
            $reply = ['pre_checkout_query_id' => $queryId, 'ok' => $approved];
            if (! $approved) {
                $reply['error_message'] = $this->ui($user, 'precheckout_failed');
            }
            ($this->api)('answerPreCheckoutQuery', $reply, 5);

            return;
        }
        $approved = $this->transaction(function () use ($checkout, $user, $payload, $queryId): bool {
            $order = $this->currentOrder($payload, $user);
            if (! $order || ! $this->matchesPayment($order, $checkout)) {
                return false;
            }
            $now = time();
            $pending = $order['product_id'] !== null
                ? $this->row(
                    'SELECT 1 FROM {{read:orders:o}} WHERE o.user_id = ? AND o.product_id = ? AND o.checkout_at > ? AND o.checkout_id <> ?
                     AND NOT EXISTS (SELECT 1 FROM {{read:payments:p}} WHERE p.payload = o.payload)',
                    [$user, $order['product_id'], $now - 300, $queryId],
                )
                : $this->row(
                    'SELECT 1 FROM {{read:orders:o}} WHERE o.user_id = ? AND o.product_id IS NULL AND o.course_id = ? AND o.checkout_at > ? AND o.checkout_id <> ?
                     AND NOT EXISTS (SELECT 1 FROM {{read:payments:p}} WHERE p.payload = o.payload)',
                    [$user, $order['course_id'], $now - 300, $queryId],
                );
            if ($pending) {
                return false;
            }
            $this->query('UPDATE bot_orders SET checkout_id = ?, checkout_at = ? WHERE {{store}} = store_id AND payload = ?', [$queryId, $now, $payload]);

            return true;
        });

        $reply = ['pre_checkout_query_id' => $queryId, 'ok' => $approved];
        if (! $approved) {
            $reply['error_message'] = $this->ui($user, 'precheckout_failed');
        }
        ($this->api)('answerPreCheckoutQuery', $reply, 5);
    }

    private function payment(int $user, array $event, int $timestamp, bool $refund): void
    {
        $payload = $event['invoice_payload'];
        $charge = $event['telegram_payment_charge_id'];
        if (str_starts_with($payload, 'donate_')) {
            $donation = $this->row("SELECT * FROM {{read:donations}} WHERE reference = ? AND channel = 'stars'", [$payload]);
            if (! $donation || ($event['currency'] ?? null) !== 'XTR' || ($event['total_amount'] ?? null) !== $donation['amount']
                || (! $refund && $user !== $donation['user_id'])) {
                error_log('Bot: получено платёжное событие доната без подходящей записи.');

                return;
            }
            if ($refund) {
                $this->query("UPDATE bot_donations SET state = 'refunded' WHERE {{store}} = store_id AND id = ?", [$donation['id']]);

                return;
            }
            $updated = $this->query(
                "UPDATE bot_donations SET state = 'paid', paid_at = ?, gateway_payment = ?
                 WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                [$timestamp, $charge, $donation['id']],
            )->rowCount();
            if ($updated) {
                $this->send($user, $this->ui($user, 'donate_thanks'), [
                    [$this->accountOrHomeButton($user)],
                ]);
            }

            return;
        }
        $order = $this->row('SELECT * FROM {{read:orders}} WHERE payload = ?', [$payload]);
        if (! $order || ! $this->matchesPayment($order, $event) || (! $refund && $user !== $order['user_id'])) {
            error_log('Bot: получено платёжное событие без подходящего заказа.');

            return;
        }

        $giftToken = null;
        $fulfilled = $this->transaction(function () use ($order, $payload, $charge, $timestamp, $refund, &$giftToken): bool {
            $inserted = $this->query(
                'INSERT OR IGNORE INTO bot_payments (store_id, id, payload, charge, paid_at, refunded_at) VALUES ({{store}}, {{next:payments}}, ?, ?, ?, ?)',
                [$payload, $charge, $timestamp, $refund ? $timestamp : null],
            )->rowCount() > 0;
            $payment = $this->row('SELECT * FROM {{read:payments}} WHERE charge = ? AND payload = ?', [$charge, $payload]);
            if (! $payment) {
                return false;
            }
            if ($refund) {
                $this->revokePayment($payment, $timestamp);

                return false;
            }
            if ($payment['refunded_at'] !== null) {
                return false;
            }

            if ($inserted && $order['promo_id'] !== null) {
                $this->query('UPDATE bot_promo_codes SET uses = uses + 1 WHERE {{store}} = store_id AND id = ?', [$order['promo_id']]);
            }
            if ($order['gift_id'] !== null) {
                $this->query(
                    "UPDATE bot_gifts SET state = 'active', source = ? WHERE {{store}} = store_id AND id = ? AND state = 'pending'",
                    ["payment:{$payment['id']}", $order['gift_id']],
                );
                $giftToken = $this->row('SELECT token FROM {{read:gifts}} WHERE id = ?', [$order['gift_id']])['token'] ?? null;

                return true;
            }

            if ($order['product_id'] !== null && $product = $this->getProduct((int) $order['product_id'])) {
                $tariff = ! empty($order['tariff_id']) ? $this->getTariff((int) $order['tariff_id']) : null;
                $this->grantProductAccess(
                    $order['user_id'],
                    $product,
                    $tariff,
                    "payment:{$payment['id']}",
                    $payment['paid_at'],
                    $order['days'],
                    $inserted ? 'purchase' : '',
                    "purchase:{$payment['id']}",
                );
            } else {
                $this->grant($order['user_id'], $order['course_id'], "payment:{$payment['id']}", $payment['paid_at'], $order['days']);
                if ($inserted) {
                    $this->enqueue('purchase', "purchase:{$payment['id']}", $order['user_id'], $order['course_id'], $payment['paid_at']);
                }
            }
            if ($inserted) {
                ServiceNotifications::coursePaid(
                    $order['store_id'], $payment['id'], $order['course_id'] ?: (int) ($order['product_id'] ?? 0), 'stars', $order['buyer_email'], $order['stars'], 'XTR',
                );
            }

            return true;
        });

        if ($fulfilled) {
            if ($giftToken !== null) {
                $this->sendGiftShare($user, $giftToken);

                return;
            }
            $buttons = $order['product_id'] !== null
                ? $this->afterProductAccessButtons($user)
                : [[$this->button($this->ui($user, 'open_course'), "course:{$order['course_id']}")]];
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), $buttons);
        }
    }

    private function revokePayment(array $payment, int $timestamp): void
    {
        $this->query('UPDATE bot_payments SET refunded_at = COALESCE(refunded_at, ?) WHERE {{store}} = store_id AND id = ?', [$timestamp, $payment['id']]);
        $order = $this->row('SELECT user_id, course_id, product_id, gift_id FROM {{read:orders}} WHERE payload = ?', [$payment['payload']]);
        if ($order && $order['gift_id'] !== null) {
            $this->query("UPDATE bot_gifts SET state = 'revoked' WHERE {{store}} = store_id AND id = ?", [$order['gift_id']]);
            $this->query('DELETE FROM bot_access_grants WHERE {{store}} = store_id AND source = ?', ["gift:{$order['gift_id']}"]);
            $this->query('UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND source = ?', ["gift:{$order['gift_id']}"]);

            return;
        }
        $source = "payment:{$payment['id']}";
        if ($order) {
            $this->query(
                'DELETE FROM bot_access_grants WHERE {{store}} = store_id AND source = ? AND user_id = ?',
                [$source, $order['user_id']],
            );
            $this->query(
                'UPDATE bot_product_subscriptions SET revoked = 1 WHERE {{store}} = store_id AND source = ? AND user_id = ?',
                [$source, $order['user_id']],
            );
        }
        if ($payment['refunded_at'] === null && $order) {
            if ($order['product_id'] !== null) {
                foreach ($this->productResourceCourseIds((int) $order['product_id']) as $cId) {
                    $this->enqueue('refund', "refund:{$payment['id']}:c{$cId}", $order['user_id'], $cId, $timestamp);
                }
            } else {
                $this->enqueue('refund', "refund:{$payment['id']}", $order['user_id'], $order['course_id'], $timestamp);
            }
        }
    }

    private function sales(int $user, int $id, int $page): void
    {
        $totals = $this->row(
            'SELECT COUNT(p.id) AS count, COALESCE(SUM(o.stars), 0) AS stars FROM {{read:payments:p}}
             JOIN {{read:orders:o}} USING (payload) WHERE o.course_id = ? AND p.refunded_at IS NULL',
            [$id],
        );
        $limit = BotConfig::PAGE + 1;
        $payments = $this->query(
            'SELECT p.id, p.refunded_at, o.user_id, o.stars FROM {{read:payments:p}}
             JOIN {{read:orders:o}} USING (payload) WHERE o.course_id = ? ORDER BY p.id DESC LIMIT ? OFFSET ?',
            [$id, $limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [];
        foreach (array_slice($payments, 0, BotConfig::PAGE) as $payment) {
            $status = $payment['refunded_at'] ? $this->adminUi($user, 'sales_refunded_tag') : "{$payment['stars']} ⭐";
            $buttons[] = [$this->button("#{$payment['id']} · {$payment['user_id']} · {$status}", "refund_info:{$payment['id']}")];
        }
        $text = $this->adminUi($user, 'sales_totals', ['stars' => $totals['stars'], 'count' => $totals['count']]);
        $this->send($user, $text,
            $this->pages($user, $buttons, "sales:{$id}.", $page, count($payments) === $limit, [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")], true));
    }

    private function refund(int $user, int $id, bool $confirmed): void
    {
        $payment = $this->row(
            'SELECT p.*, o.user_id, o.course_id, o.tariff_id, o.stars FROM {{read:payments:p}} JOIN {{read:orders:o}} USING (payload) WHERE p.id = ?',
            [$id],
        );
        if (! $payment) {
            return;
        }
        $backAction = ! empty($payment['tariff_id']) ? "tariff_orders:{$payment['tariff_id']}.0" : "sales:{$payment['course_id']}.0";
        $buttons = [[$this->button($this->adminUi($user, 'btn_to_payments'), $backAction)]];
        if ($payment['refunded_at']) {
            $this->send($user, $this->adminUi($user, 'refund_already', ['id' => $id]), $buttons);

            return;
        }
        if (! $confirmed) {
            array_unshift($buttons, [$this->button($this->adminUi($user, 'btn_confirm_refund', ['stars' => $payment['stars']]), "refund_confirm:{$id}")]);
            $this->send($user, $this->adminUi($user, 'refund_confirm_prompt', ['id' => $id, 'user' => $payment['user_id']]), $buttons);

            return;
        }
        try {
            ($this->api)('refundStarPayment', [
                'user_id' => $payment['user_id'],
                'telegram_payment_charge_id' => $payment['charge'],
            ]);
        } catch (TelegramError $exception) {
            if ($exception->getCode() !== 400) {
                throw $exception;
            }
            if (! str_contains($exception->getMessage(), 'CHARGE_ALREADY_REFUNDED')) {
                error_log($exception->getMessage());
                $this->send($user, $this->adminUi($user, 'refund_declined', ['id' => $id]), $buttons);

                return;
            }
        }
        $this->transaction(fn () => $this->revokePayment($payment, time()));
        $this->send($user, $this->adminUi($user, 'refund_done', ['id' => $id]), $buttons);
    }
}
