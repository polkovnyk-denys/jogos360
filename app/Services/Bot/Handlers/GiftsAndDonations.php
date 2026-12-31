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
        $this->answerCallbackAlert($this->adminUi($user, 'cb_gift_locked_alert'), true);
    }

    private function toggleGifts(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('gifts_enabled', $argument === 'on' ? '1' : '0');
        $this->giftSettingsMenu($user);
    }

    private const DONATION_CURRENCIES = ['USD', 'EUR', 'UAH', 'RUB', 'KZT', 'GBP', 'PLN', 'USDT', 'TON', 'BTC'];

    private function donationCurrency(): string
    {
        $cur = strtoupper(trim($this->setting('donate_currency', 'USD')));

        return ($cur !== '' && $cur !== 'XTR') ? $cur : 'USD';
    }

    private function formatDonationAmount(int $amount, ?string $currency = null): string
    {
        $cur = strtoupper(trim($currency ?? $this->donationCurrency()));

        return "{$amount} {$cur}";
    }

    private function donateSettingsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->donationsEnabled();
        $currency = $this->donationCurrency();
        $paidCount = (int) $this->query("SELECT COUNT(*) FROM {{read:donations}} WHERE state = 'paid'")->fetchColumn();
        $presets = implode(', ', $this->donationStarPresets());
        $text = $this->adminUi($user, 'donations_card', [
            'status' => $this->adminUi($user, $enabled ? 'donations_on' : 'donations_off'),
            'presets' => $presets,
            'count' => $paidCount,
        ]);
        $text .= $this->adminUi($user, 'donations_currency_line', ['currency' => $currency]);
        $botUsername = $this->botUsername();
        if ($botUsername !== '') {
            $text .= $this->adminUi($user, 'donations_bot_line', ['url' => 'https://t.me/'.ltrim($botUsername, '@').'?start=donate']);
        } elseif ($this->checkout !== null) {
            $text .= $this->adminUi($user, 'donations_web_line', ['url' => $this->checkout->link('donate')]);
        }
        $selectedPs = $this->storeDonationPaymentSystems();
        if ($selectedPs !== []) {
            $names = implode(', ', array_map(static fn (array $ps): string => (string) $ps['title'], $selectedPs));
            $text .= $this->adminUi($user, 'donations_ps_line', ['systems' => $names]);
        } else {
            $text .= $this->adminUi($user, 'donations_ps_none');
        }
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "cb_donate_toggle:{$toggle}")],
            [
                $this->button($this->adminUi($user, 'btn_donate_amounts'), 'cb_donate_amounts'),
                $this->button($this->adminUi($user, 'btn_donate_currency', ['currency' => $currency]), 'cb_donate_cur'),
            ],
            [$this->button($this->adminUi($user, 'btn_donate_ps'), 'cb_donate_ps')],
            [$this->button($this->adminUi($user, 'btn_donate_msg'), 'cb_donate_msg')],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function donateCurrencyMenu(int $user): void
    {
        $this->saveSession($user, null);
        $current = $this->donationCurrency();
        $available = self::DONATION_CURRENCIES;
        foreach ($this->storeDonationPaymentSystems() as $ps) {
            $default = strtoupper(trim((string) ($ps['default_currency'] ?? '')));
            if ($default !== '' && ! in_array($default, $available, true)) {
                $available[] = $default;
            }
            $decoded = json_decode((string) ($ps['currencies'] ?? '[]'), true);
            if (is_array($decoded)) {
                foreach ($decoded as $c) {
                    $code = strtoupper(trim((string) $c));
                    if ($code !== '' && ! in_array($code, $available, true)) {
                        $available[] = $code;
                    }
                }
            }
        }
        $buttons = [];
        $row = [];
        foreach ($available as $code) {
            $mark = $code === $current ? '● ' : '';
            $row[] = $this->button("{$mark}{$code}", "cb_donate_cur_set:{$code}");
            if (count($row) === 3) {
                $buttons[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $buttons[] = $row;
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_donate')];
        $this->send($user, $this->adminUi($user, 'donations_currency_prompt', ['currency' => $current]), $buttons);
    }

    private function donateMessageMenu(int $user): void
    {
        $this->saveSession($user, null);
        $customText = $this->setting('donate_msg_text', '');
        $mediaKind = $this->setting('donate_msg_media_kind', '');
        $fileId = $this->setting('donate_msg_file_id', '');
        $hasMedia = $mediaKind !== '' && $fileId !== '';

        $textPreview = $customText !== ''
            ? $customText
            : $this->adminUi($user, 'donations_msg_default_note');

        $body = $this->adminUi($user, 'donations_msg_card', [
            'media' => $this->productMediaLabel($user, $hasMedia ? $mediaKind : null),
            'text' => $textPreview,
        ]);

        $buttons = [
            [$this->button($this->adminUi($user, 'btn_donate_msg_text'), 'cb_donate_msg_text')],
            [
                $hasMedia
                    ? $this->button($this->adminUi($user, 'btn_donate_msg_del_media'), 'cb_donate_msg_del_media')
                    : $this->button($this->adminUi($user, 'btn_donate_msg_media'), 'cb_donate_msg_media'),
                $this->button($this->adminUi($user, 'btn_prod_preview'), 'cb_donate_msg_preview'),
            ],
        ];
        if ($customText !== '') {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_donate_msg_reset'), 'cb_donate_msg_reset')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_donate')];

        $this->send($user, $body, $buttons);
    }

    private function beginDonateMessageText(int $user): void
    {
        $this->saveSession($user, ['type' => 'donate_msg_text']);
        $this->send($user, $this->adminUi($user, 'donations_msg_text_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_donate_msg')],
        ]);
    }

    private function saveDonateMessageText(int $user, string $text): void
    {
        $trimmed = trim($text);
        if ($trimmed === '' || mb_strlen($trimmed) > 3000) {
            $this->send($user, $this->adminUi($user, 'donations_msg_text_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_donate_msg')],
            ]);

            return;
        }
        $this->setSetting('donate_msg_text', $trimmed);
        $this->saveSession($user, null);
        $this->donateMessageMenu($user);
    }

    private function resetDonateMessageText(int $user): void
    {
        $this->setSetting('donate_msg_text', '');
        $this->donateMessageMenu($user);
    }

    private function beginDonateMessageMedia(int $user): void
    {
        $this->saveSession($user, ['type' => 'donate_msg_media']);
        $this->send($user, $this->adminUi($user, 'donations_msg_media_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_donate_msg')],
        ]);
    }

    private function saveDonateMessageMedia(int $user, array $message, ?array $content = null): void
    {
        $content ??= $this->lessonContent($message);
        if ($content === null || $content[0] === 'text' || ! is_string($content[1]) || $content[1] === '') {
            $this->send($user, $this->adminUi($user, 'prod_media_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_donate_msg')],
            ]);

            return;
        }
        [$kind, $fileId] = $content;
        $this->setSetting('donate_msg_media_kind', $kind);
        $this->setSetting('donate_msg_file_id', $fileId);
        $this->saveSession($user, null);
        $this->donateMessageMenu($user);
    }

    private function deleteDonateMessageMedia(int $user): void
    {
        $this->setSetting('donate_msg_media_kind', '');
        $this->setSetting('donate_msg_file_id', '');
        $this->donateMessageMenu($user);
    }

    private function sendDonatePrompt(int $user, array $buttons, bool $preview = false): void
    {
        $customText = $this->setting('donate_msg_text', '');
        $text = $customText !== '' ? $customText : $this->ui($user, 'donate_intro');
        $mediaKind = $this->setting('donate_msg_media_kind', '');
        $fileId = $this->setting('donate_msg_file_id', '');
        if ($mediaKind !== '' && $fileId !== '' && $this->hasBot()) {
            if ($preview) {
                $this->sendPreviewMaterial($user, $mediaKind, $fileId, $text, $buttons);

                return;
            }
            $this->sendMaterial($user, $mediaKind, $fileId, $text, $buttons, protected: $this->protectContentEnabled());

            return;
        }
        $this->send($user, $text, $buttons);
    }

    private function previewDonateMessage(int $user): void
    {
        $this->sendDonatePrompt($user, [
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_donate_msg')],
        ], preview: true);
    }

    private function selectDonateCurrency(int $user, string $currency): void
    {
        $code = strtoupper(trim($currency));
        if ($code !== 'XTR' && preg_match('/^[A-Z0-9]{2,10}$/D', $code)) {
            $this->setSetting('donate_currency', $code);
        }
        $this->donateSettingsMenu($user);
    }

    /** @return list<int> */
    private function donationPaymentSystemIds(): array
    {
        $raw = $this->setting('donate_payment_system_ids', '[]');
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $decoded), static fn (int $id): bool => $id > 0)));
    }

    /** @param list<int> $ids */
    private function saveDonationPaymentSystemIds(array $ids): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $this->setSetting('donate_payment_system_ids', json_encode($clean, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private function storeDonationPaymentSystems(): array
    {
        $ids = $this->donationPaymentSystemIds();
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return $this->query(
            "SELECT id, provider, title, default_currency, currencies, details, media_kind, file_id
             FROM {{read:payment_systems}}
             WHERE id IN ({$placeholders})
             ORDER BY id",
            $ids,
        )->fetchAll();
    }

    private function donatePaymentSystemsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $systems = $this->query(
            'SELECT id, provider, title, default_currency FROM {{read:payment_systems}} ORDER BY id',
        )->fetchAll();
        $selected = array_flip($this->donationPaymentSystemIds());
        $buttons = [];
        foreach ($systems as $ps) {
            $id = (int) $ps['id'];
            $icon = isset($selected[$id]) ? '✅' : '⚪';
            $cur = trim((string) ($ps['default_currency'] ?? ''));
            $label = "{$icon} {$ps['title']}".($cur !== '' ? " ({$cur})" : '');
            $buttons[] = [$this->button($label, "cb_donate_ps_toggle:{$id}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_donate')];
        $text = $systems === []
            ? $this->adminUi($user, 'donations_ps_empty')
            : $this->adminUi($user, 'donations_ps_prompt');
        $this->send($user, $text, $buttons);
    }

    private function toggleDonatePaymentSystem(int $user, int $psId): void
    {
        $exists = $this->row('SELECT id FROM {{read:payment_systems}} WHERE id = ?', [$psId]);
        if ($exists) {
            $ids = $this->donationPaymentSystemIds();
            if (in_array($psId, $ids, true)) {
                $ids = array_values(array_filter($ids, static fn (int $id): bool => $id !== $psId));
            } else {
                $ids[] = $psId;
            }
            $this->saveDonationPaymentSystemIds($ids);
        }
        $this->donatePaymentSystemsMenu($user);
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
            $link = $this->telegramStartLink($username, "gift_{$token}");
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
        $currency = $this->donationCurrency();
        $buttons = [];
        $presetButtons = array_map(
            fn (int $amount): array => $this->button($this->formatDonationAmount($amount, $currency), "donate_amount:{$amount}"),
            $this->donationStarPresets(),
        );
        foreach (array_chunk($presetButtons, 2) as $row) {
            $buttons[] = $row;
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_donate_custom_amount'), 'donate_custom')];
        if ($this->isTestPaymentEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'donate_test'), 'donate_test')];
        }
        $buttons[] = [$this->accountOrHomeButton($user)];
        $this->sendDonatePrompt($user, $buttons);
    }

    private function donateSelectPaymentSystem(int $user, int $amount): void
    {
        if (! $this->donationsEnabled() || $amount < 1 || $amount > 1_000_000) {
            $this->donateMenu($user);

            return;
        }
        $currency = $this->donationCurrency();
        $amountLabel = $this->formatDonationAmount($amount, $currency);
        $buttons = [];
        foreach ($this->storeDonationPaymentSystems() as $ps) {
            $cur = trim((string) ($ps['default_currency'] ?? ''));
            $label = "💳 {$ps['title']}".($cur !== '' ? " ({$cur})" : '');
            $buttons[] = [$this->button($label, "donate_ps_pay:{$ps['id']}.{$amount}")];
        }
        if ($this->checkout !== null && $this->checkout->donationProviders() !== []) {
            $buttons[] = [['text' => $this->ui($user, 'donate_web'), 'url' => $this->checkout->link('donate', ['lang' => $this->language($user), 'amount' => $amount])]];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'donate')];
        $text = $this->adminUi($user, 'donations_pick_ps', ['amount' => $amountLabel]);
        $this->send($user, $text, $buttons);
    }

    private function donateWithPaymentSystemPair(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,6})$/D', $argument, $m)) {
            $this->donateMenu($user);

            return;
        }
        $this->donateWithPaymentSystem($user, (int) $m[1], (int) $m[2]);
    }

    private function donateWithPaymentSystem(int $user, int $psId, int $amount = 0): void
    {
        if (! $this->donationsEnabled()) {
            $this->allowProjects ? $this->menu($user) : $this->learnerAccount($user);

            return;
        }
        $enabledIds = $this->donationPaymentSystemIds();
        if (! in_array($psId, $enabledIds, true)) {
            $this->donateMenu($user);

            return;
        }
        $ps = $this->row(
            'SELECT id, provider, title, default_currency, details FROM {{read:payment_systems}} WHERE id = ?',
            [$psId],
        );
        if (! $ps) {
            $this->donateMenu($user);

            return;
        }
        $details = trim((string) ($ps['details'] ?? ''));
        $cur = trim((string) ($ps['default_currency'] ?? ''));
        $text = "💳 {$ps['title']}".($cur !== '' ? " ({$cur})" : '');
        if ($amount > 0) {
            $text .= "\n".$this->adminUi($user, 'donations_selected_amount', [
                'amount' => $this->formatDonationAmount($amount, $this->donationCurrency()),
            ]);
        }
        if ($details !== '') {
            $text .= "\n\n{$details}";
        } else {
            $text .= "\n\n".$this->adminUi($user, 'donations_ps_no_details');
        }
        $backAction = $amount > 0 ? "donate_amount:{$amount}" : 'donate';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_back'), $backAction)],
        ]);
    }

    private function beginCustomStarsDonate(int $user): void
    {
        if (! $this->donationsEnabled()) {
            $this->donateMenu($user);

            return;
        }
        $this->saveSubscriberState($user, ['type' => 'buyer_donate']);
        $this->send($user, $this->adminUi($user, 'donations_custom_prompt', ['currency' => $this->donationCurrency()]), [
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
        $amount = filter_var(trim($text), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1_000_000]]);
        if ($amount === false) {
            $this->send($user, $this->adminUi($user, 'donations_custom_invalid'), [
                [$this->button($this->ui($user, 'cancel'), 'donate')],
            ]);

            return true;
        }
        $this->clearSubscriberState($user);
        $this->donateSelectPaymentSystem($user, (int) $amount);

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
