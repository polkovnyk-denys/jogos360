<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\Telegram\TelegramError;

trait GiftsAndDonations
{
    private function giftsEnabled(): bool
    {
        return $this->setting('gifts_enabled', '0') === '1';
    }

    private function donationsEnabled(): bool
    {
        return $this->setting('donations_enabled', '0') === '1';
    }

    private function donationStarPresets(): array
    {
        $raw = $this->setting('donate_amounts_stars', '50,100,250,500');
        $values = array_values(array_unique(array_filter(
            array_map(static fn (string $part): int => (int) trim($part), explode(',', $raw)),
            static fn (int $amount): bool => $amount >= 1 && $amount <= 25000,
        )));

        return $values !== [] ? array_slice($values, 0, 6) : [50, 100, 250, 500];
    }

    private function giftSettingsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->giftsEnabled();
        $active = (int) $this->query("SELECT COUNT(*) FROM {{read:gifts}} WHERE state = 'active'")->fetchColumn();
        $claimed = (int) $this->query("SELECT COUNT(*) FROM {{read:gifts}} WHERE state = 'claimed'")->fetchColumn();
        $text = $this->adminUi($user, 'gifts_card', [
            'status' => $this->adminUi($user, $enabled ? 'gift_on' : 'gift_off'),
            'active' => $active,
            'claimed' => $claimed,
        ]);
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "cb_gift_toggle:{$toggle}")],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function toggleGifts(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('gifts_enabled', $argument === 'on' ? '1' : '0');
        $this->giftSettingsMenu($user);
    }

    private function donateSettingsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->donationsEnabled();
        $starsTotal = (int) $this->query("SELECT COALESCE(SUM(amount), 0) FROM {{read:donations}} WHERE channel = 'stars' AND state = 'paid'")->fetchColumn();
        $paidCount = (int) $this->query("SELECT COUNT(*) FROM {{read:donations}} WHERE state = 'paid'")->fetchColumn();
        $presets = implode(', ', $this->donationStarPresets());
        $text = $this->adminUi($user, 'donations_card', [
            'status' => $this->adminUi($user, $enabled ? 'donations_on' : 'donations_off'),
            'presets' => $presets,
            'count' => $paidCount,
        ]).($starsTotal ? " ({$starsTotal} ⭐)" : '');
        if ($this->checkout !== null) {
            $text .= $this->adminUi($user, 'donations_web_line', ['url' => $this->checkout->link('donate')]);
        }
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "cb_donate_toggle:{$toggle}")],
            [$this->button($this->adminUi($user, 'btn_donate_amounts'), 'cb_donate_amounts')],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function toggleDonations(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('donations_enabled', $argument === 'on' ? '1' : '0');
        $this->donateSettingsMenu($user);
    }

    private function beginDonateAmounts(int $user): void
    {
        $this->saveSession($user, ['type' => 'donate_amounts']);
        $this->send($user, $this->adminUi($user, 'donate_amounts_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_donate')],
        ]);
    }

    private function saveDonateAmounts(int $user, string $text): void
    {
        $amounts = [];
        foreach (explode(',', $text) as $part) {
            $value = filter_var(trim($part), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25000]]);
            if ($value === false) {
                $this->send($user, $this->adminUi($user, 'donate_amounts_invalid'));

                return;
            }
            $amounts[] = $value;
        }
        $amounts = array_values(array_unique($amounts));
        if ($amounts === [] || count($amounts) > 6) {
            $this->send($user, $this->adminUi($user, 'donate_amounts_invalid'));

            return;
        }
        $this->setSetting('donate_amounts_stars', implode(',', $amounts));
        $this->donateSettingsMenu($user);
    }

    private function giftMenu(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || ! $course['published'] || ! $this->giftsEnabled()) {
            $this->course($user, $courseId);

            return;
        }
        $buttons = [];
        if ($course['stars'] > 0 && $this->paymentsEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'gift_buy_stars', ['amount' => $course['stars']]), "gift_stars:{$courseId}")];
        }
        if ($this->checkout !== null && $this->checkout->available($courseId)) {
            $buttons[] = [['text' => $this->ui($user, 'gift_buy_web'), 'url' => $this->checkout->link('course', [
                'course' => $courseId, 'gift' => 1, 'lang' => $this->language($user),
            ])]];
        }
        if ($this->isTestPaymentEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'gift_buy_test'), "gift_test:{$courseId}")];
        }
        if ($buttons === []) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [[$this->button($this->ui($user, 'back_course'), "course:{$courseId}")]]);

            return;
        }
        $buttons[] = [$this->button($this->ui($user, 'back_course'), "course:{$courseId}")];
        $this->send($user, $this->ui($user, 'gift_intro', ['title' => $course['title']]), $buttons);
    }

    private function buyGiftWithStars(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || ! $course['published'] || ! $course['stars'] || ! $this->giftsEnabled() || ! $this->paymentsEnabled()) {
            $this->course($user, $courseId);

            return;
        }
        $payload = bin2hex(random_bytes(16));
        $this->transaction(function () use ($user, $course, $payload): void {
            $token = bin2hex(random_bytes(12));
            $this->query(
                "INSERT INTO bot_gifts (store_id, id, token, course_id, days, buyer_user_id, source, state, created_at)
                 VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, ?, ?, 'pending', ?)",
                [$token, $course['id'], $course['days'], $user, "order:{$payload}", time()],
            );
            $giftId = (int) $this->database->lastInsertId();
            $this->query(
                'INSERT INTO bot_orders (store_id, payload, user_id, course_id, stars, days, issued_at, gift_id)
                 VALUES ({{store}}, ?, ?, ?, ?, ?, ?, ?)',
                [$payload, $user, $course['id'], $course['stars'], $course['days'], time(), $giftId],
            );
        });
        $this->invoice($user, $payload);
    }

    private function buyTestGift(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || ! $course['published'] || ! $this->giftsEnabled() || ! $this->isTestPaymentEnabled()) {
            $this->course($user, $courseId);

            return;
        }
        $token = $this->transaction(function () use ($user, $course): string {
            $token = bin2hex(random_bytes(12));
            $now = time();
            $this->query(
                "INSERT INTO bot_gifts (store_id, id, token, course_id, days, buyer_user_id, source, state, created_at)
                 VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, ?, ?, 'active', ?)",
                [$token, $course['id'], $course['days'], $user, "test:{$now}", $now],
            );

            return $token;
        });
        $this->sendGiftShare($user, $token);
    }

    private function sendGiftShare(int $user, string $token): void
    {
        $link = "gift_{$token}";
        $username = $this->botUsername();
        if ($username !== '') {
            $link = "https://t.me/{$username}?start=gift_{$token}";
        }
        $buttons = str_starts_with($link, 'https://')
            ? [[['text' => $this->ui($user, 'gift_open_link'), 'url' => $link]]]
            : [];
        $this->send($user, $this->ui($user, 'gift_ready')."\n{$link}", $buttons);
    }

    private function claimGift(int $user, string $token): void
    {
        $result = $this->transaction(function () use ($user, $token): ?array {
            $gift = $this->row("SELECT * FROM {{read:gifts}} WHERE token = ? AND state = 'active'", [$token]);
            if (! $gift) {
                return null;
            }
            $now = time();
            $updated = $this->query(
                "UPDATE bot_gifts SET state = 'claimed', claimed_by = ?, claimed_at = ? WHERE {{store}} = store_id AND id = ? AND state = 'active'",
                [$user, $now, $gift['id']],
            )->rowCount();
            if (! $updated) {
                return null;
            }
            $course = (int) $gift['course_id'];
            $productId = $gift['product_id'] !== null ? (int) $gift['product_id'] : null;
            if ($productId !== null && $product = $this->getProduct($productId)) {
                $tariff = ! empty($gift['tariff_id']) ? $this->getTariff((int) $gift['tariff_id']) : null;
                $this->grantProductAccess($user, $product, $tariff, "gift:{$gift['id']}", $now, (int) $gift['days'], 'purchase', "gift_purchase:{$gift['id']}");
            } else {
                $existing = $this->access($user, $course);
                $start = max($now, $existing['expires_at'] ?? $now);
                $this->grant($user, $course, "gift:{$gift['id']}", $start, (int) $gift['days']);
                $this->enqueue('purchase', "gift_purchase:{$gift['id']}", $user, $course, $now);
            }

            return ['course' => $course, 'product' => $productId];
        });

        if ($result === null) {
            $this->send($user, $this->ui($user, 'gift_failed'), [
                [$this->button($this->ui($user, 'catalog'), 'catalog:0')],
            ]);

            return;
        }
        $this->send($user, $this->ui($user, 'gift_claimed'), $result['product'] !== null ? $this->afterProductAccessButtons($user) : []);
        if ($result['product'] === null) {
            $this->course($user, $result['course']);
        }
    }

    private function giftProductMenu(int $user, int $productId): void
    {
        $product = $this->getProduct($productId);
        if (! $product || ! $product['published'] || ! $this->giftsEnabled()) {
            $this->product($user, $productId);

            return;
        }
        $tariffs = $this->query(
            'SELECT * FROM {{read:tariffs}} WHERE product_id = ? AND enabled = 1 ORDER BY id',
            [$productId],
        )->fetchAll();
        $locale = $this->language($user);
        $buttons = [];
        foreach ($tariffs as $tariff) {
            $amount = $tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount'];
            $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
            $labelPrefix = "🎁 {$tariff['title']}".($days > 0 ? ' · '.BotLocale::duration($locale, $days) : '');
            $starsAmount = $amount > 0 ? $this->tariffStarsAmount($tariff) : null;
            $hasWebCheckout = $this->checkout !== null && ! in_array($tariff['currency'], ['XTR', 'FREE'], true) && $amount > 0
                && $this->checkout->availableForTariff((int) $tariff['id'], $tariff['currency'], $amount);
            if ($starsAmount !== null && $starsAmount > 0) {
                $buttons[] = [$this->button("{$labelPrefix} ({$starsAmount} ⭐)", "gift_tariff_stars:{$tariff['id']}")];
            }
            if ($hasWebCheckout) {
                $price = $this->formatMoneyAmount($tariff['currency'], $amount);
                $buttons[] = [$this->webTariffButton($user, "{$labelPrefix} ({$price})", [
                    'product' => $productId, 'tariff' => $tariff['id'], 'gift' => 1, 'lang' => $locale,
                ])];
            } elseif (($starsAmount === null || $starsAmount <= 0) && $this->isTestPaymentEnabled()) {
                $buttons[] = [$this->button("🧪 {$labelPrefix}", "gift_tariff_test:{$tariff['id']}")];
            }
        }
        if ($buttons === []) {
            $this->sendSlot($user, 'sales_unavailable', $this->ui($user, 'sales_unavailable'), [
                [$this->button($this->ui($user, 'back'), "product:{$productId}")],
            ]);

            return;
        }
        $buttons[] = [$this->button($this->ui($user, 'back'), "product:{$productId}")];
        $this->send($user, $this->ui($user, 'gift_intro', ['title' => $product['title']]), $buttons);
    }

    private function buyTariffGiftWithStars(int $user, int $tariffId): void
    {
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        $sourceAmount = $tariff ? ($tariff['kind'] === 'trial' ? (int) $tariff['trial_amount'] : (int) $tariff['amount']) : 0;
        $starsAmount = $tariff ? $this->tariffStarsAmount($tariff) : null;
        $days = $tariff ? ($tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days']) : 0;
        if (! $product || ! $product['published'] || ! $tariff['enabled'] || $starsAmount === null || $starsAmount <= 0
            || ! $this->giftsEnabled()) {
            return;
        }
        $courseIds = $this->tariffEffectiveCourseIds((int) $product['id'], $tariffId);
        $firstCourse = $courseIds[0] ?? 0;
        $payload = bin2hex(random_bytes(16));
        $this->transaction(function () use ($user, $product, $tariff, $firstCourse, $starsAmount, $sourceAmount, $days, $payload): void {
            $token = bin2hex(random_bytes(12));
            $this->query(
                "INSERT INTO bot_gifts (store_id, id, token, course_id, product_id, tariff_id, days, buyer_user_id, source, state, created_at)
                 VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                [$token, $firstCourse, $product['id'], $tariff['id'], $days, $user, "order:{$payload}", time()],
            );
            $giftId = (int) $this->database->lastInsertId();
            $this->query(
                'INSERT INTO bot_orders (store_id, payload, user_id, course_id, product_id, tariff_id, stars, quote_currency, quote_amount, days, issued_at, gift_id)
                 VALUES ({{store}}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $payload,
                    $user,
                    $firstCourse,
                    $product['id'],
                    $tariff['id'],
                    $starsAmount,
                    $tariff['currency'] !== 'XTR' ? $tariff['currency'] : null,
                    $tariff['currency'] !== 'XTR' ? $sourceAmount : null,
                    $days,
                    time(),
                    $giftId,
                ],
            );
        });
        $this->invoice($user, $payload);
    }

    private function buyTariffTestGift(int $user, int $tariffId, bool $skipEmail = false): void
    {
        $tariff = $this->getTariff($tariffId);
        $product = $tariff ? $this->getProduct((int) $tariff['product_id']) : null;
        if (! $product || ! $product['published'] || ! $tariff['enabled'] || ! $this->giftsEnabled() || ! $this->isTestPaymentEnabled()) {
            return;
        }
        if ($this->requestOrderEmail($user, $product['id'], 'gift_test', (string) $tariffId, "gift_prod:{$product['id']}", $skipEmail)) {
            return;
        }
        $days = $tariff['kind'] === 'trial' ? (int) $tariff['trial_days'] : (int) $tariff['days'];
        $firstCourse = $this->tariffEffectiveCourseIds((int) $product['id'], $tariffId)[0] ?? 0;
        $token = $this->transaction(function () use ($user, $product, $tariff, $firstCourse, $days): string {
            $token = bin2hex(random_bytes(12));
            $now = time();
            $this->query(
                "INSERT INTO bot_gifts (store_id, id, token, course_id, product_id, tariff_id, days, buyer_user_id, source, state, created_at)
                 VALUES ({{store}}, {{next:gifts}}, ?, ?, ?, ?, ?, ?, ?, 'active', ?)",
                [$token, $firstCourse, $product['id'], $tariff['id'], $days, $user, "test:{$now}", $now],
            );

            return $token;
        });
        $this->sendGiftShare($user, $token);
    }

    private function donateMenu(int $user): void
    {
        if (! $this->donationsEnabled()) {
            $this->allowProjects ? $this->menu($user) : $this->learnerAccount($user);

            return;
        }
        $buttons = [];
        if ($this->paymentsEnabled()) {
            $starButtons = array_map(
                fn (int $amount): array => $this->button("{$amount} ⭐", "donate_stars:{$amount}"),
                $this->donationStarPresets(),
            );
            foreach (array_chunk($starButtons, 2) as $row) {
                $buttons[] = $row;
            }
            $buttons[] = [$this->button($this->ui($user, 'donate_custom_stars'), 'donate_stars_custom')];
        }
        if ($this->checkout !== null && $this->checkout->donationProviders() !== []) {
            $buttons[] = [['text' => $this->ui($user, 'donate_web'), 'url' => $this->checkout->link('donate', ['lang' => $this->language($user)])]];
        }
        if ($this->isTestPaymentEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'donate_test'), 'donate_test')];
        }
        $buttons[] = [$this->accountOrHomeButton($user)];
        $this->send($user, $this->ui($user, 'donate_intro'), $buttons);
    }

    private function beginCustomStarsDonate(int $user): void
    {
        if (! $this->donationsEnabled() || ! $this->paymentsEnabled()) {
            $this->donateMenu($user);

            return;
        }
        $this->saveSubscriberState($user, ['type' => 'buyer_donate']);
        $this->send($user, $this->ui($user, 'donate_custom_prompt'), [
            [$this->button($this->ui($user, 'cancel'), 'donate')],
        ]);
    }

    private function submitCustomStarsDonate(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $state = $this->subscriberState($user);
        if (($state['type'] ?? '') !== 'buyer_donate') {
            return false;
        }
        $amount = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 25000]]);
        if ($amount === false) {
            $this->send($user, $this->ui($user, 'donate_custom_invalid'), [
                [$this->button($this->ui($user, 'cancel'), 'donate')],
            ]);

            return true;
        }
        $this->clearSubscriberState($user);
        $this->donateWithStars($user, $amount);

        return true;
    }

    private function donateWithStars(int $user, int $amount): void
    {
        if (! $this->donationsEnabled() || ! $this->paymentsEnabled() || $amount < 1 || $amount > 25000) {
            $this->donateMenu($user);

            return;
        }
        $payload = 'donate_'.bin2hex(random_bytes(16));
        $this->query(
            "INSERT INTO bot_donations (store_id, id, reference, user_id, channel, provider, amount, currency, state, created_at)
             VALUES ({{store}}, {{next:donations}}, ?, ?, 'stars', 'stars', ?, 'XTR', 'pending', ?)",
            [$payload, $user, $amount, time()],
        );
        try {
            ($this->api)('sendInvoice', [
                'chat_id' => $user,
                'title' => $this->ui($user, 'donate_title'),
                'description' => $this->ui($user, 'donate_intro'),
                'payload' => $payload,
                'start_parameter' => 'donate',
                'currency' => 'XTR',
                'prices' => [['label' => $this->ui($user, 'donate_title'), 'amount' => $amount]],
            ]);
            if ($this->shouldVanishFor($user)) {
                $this->clearBuyerScreen($user);
            }
        } catch (TelegramError $exception) {
            if ($exception->getCode() !== 400) {
                throw $exception;
            }
            error_log($exception->getMessage());
            $this->send($user, $this->ui($user, 'invoice_failed'));
        }
    }

    private function donateTest(int $user): void
    {
        if (! $this->donationsEnabled() || ! $this->isTestPaymentEnabled()) {
            $this->donateMenu($user);

            return;
        }
        $now = time();
        $this->query(
            "INSERT INTO bot_donations (store_id, id, reference, user_id, channel, provider, amount, currency, state, created_at, paid_at)
             VALUES ({{store}}, {{next:donations}}, ?, ?, 'test', 'test', 0, 'TEST', 'paid', ?, ?)",
            ['test_donate_'.bin2hex(random_bytes(8)), $user, $now, $now],
        );
        $this->send($user, $this->ui($user, 'donate_thanks'), [
            [$this->accountOrHomeButton($user)],
        ]);
    }
}
