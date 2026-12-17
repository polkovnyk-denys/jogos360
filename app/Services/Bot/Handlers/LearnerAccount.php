<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Notifications\ServiceNotifications;
use DateTimeZone;

trait LearnerAccount
{
    private const LEARNER_TIMEZONES = [
        'UTC',
        'Europe/Kyiv',
        'Europe/Moscow',
        'Europe/Warsaw',
        'Europe/London',
        'Asia/Almaty',
        'Asia/Tashkent',
        'Asia/Dubai',
        'America/New_York',
    ];

    private function learnerTimezone(int $user): DateTimeZone
    {
        $tz = (string) ($this->row('SELECT timezone FROM {{read:subscribers}} WHERE user_id = ?', [$user])['timezone'] ?? '');
        if ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return new DateTimeZone($tz);
        }

        return $this->storeTimezone();
    }

    private function learnerKeyboard(int $user): array
    {
        return [
            'keyboard' => [
                [['text' => $this->ui($user, 'kb_plans')], ['text' => $this->ui($user, 'kb_subscriptions')]],
                [['text' => $this->ui($user, 'kb_account')], ['text' => $this->ui($user, 'kb_support')]],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    private function sendLearnerKeyboard(int $user, ?string $text = null): void
    {
        if ($this->control !== null || ($this->allowProjects && ! $this->hasPublishedCourses())) {
            return;
        }
        $payload = [
            'chat_id' => $user,
            'text' => $text ?? $this->ui($user, 'menu_hint'),
            'reply_markup' => $this->learnerKeyboard($user),
        ];
        if ($this->protectContentEnabled()) {
            $payload['protect_content'] = true;
        }
        ($this->api)('sendMessage', $payload);
        if ($this->vanishingUser === $user) {
            $this->vanishingAfterUserMessage = true;
        }
    }

    private function matchLearnerReplyButton(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $normalized = str_replace("\u{FE0F}", '', trim($text));
        $matched = null;
        foreach (['kb_plans' => 'plans', 'kb_subscriptions' => 'subs', 'kb_account' => 'account', 'kb_support' => 'support'] as $key => $action) {
            foreach (array_keys(BotLocale::NAMES) as $locale) {
                $candidate = str_replace("\u{FE0F}", '', BotLocale::text($locale, $key));
                if ($normalized === $candidate) {
                    $matched = $action;
                    break 2;
                }
            }
        }
        if ($matched === null) {
            return false;
        }

        $this->query('DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ?', [$user]);
        $this->clearSubscriberState($user);

        if ($this->allowProjects && ! $this->hasPublishedCourses() && $this->sellerOnboarding !== null) {
            ($this->sellerOnboarding)($user, $this->language($user));

            return true;
        }

        match ($matched) {
            'plans' => $this->catalog($user, false, 0),
            'subs' => $this->mySubscriptions($user, 0),
            'account' => $this->learnerAccount($user),
            'support' => $this->support($user),
        };

        return true;
    }

    private function mySubscriptions(int $user, int $page): void
    {
        $offset = $page * BotConfig::PAGE;
        $limit = BotConfig::PAGE + 1;
        $now = time();
        $active = $this->query(
            'SELECT c.id, c.title, c.chat_id, c.chat_type, a.expires_at
             FROM {{read:active_access:a}}
             JOIN {{read:courses:c}} ON c.id = a.course_id
             LEFT JOIN {{read:enrollments:e}} ON e.user_id = a.user_id AND e.course_id = c.id
             WHERE a.user_id = ?
               AND (
                   NOT EXISTS (SELECT 1 FROM {{read:lessons:l}} WHERE l.course_id = c.id)
                   OR (
                       e.started_at IS NOT NULL
                       AND EXISTS (SELECT 1 FROM {{read:lessons:l}} WHERE l.course_id = c.id AND (e.started_at + l.delay_days * ?) <= ?)
                   )
               )
             ORDER BY c.id DESC LIMIT ? OFFSET ?',
            [$user, BotConfig::DAY, $now, $limit, $offset],
        )->fetchAll();

        if ($active === [] && $page === 0) {
            $hasAnyAccess = $this->row('SELECT 1 FROM {{read:active_access}} WHERE user_id = ? LIMIT 1', [$user]) !== null;
            $text = $hasAnyAccess
                ? $this->ui($user, 'subscriptions_title')."\n\n".$this->ui($user, 'my_resources_empty')
                : $this->ui($user, 'subscriptions_title')."\n\n"
                    .$this->ui($user, 'no_active_subscription')."\n\n"
                    .$this->ui($user, 'go_to_plans');
            $this->send($user, $text, [
                [$this->button($this->ui($user, 'plans_button'), 'catalog:0')],
            ]);

            return;
        }

        $groups = [];
        $buttons = [];
        foreach (array_slice($active, 0, BotConfig::PAGE) as $item) {
            $date = $item['expires_at'] !== null ? $this->date((int) $item['expires_at'], $user) : null;
            $expiryKey = $date !== null ? 'exp:'.$date : 'unlimited';
            $groups[$expiryKey] ??= [
                'header' => $date !== null ? $this->ui($user, 'access_until').$date : $this->ui($user, 'access_unlimited'),
                'items' => [],
            ];
            $label = $this->resourceButtonLabel($item, false, false);
            $groups[$expiryKey]['items'][] = "• {$label}";
            $buttons[] = [$this->button($label, "course:{$item['id']}")];
        }

        $lines = [$this->ui($user, 'subscriptions_title')];
        if (count($groups) === 1) {
            $onlyGroup = reset($groups);
            $lines = [...$lines, '', $this->ui($user, 'product_resources_header'), ...$onlyGroup['items'], '', $onlyGroup['header']];
        } else {
            foreach ($groups as $group) {
                $lines = [...$lines, '', $group['header'], ...$group['items']];
            }
        }
        $buttons[] = [$this->button($this->ui($user, 'plans_button'), 'catalog:0')];

        $this->send($user, implode("\n", $lines), $this->pages(
            $user, $buttons, 'my_subs:', $page, count($active) === $limit,
            $this->allowProjects ? [$this->button($this->ui($user, 'home'), 'menu')] : [],
        ));
    }

    private function learnerAccount(int $user): void
    {
        $sub = $this->row('SELECT lang, timezone, email FROM {{read:subscribers}} WHERE user_id = ?', [$user]) ?? [];
        $locale = $this->language($user);
        $langName = BotLocale::NAMES[$locale];
        $tz = $this->learnerTimezone($user)->getName();
        $email = ($sub['email'] ?? '') !== '' ? $sub['email'] : $this->ui($user, 'account_email_missing');
        $muted = $this->row('SELECT user_id FROM {{read:muted_users}} WHERE user_id = ?', [$user]) !== null;
        $notifState = $this->ui($user, $muted ? 'account_notifications_off' : 'account_notifications_on');

        $text = $this->ui($user, 'account_title')."\n\n"
            ."— Telegram ID: {$user}\n"
            .'— '.$this->ui($user, 'account_lang').": {$langName}\n"
            .'— '.$this->ui($user, 'account_tz').": {$tz}\n"
            .'— '.$this->ui($user, 'account_email').": {$email}\n"
            .'— '.$this->ui($user, 'account_notifications').": {$notifState}\n\n"
            .$this->ui($user, 'account_manage');

        $buttons = [
            [$this->button($this->ui($user, 'btn_language'), 'language'), $this->button($this->ui($user, 'btn_timezone'), 'my_tz')],
            [$this->button($this->ui($user, 'btn_email'), 'my_email'), $this->button($this->ui($user, 'notifications'), 'notifications')],
        ];
        if ($this->donationsEnabled()) {
            $buttons[] = [$this->button($this->ui($user, 'donate_button'), 'donate')];
        }
        $this->send($user, $text, $buttons);
    }

    private function learnerTimezoneMenu(int $user): void
    {
        $current = $this->learnerTimezone($user)->getName();
        $rows = [];
        foreach (array_chunk(self::LEARNER_TIMEZONES, 2) as $pair) {
            $rows[] = array_map(
                fn (string $tz): array => $this->button(($tz === $current ? '● ' : '').$tz, "my_tz_set:{$tz}"),
                $pair,
            );
        }
        $rows[] = [$this->button($this->ui($user, 'tz_manual'), 'my_tz_input')];
        $rows[] = [$this->button($this->ui($user, 'back'), 'my_account')];
        $this->send($user, $this->ui($user, 'tz_choose')." {$current}", $rows);
    }

    private function setLearnerTimezone(int $user, string $tz): void
    {
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return;
        }
        $this->ensureLearnerSubscriber($user);
        $this->query('UPDATE bot_subscribers SET timezone = ? WHERE {{store}} = store_id AND user_id = ?', [$tz, $user]);
        $this->learnerAccount($user);
    }

    private function beginLearnerTimezoneInput(int $user): void
    {
        $this->saveSubscriberState($user, ['type' => 'buyer_tz']);
        $this->send($user, $this->ui($user, 'tz_prompt'), [
            [$this->button($this->ui($user, 'cancel'), 'my_tz')],
        ]);
    }

    private function beginLearnerEmailInput(int $user): void
    {
        $this->saveSubscriberState($user, ['type' => 'buyer_email']);
        $this->send($user, $this->ui($user, 'email_prompt'), [
            [$this->button($this->ui($user, 'cancel'), 'my_account')],
        ]);
    }

    private function ensureLearnerSubscriber(int $user): void
    {
        $this->query(
            'INSERT OR IGNORE INTO bot_subscribers (store_id, user_id, lang, started_at) VALUES ({{store}}, ?, ?, ?)',
            [$user, $this->language($user), time()],
        );
    }

    private function submitLearnerAccountInput(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $state = $this->subscriberState($user);
        $type = $state['type'] ?? '';
        if ($type === 'buyer_tz') {
            if (! in_array($text, DateTimeZone::listIdentifiers(), true)) {
                $this->send($user, $this->ui($user, 'tz_invalid'), [
                    [$this->button($this->ui($user, 'cancel'), 'my_tz')],
                ]);

                return true;
            }
            $this->clearSubscriberState($user);
            $this->setLearnerTimezone($user, $text);

            return true;
        }
        if ($type === 'buyer_email') {
            if ($text === '-') {
                $this->clearSubscriberState($user);
                $this->ensureLearnerSubscriber($user);
                $this->query('UPDATE bot_subscribers SET email = NULL WHERE {{store}} = store_id AND user_id = ?', [$user]);
                $this->learnerAccount($user);

                return true;
            }
            $email = ServiceNotifications::email($text);
            if ($email === null) {
                $this->send($user, $this->ui($user, 'email_invalid'), [
                    [$this->button($this->ui($user, 'cancel'), 'my_account')],
                ]);

                return true;
            }
            $this->clearSubscriberState($user);
            $this->ensureLearnerSubscriber($user);
            $this->query('UPDATE bot_subscribers SET email = ? WHERE {{store}} = store_id AND user_id = ?', [$email, $user]);
            $this->learnerAccount($user);

            return true;
        }

        return false;
    }
}
