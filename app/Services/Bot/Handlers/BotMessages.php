<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;

trait BotMessages
{
    private const BOT_MESSAGE_SLOTS = [
        'home_intro' => 'Приветствие',
        'tariff_plans' => 'Тарифные планы',
        'course_catalog' => 'Выбор продукта',
        'stars_offer' => 'Комментарий к платежу',
        'order_email' => 'Почта',
        'payment_received' => 'После совершения платежа',
        'support_intro' => 'Поддержка',
        'referral_intro' => 'Реферальная программа',
        'subscription_required' => 'Обязательная подписка',
        'sales_unavailable' => 'Закрытие продаж',
        'user_agreement' => 'Пользовательское соглашение',
        'privacy_policy' => 'Политика конфиденциальности',
        'public_offer' => 'Публичная оферта',
        'subscription_offer' => 'Публичная оферта о подписке',
        'notify_before_3d' => 'Напоминание за 3 дня',
        'notify_before_1d' => 'Напоминание за 1 день',
        'notify_on_expiry' => 'Окончание подписки',
        'notify_recovery' => 'Возврат после окончания',
    ];

    private const PLAN_GATED_SLOTS = [
        'notify_before_3d' => 'push_notifications',
        'notify_before_1d' => 'push_notifications',
        'notify_on_expiry' => 'push_notifications',
        'notify_recovery' => 'push_notifications',
    ];

    private const LEGAL_SLOTS = [
        'user_agreement',
        'privacy_policy',
        'public_offer',
        'subscription_offer',
    ];

    private const MANDATORY_SLOTS = [
        'tariff_plans',
    ];

    private const TARIFF_PLANS_MAX_DELAY = 525600;

    private function sellingLocale(): string
    {
        return BotLocale::resolve($this->setting('default_language', BotLocale::DEFAULT));
    }

    private function botMessageSlot(string $locale, string $slot): ?array
    {
        $row = $this->row('SELECT * FROM {{read:bot_messages}} WHERE locale = ? AND slot = ?', [$locale, $slot]);
        if ($row) {
            return $row;
        }
        $legacy = $this->setting("custom_msg_{$locale}_{$slot}");
        if ($legacy !== '') {
            return [
                'locale' => $locale,
                'slot' => $slot,
                'body' => $legacy,
                'media_kind' => null,
                'file_id' => null,
                'url' => null,
            ];
        }

        return null;
    }

    private function replacePlaceholders(string $text, array $replace): string
    {
        if ($replace === []) {
            return $text;
        }
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($text, $pairs);
    }

    private function defaultSlotText(string $locale, string $slot): string
    {
        return match ($slot) {
            'order_email' => BotLocale::text($locale, $this->setting('order_email_required') === '1' ? 'order_email_required' : 'order_email'),
            'home_intro' => $this->allowProjects
                ? BotLocale::text($locale, 'home_intro')
                : BotLocale::text($locale, 'project_home_intro'),
            'user_agreement', 'privacy_policy', 'public_offer', 'subscription_offer' => BotLocale::text($locale, 'legal_'.$slot),
            'notify_before_3d' => BotLocale::adminText($locale, 'notify_tpl_3d_body'),
            'notify_before_1d' => BotLocale::adminText($locale, 'notify_tpl_1d_body'),
            'notify_on_expiry' => BotLocale::adminText($locale, 'notify_tpl_end_body'),
            'notify_recovery' => BotLocale::adminText($locale, 'notify_tpl_recovery_body'),
            default => BotLocale::text($locale, $slot),
        };
    }

    private function canDisableSlot(string $slot): bool
    {
        return isset(self::BOT_MESSAGE_SLOTS[$slot]) && ! in_array($slot, self::MANDATORY_SLOTS, true);
    }

    private function isSlotEnabled(string $slot): bool
    {
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot])) {
            return false;
        }
        if (! $this->canDisableSlot($slot)) {
            return true;
        }

        return $this->setting("slot_disabled_{$slot}") !== '1';
    }

    private function tariffPlansDelayMinutes(): int
    {
        $raw = $this->setting('tariff_plans_delay_minutes');
        if ($raw === '' || ! ctype_digit($raw)) {
            return 0;
        }

        return min((int) $raw, self::TARIFF_PLANS_MAX_DELAY);
    }

    private function setTariffPlansDelayMinutes(int $minutes): void
    {
        if ($minutes <= 0) {
            $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ['tariff_plans_delay_minutes']);

            return;
        }
        $this->setSetting('tariff_plans_delay_minutes', (string) min($minutes, self::TARIFF_PLANS_MAX_DELAY));
    }

    private function formatTariffPlansDelay(int $user, int $minutes): string
    {
        if ($minutes <= 0) {
            return $this->adminUi($user, 'msg_delay_immediate');
        }
        if ($minutes % 1440 === 0) {
            return $this->adminUi($user, 'msg_delay_days', [
                'days' => intdiv($minutes, 1440),
                'min' => $minutes,
            ]);
        }

        return $this->adminUi($user, 'msg_delay_minutes', ['min' => $minutes]);
    }

    private function sendSlot(
        int $user,
        string $slot,
        string $defaultText,
        array $buttons = [],
        bool $protected = false,
        array $replace = [],
    ): void {
        if (! $this->isSlotEnabled($slot)) {
            return;
        }
        $locale = ($this->control === null || $this->targetBuyerBot) ? $this->language($user) : $this->sellingLocale();
        $custom = $this->botMessageSlot($locale, $slot);
        $text = ($custom['body'] ?? '') !== '' ? $this->replacePlaceholders($custom['body'], $replace) : $defaultText;
        if (($custom['url'] ?? '') !== '') {
            array_unshift($buttons, [['text' => $this->ui($user, 'open_link'), 'url' => $custom['url']]]);
        }
        if (($custom['media_kind'] ?? '') !== '' && ($custom['file_id'] ?? '') !== '') {
            $this->sendMaterial($user, $custom['media_kind'], $custom['file_id'], $text, $buttons, $protected);

            return;
        }
        $this->send($user, $text, $buttons, $protected, boldHeading: ($custom['body'] ?? '') === '');
    }

    private function configuredLegalSlots(string $locale): array
    {
        $configured = [];
        foreach (self::LEGAL_SLOTS as $slot) {
            if (! $this->isSlotEnabled($slot)) {
                continue;
            }
            $row = $this->botMessageSlot($locale, $slot);
            if ($row && (($row['body'] ?? '') !== '' || ($row['media_kind'] ?? '') !== '' || ($row['url'] ?? '') !== '')) {
                $configured[$slot] = $row;
            }
        }

        return $configured;
    }

    private function legalDocumentButtons(int $user): array
    {
        $locale = ($this->control === null || $this->targetBuyerBot) ? $this->language($user) : $this->sellingLocale();
        $termsUrl = $this->setting('terms', $this->terms);
        $legal = $this->configuredLegalSlots($locale);
        $buttons = [];
        if ($termsUrl !== '' && ! isset($legal['public_offer'])) {
            $buttons[] = [['text' => $this->ui($user, 'read_terms'), 'url' => $termsUrl]];
        }
        foreach ($legal as $slot => $row) {
            $label = self::BOT_MESSAGE_SLOTS[$slot];
            if (($row['url'] ?? '') !== '') {
                $buttons[] = [['text' => $label, 'url' => $row['url']]];
            } else {
                $buttons[] = [$this->button($label, "doc:{$slot}")];
            }
        }

        return $buttons;
    }

    private function sendLegalSlot(int $user, string $slot): void
    {
        if (! in_array($slot, self::LEGAL_SLOTS, true) || ! $this->isSlotEnabled($slot)) {
            return;
        }
        $locale = ($this->control === null || $this->targetBuyerBot) ? $this->language($user) : $this->sellingLocale();
        $row = $this->botMessageSlot($locale, $slot) ?? $this->botMessageSlot($this->sellingLocale(), $slot);
        if (! $row) {
            $this->send($user, $this->ui($user, 'terms_unpublished'));

            return;
        }
        $buttons = [];
        if (($row['url'] ?? '') !== '') {
            $buttons[] = [['text' => self::BOT_MESSAGE_SLOTS[$slot], 'url' => $row['url']]];
        }
        $text = ($row['body'] ?? '') !== '' ? $row['body'] : self::BOT_MESSAGE_SLOTS[$slot];
        if (($row['media_kind'] ?? '') !== '' && ($row['file_id'] ?? '') !== '' && $this->hasBot()) {
            $this->sendPreviewMaterial($user, $row['media_kind'], $row['file_id'], $text, $buttons);

            return;
        }
        $this->send($user, $text, $buttons);
    }

    private function botMessagesMenu(int $user, string $section): void
    {
        $this->saveSession($user, null);
        if ($section === 'welcome') {
            $buttons = [];
            foreach (BotLocale::NAMES as $locale => $name) {
                $prefix = $this->setting('welcome_'.$locale) !== '' ? '● ' : '';
                $buttons[] = $this->button($prefix.$name, "welcome_setting:welcome_{$locale}");
            }
            $rows = array_chunk($buttons, 2);
            $rows[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_msgs:menu')];
            $this->send($user, $this->adminUi($user, 'msgs_welcome_title'), $rows);

            return;
        }

        if ($section === 'langs') {
            $selling = $this->sellingLocale();
            $buttons = array_map(
                fn (string $code, string $name): array => $this->button(($code === $selling ? '● ' : '').$name, "cb_msgs:lang.{$code}"),
                array_keys(BotLocale::NAMES),
                array_values(BotLocale::NAMES),
            );
            $this->send($user, $this->adminUi($user, 'msgs_langs_title'), [
                ...array_chunk($buttons, 2),
                [$this->button($this->adminUi($user, 'btn_back'), 'cb_msgs:menu')],
            ]);

            return;
        }

        $locale = $this->sellingLocale();
        if (preg_match('/^(?:lang|ui_lang)\.([a-z]{2})$/D', $section, $match) && BotLocale::supports($match[1])) {
            $locale = $match[1];
        }

        $buttons = [];
        foreach (array_keys(self::BOT_MESSAGE_SLOTS) as $slot) {
            $enabled = $this->isSlotEnabled($slot);
            $row = $this->botMessageSlot($locale, $slot);
            $customized = ($row && (($row['body'] ?? '') !== '' || ($row['media_kind'] ?? '') !== '' || ($row['url'] ?? '') !== ''))
                || ($slot === 'tariff_plans' && $this->tariffPlansDelayMinutes() > 0);
            $prefix = ! $enabled ? '⏸ ' : ($customized ? '● ' : '');
            $label = $prefix.$this->adminUi($user, 'slot_'.$slot);
            if (isset(self::PLAN_GATED_SLOTS[$slot])) {
                $label = $this->planLockedLabel($label, self::PLAN_GATED_SLOTS[$slot]);
            }
            $buttons[] = [$this->button($label, "cb_msg_slot:{$slot}.{$locale}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_msgs_lang', ['name' => BotLocale::NAMES[$locale]]), 'cb_msgs:langs')];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_msgs_welcome'), 'cb_msgs:welcome')];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')];

        $this->send($user, $this->adminUi($user, 'msgs_menu_text', [
            'name' => BotLocale::NAMES[$locale],
            'code' => $locale,
        ]), $buttons);
    }

    private function botMessageSlotCard(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! BotLocale::supports($locale)) {
            $this->saveSession($user, null);

            return;
        }
        if (isset(self::PLAN_GATED_SLOTS[$slot]) && ! $this->requirePlanFeature($user, self::PLAN_GATED_SLOTS[$slot], "cb_msgs:lang.{$locale}")) {
            $this->saveSession($user, null);

            return;
        }
        $this->saveSession($user, ['type' => 'custom_msg', 'slot' => $slot, 'locale' => $locale]);
        $enabled = $this->isSlotEnabled($slot);
        $row = $this->botMessageSlot($locale, $slot);
        $mediaKind = $row['media_kind'] ?? '';
        $media = $mediaKind !== ''
            ? $this->adminUi($user, in_array($mediaKind, ['photo', 'video', 'animation', 'document', 'audio', 'voice', 'video_note'], true) ? 'media_'.$mediaKind : 'media_document')
            : $this->adminUi($user, 'media_none');
        $hasText = ($row['body'] ?? '') !== '';
        $hasUrl = ($row['url'] ?? '') !== '';
        $required = $slot === 'order_email' && $this->setting('order_email_required') === '1';
        $msgStatus = $this->adminUi($user, $hasText ? 'msg_status_custom' : 'msg_status_default');
        if ($slot === 'order_email') {
            $msgStatus .= $this->adminUi($user, $required ? 'msg_card_required_yes' : 'msg_card_required_no');
        }
        $currentText = ($row['body'] ?? '') !== '' ? (string) $row['body'] : $this->defaultSlotText($locale, $slot);
        $text = $this->adminUi($user, 'msg_card', [
            'slot' => $this->adminUi($user, 'slot_'.$slot),
            'name' => BotLocale::NAMES[$locale],
            'code' => $locale,
            'state' => $this->adminUi($user, $enabled ? 'msg_state_on' : 'msg_state_off'),
            'media' => $media,
            'status' => $msgStatus,
            'body' => mb_strimwidth($currentText, 0, 1200, '…'),
        ]);
        if ($hasUrl) {
            $text .= $this->adminUi($user, 'msg_card_link', ['url' => $row['url']]);
        }
        $delayLabel = $slot === 'tariff_plans'
            ? $this->formatTariffPlansDelay($user, $this->tariffPlansDelayMinutes())
            : '';
        if ($slot === 'tariff_plans') {
            $text .= $this->adminUi($user, 'msg_card_delay', ['delay' => $delayLabel]);
        }

        $buttons = [
            [$this->button($this->adminUi($user, 'btn_msg_edit'), "cb_msg_edit:{$slot}.{$locale}"), $this->button($this->adminUi($user, 'btn_msg_reset'), "cb_msg_reset:{$slot}.{$locale}")],
        ];
        $preview = $this->button($this->adminUi($user, 'btn_msg_preview'), "cb_msg_preview:{$slot}.{$locale}");
        $hasMedia = ($row['media_kind'] ?? '') !== '';
        if ($slot === 'order_email' && $enabled) {
            if ($hasMedia) {
                $buttons[] = [$this->button($this->adminUi($user, 'btn_msg_del_media'), "cb_msg_del_media:{$slot}.{$locale}")];
            }
            $buttons[] = [$preview, $this->button($this->adminUi($user, $required ? 'btn_msg_required' : 'btn_msg_optional'), "cb_msg_required:{$locale}")];
        } elseif ($hasMedia) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_msg_del_media'), "cb_msg_del_media:{$slot}.{$locale}"), $preview];
        } else {
            $buttons[] = [$preview];
        }
        if ($slot === 'tariff_plans') {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_msg_delay', ['delay' => $delayLabel]), "cb_msg_delay:{$slot}.{$locale}")];
        }
        if ($this->canDisableSlot($slot)) {
            $buttons[] = [$this->button($this->adminUi($user, $enabled ? 'btn_disable' : 'btn_enable'), "cb_msg_toggle:{$slot}.{$locale}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), "cb_msgs:lang.{$locale}")];
        $this->send($user, $text, $buttons);
    }

    private function beginCustomMessage(int $user, string $argument): void
    {
        if (! preg_match('/^([a-z_]+)\.([a-z]{2})$/D', $argument, $match)
            || ! isset(self::BOT_MESSAGE_SLOTS[$match[1]]) || ! BotLocale::supports($match[2])) {
            return;
        }
        $slot = $match[1];
        $locale = $match[2];
        $this->saveSession($user, ['type' => 'custom_msg', 'slot' => $slot, 'locale' => $locale]);
        $hint = $this->adminUi($user, in_array($slot, self::LEGAL_SLOTS, true) ? 'msg_edit_hint_legal' : 'msg_edit_hint_media');
        $this->send($user, $this->adminUi($user, 'slot_'.$slot).' · '.BotLocale::NAMES[$locale]."\n\n{$hint}", [
            [$this->button($this->adminUi($user, 'btn_cancel'), "cb_msg_slot:{$slot}.{$locale}")],
        ]);
    }

    private function saveCustomMessage(int $user, array $session, array $message, ?array $content = null): void
    {
        $slot = $session['slot'];
        $locale = $session['locale'];
        $text = trim($message['text'] ?? '');
        $existing = $this->botMessageSlot($locale, $slot) ?? ['body' => null, 'media_kind' => null, 'file_id' => null, 'url' => null];

        if ($text !== '' && ! isset($message['photo']) && ! isset($message['video']) && ! isset($message['document'])
            && ! isset($message['animation']) && ! isset($message['audio']) && ! isset($message['voice']) && ! isset($message['video_note'])) {
            if ($text === '-') {
                $this->upsertBotMessage($locale, $slot, null, $existing['media_kind'], $existing['file_id'], null);
                $this->botMessageSlotCard($user, "{$slot}.{$locale}");

                return;
            }
            if (mb_strlen($text) > 4000) {
                $this->send($user, $this->adminUi($user, 'msg_too_long'));

                return;
            }
            $lines = preg_split('/\R/u', $text, 2);
            $firstLine = trim($lines[0] ?? '');
            if (BotConfig::https($firstLine)) {
                $body = trim($lines[1] ?? '');
                $this->upsertBotMessage($locale, $slot, $body !== '' ? $body : null, $existing['media_kind'], $existing['file_id'], $firstLine);
            } else {
                $this->upsertBotMessage($locale, $slot, $text, $existing['media_kind'], $existing['file_id'], null);
            }
            $this->botMessageSlotCard($user, "{$slot}.{$locale}");

            return;
        }

        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, $this->adminUi($user, 'msg_invalid'));

            return;
        }
        [$kind, $fileId, $caption] = $content;
        $caption = trim((string) $caption);
        $body = $caption !== '' ? mb_substr($caption, 0, 1024) : $existing['body'];
        $this->upsertBotMessage($locale, $slot, $body, $kind, $fileId, $existing['url']);
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function upsertBotMessage(string $locale, string $slot, ?string $body, ?string $mediaKind, ?string $fileId, ?string $url): void
    {
        $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["custom_msg_{$locale}_{$slot}"]);
        if ($body === null && $mediaKind === null && $fileId === null && $url === null) {
            $this->query('DELETE FROM bot_bot_messages WHERE {{store}} = store_id AND locale = ? AND slot = ?', [$locale, $slot]);

            return;
        }
        $this->query(
            'INSERT INTO bot_bot_messages (store_id, locale, slot, body, media_kind, file_id, url)
             VALUES ({{store}}, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(store_id, locale, slot) DO UPDATE SET body = excluded.body, media_kind = excluded.media_kind, file_id = excluded.file_id, url = excluded.url',
            [$locale, $slot, $body, $mediaKind, $fileId, $url],
        );
    }

    private function toggleOrderEmailRequired(int $user, string $locale): void
    {
        if (! BotLocale::supports($locale) || ! $this->isSlotEnabled('order_email')) {
            return;
        }
        $this->setSetting('order_email_required', $this->setting('order_email_required') === '1' ? '0' : '1');
        $this->botMessageSlotCard($user, "order_email.{$locale}");
    }

    private function toggleBotMessageSlot(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! BotLocale::supports($locale)) {
            return;
        }
        if (! $this->canDisableSlot($slot)) {
            $this->botMessageSlotCard($user, "{$slot}.{$locale}");

            return;
        }
        $key = "slot_disabled_{$slot}";
        if ($this->setting($key) === '1') {
            $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', [$key]);
        } else {
            $this->setSetting($key, '1');
        }
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function beginTariffPlansDelay(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if ($slot !== 'tariff_plans' || ! BotLocale::supports($locale)) {
            return;
        }
        $this->saveSession($user, ['type' => 'custom_msg_delay', 'slot' => $slot, 'locale' => $locale]);
        $current = $this->formatTariffPlansDelay($user, $this->tariffPlansDelayMinutes());
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_delay_preset_0'), "cb_msg_delay_set:{$slot}.{$locale}.0")],
            [
                $this->button($this->adminUi($user, 'btn_delay_preset_1d'), "cb_msg_delay_set:{$slot}.{$locale}.1440"),
                $this->button($this->adminUi($user, 'btn_delay_preset_3d'), "cb_msg_delay_set:{$slot}.{$locale}.4320"),
            ],
            [$this->button($this->adminUi($user, 'btn_delay_preset_7d'), "cb_msg_delay_set:{$slot}.{$locale}.10080")],
            [$this->button($this->adminUi($user, 'btn_cancel'), "cb_msg_slot:{$slot}.{$locale}")],
        ];
        $this->send($user, $this->adminUi($user, 'msg_delay_prompt', ['delay' => $current]), $buttons);
    }

    private function selectTariffPlansDelay(int $user, string $argument): void
    {
        if (! preg_match('/^([a-z_]+)\.([a-z]{2})\.([0-9]{1,6})$/D', $argument, $match)
            || $match[1] !== 'tariff_plans' || ! BotLocale::supports($match[2])) {
            return;
        }
        $minutes = (int) $match[3];
        if ($minutes > self::TARIFF_PLANS_MAX_DELAY) {
            return;
        }
        $this->setTariffPlansDelayMinutes($minutes);
        $this->botMessageSlotCard($user, "{$match[1]}.{$match[2]}");
    }

    private function saveTariffPlansDelayInput(int $user, array $session, string $text): void
    {
        $slot = $session['slot'] ?? 'tariff_plans';
        $locale = $session['locale'] ?? $this->sellingLocale();
        if (! preg_match('/^[0-9]{1,6}$/D', $text) || (int) $text > self::TARIFF_PLANS_MAX_DELAY) {
            $this->send($user, $this->adminUi($user, 'msg_delay_invalid'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), "cb_msg_slot:{$slot}.{$locale}")],
            ]);

            return;
        }
        $this->setTariffPlansDelayMinutes((int) $text);
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function resetBotMessage(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! BotLocale::supports($locale)) {
            return;
        }
        $this->upsertBotMessage($locale, $slot, null, null, null, null);
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function deleteBotMessageMedia(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! BotLocale::supports($locale)) {
            return;
        }
        $existing = $this->botMessageSlot($locale, $slot);
        if ($existing) {
            $this->upsertBotMessage($locale, $slot, $existing['body'], null, null, $existing['url']);
        }
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function previewBotMessage(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! BotLocale::supports($locale)) {
            return;
        }
        $row = $this->botMessageSlot($locale, $slot);
        $text = ($row['body'] ?? '') !== '' ? $row['body'] : $this->defaultSlotText($locale, $slot);
        $buttons = [];
        if (($row['url'] ?? '') !== '') {
            $buttons[] = [['text' => BotLocale::text($locale, 'open_link'), 'url' => $row['url']]];
        }
        if ($slot === 'order_email') {
            $back = "cb_msg_slot:order_email.{$locale}";
            if ($this->setting('order_email_required') !== '1') {
                $buttons[] = [$this->button(BotLocale::text($locale, 'skip_email'), $back)];
            }
            $buttons[] = [$this->button(BotLocale::text($locale, 'back'), $back)];
        }
        if (($row['media_kind'] ?? '') !== '' && ($row['file_id'] ?? '') !== '' && $this->hasBot()) {
            $this->sendPreviewMaterial($user, $row['media_kind'], $row['file_id'], $text, $buttons);

            return;
        }
        $this->send($user, $text, $buttons);
    }
}
