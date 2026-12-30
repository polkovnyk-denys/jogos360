<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramError;
use DateTimeImmutable;

trait CustomerCourses
{
    private function setting(string $name, string $fallback = ''): string
    {
        return $this->row('SELECT value FROM {{read:bot_settings}} WHERE name = ?', [$name])['value'] ?? $fallback;
    }

    private function language(int $user): string
    {
        return BotLocale::resolve($this->row('SELECT lang FROM {{read:subscribers}} WHERE user_id = ?', [$user])['lang']
            ?? $this->setting('default_language', BotLocale::DEFAULT));
    }

    private function ui(int $user, string $key, array $replace = []): string
    {
        $locale = ($this->control === null || $this->targetBuyerBot) ? $this->language($user) : $this->sellingLocale();
        if ($this->control === null || $this->targetBuyerBot) {
            $custom = $this->botMessageSlot($locale, $key);
            if ($custom && ($custom['body'] ?? '') !== '') {
                return $this->replacePlaceholders($custom['body'], $replace);
            }
        }

        return BotLocale::text($locale, $key, $replace);
    }

    private function subscriberState(int $user): ?array
    {
        $raw = $this->setting("buyer_state_{$user}");
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function saveSubscriberState(int $user, array $state): void
    {
        $this->setSetting("buyer_state_{$user}", json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function clearSubscriberState(int $user): void
    {
        $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["buyer_state_{$user}"]);
    }

    private function syncSubscriberProfile(int $user): void
    {
        if ($this->control !== null || $this->actorProfile === null) {
            return;
        }
        $this->query(
            'UPDATE bot_subscribers SET username = COALESCE(?, username), first_name = COALESCE(?, first_name)
             WHERE {{store}} = store_id AND user_id = ?',
            [$this->actorProfile['username'], $this->actorProfile['first_name'], $user],
        );
    }

    private function languageButtons(string $action): array
    {
        $buttons = [];
        foreach (BotLocale::NAMES as $locale => $label) {
            $buttons[] = $this->button($label, $action.$locale);
        }

        return array_chunk($buttons, 2);
    }

    private function languageMenu(int $user): void
    {
        $buttons = $this->languageButtons('set_language:');
        if (! $this->allowProjects && $this->row('SELECT 1 FROM {{read:subscribers}} WHERE user_id = ? AND started_at IS NOT NULL', [$user])) {
            $buttons[] = [$this->button($this->ui($user, 'back'), 'my_account')];
        }
        $this->send($user, $this->ui($user, 'choose_language'), $buttons);
    }

    private function chooseLanguage(int $user, string $language): void
    {
        if (! BotLocale::supports($language)) {
            return;
        }
        $previous = $this->row('SELECT * FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
        $this->query(
            'INSERT INTO bot_subscribers (store_id, user_id, lang) VALUES ({{store}}, ?, ?)
             ON CONFLICT(store_id, user_id) DO UPDATE SET lang = excluded.lang',
            [$user, $language],
        );
        $this->syncSubscriberProfile($user);
        if (! ($previous['started_at'] ?? null)) {
            $this->start($user, $previous['pending_start'] ?? '');

            return;
        }
        if ($this->allowProjects && ! $this->hasPublishedCourses() && $this->sellerOnboarding !== null) {
            ($this->sellerOnboarding)($user, $language);

            return;
        }
        $this->sendLearnerKeyboard($user);
        if (! $this->allowProjects) {
            $this->learnerAccount($user);

            return;
        }
        $this->menu($user);
    }

    private function start(int $user, string $argument): void
    {
        $this->saveSession($user, null);
        $subscriber = $this->row('SELECT * FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
        if (! ($subscriber['lang'] ?? null) && $this->setting('ask_language', '1') === '1') {
            $this->query(
                'INSERT INTO bot_subscribers (store_id, user_id, pending_start) VALUES ({{store}}, ?, ?)
                 ON CONFLICT(store_id, user_id) DO UPDATE SET pending_start = excluded.pending_start',
                [$user, $argument],
            );
            $this->syncSubscriberProfile($user);
            $this->languageMenu($user);

            return;
        }

        $isNew = ! ($subscriber['started_at'] ?? null);
        $skipSellerStart = $argument === '' && $this->allowProjects && ! $this->hasPublishedCourses() && $this->sellerOnboarding !== null;
        $this->transaction(function () use ($user, $isNew, $argument, $skipSellerStart): void {
            $now = time();
            if ($isNew) {
                $this->query(
                    'INSERT INTO bot_subscribers (store_id, user_id, lang, started_at) VALUES ({{store}}, ?, ?, ?)
                     ON CONFLICT(store_id, user_id) DO UPDATE SET started_at = excluded.started_at, lang = excluded.lang, pending_start = NULL',
                    [$user, $this->language($user), $now],
                );
            }
            if (! $skipSellerStart && ! str_starts_with($argument, 'preview_')) {
                $this->enqueue('start', "start:{$user}:".bin2hex(random_bytes(4)), $user, 0, $now);
            }
        });
        if ($isNew) {
            $customWelcome = $this->setting('welcome_'.$this->language($user));
            if ($customWelcome !== '' && $argument !== '') {
                if ($this->shouldVanishFor($user)) {
                    $this->clearBuyerScreen($user);
                }
                $this->withVanishingAnchor(fn () => $this->send($user, $this->appendBotAttribution($user, $customWelcome), protected: true, boldHeading: false));
            }
        }
        $this->syncSubscriberProfile($user);

        if (preg_match('/^utm_([A-Za-z0-9_-]{1,32})$/D', $argument, $utm)) {
            $targetCourse = $this->recordUtmVisit($user, $utm[1], $isNew);
            $argument = $targetCourse ? "course_{$targetCourse}" : '';
        }

        if ($this->control === null && ! in_array($user, $this->admins, true)
            && ! str_starts_with($argument, 'claim_') && ! str_starts_with($argument, 'gift_') && ! str_starts_with($argument, 'doc_')) {
            $missing = $this->missingRequiredChats($user);
            if ($missing !== []) {
                $this->query(
                    'UPDATE bot_subscribers SET pending_start = ? WHERE {{store}} = store_id AND user_id = ?',
                    [$argument !== '' ? $argument : null, $user],
                );
                $this->sendSubscriptionGate($user, $missing, false);

                return;
            }
        }

        $this->routeStartTarget($user, $argument);
    }

    private function hasPublishedCourses(): bool
    {
        return $this->row('SELECT 1 FROM {{read:courses}} WHERE published = 1 LIMIT 1') !== null
            || $this->row('SELECT 1 FROM {{read:products}} WHERE published = 1 LIMIT 1') !== null;
    }

    private function appendBotAttribution(int $user, string $text): string
    {
        if ($this->allowProjects) {
            return $text;
        }

        return $text."\n\n".$this->ui($user, 'powered_by_bot', ['bot' => 'jogos360bot']);
    }

    private function routeStartTarget(int $user, string $argument): void
    {
        if ($argument === '' && $this->allowProjects && ! $this->hasPublishedCourses() && $this->sellerOnboarding !== null) {
            ($this->sellerOnboarding)($user, $this->language($user));

            return;
        }
        if ($argument === '') {
            if ($this->shouldVanishFor($user)) {
                $this->clearBuyerScreen($user);
            }
            $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["preview_product_{$user}"]);
            $customWelcome = $this->setting('welcome_'.$this->language($user));
            $welcome = $this->appendBotAttribution($user, $customWelcome !== '' ? $customWelcome : $this->ui($user, 'welcome_default'));
            $this->sendLearnerKeyboard($user, $welcome);
            if (! $this->allowProjects) {
                $this->withVanishingAnchor(fn () => $this->sendCustomProjectIntro($user));
                $delay = $this->tariffPlansDelayMinutes();
                if ($delay > 0) {
                    $this->scheduleTariffPlansDelivery($user, $delay);
                } else {
                    $this->clearScheduledTariffPlans($user);
                    $this->catalog($user, false, 0, checkSubscription: false);
                }

                return;
            }
            $this->menu($user);

            return;
        }
        if ($this->shouldVanishFor($user)) {
            $this->clearBuyerScreen($user);
        }
        $this->sendLearnerKeyboard($user);
        if ($argument === 'donate') {
            $this->donateMenu($user);

            return;
        }
        if (preg_match('/^preview_(prt_[A-Za-z0-9]{12,24})$/D', $argument, $previewProduct)) {
            $this->openProductByPublicId($user, $previewProduct[1], preview: true);

            return;
        }
        $this->query('DELETE FROM bot_bot_settings WHERE {{store}} = store_id AND name = ?', ["preview_product_{$user}"]);
        if (preg_match('/^prt_[A-Za-z0-9]{12,24}$/D', $argument)) {
            $this->openProductByPublicId($user, $argument);

            return;
        }
        if (preg_match('/^course_([1-9][0-9]{0,17})$/D', $argument, $link)) {
            $this->course($user, (int) $link[1]);

            return;
        }
        if (preg_match('/^claim_([A-Za-z0-9_-]{43})$/D', $argument, $claim)) {
            $this->claimExternalOrder($user, $claim[1]);

            return;
        }
        if (preg_match('/^gift_([a-f0-9]{24})$/D', $argument, $gift)) {
            $this->claimGift($user, $gift[1]);

            return;
        }
        if (preg_match('/^form_([1-9][0-9]{0,17})$/D', $argument, $form)) {
            $this->startForm($user, (int) $form[1]);

            return;
        }
        if (preg_match('/^doc_([a-z_]{4,32})$/D', $argument, $doc)) {
            $this->sendLegalSlot($user, $doc[1]);

            return;
        }
        $this->menu($user);
    }

    private function recordUtmVisit(int $user, string $code, bool $isNew): int
    {
        return (int) $this->transaction(function () use ($user, $code, $isNew): int {
            $link = $this->row('SELECT * FROM {{read:utm_links}} WHERE code = ?', [$code]);
            if (! $link) {
                return 0;
            }
            $this->query('UPDATE bot_utm_links SET clicks = clicks + 1 WHERE {{store}} = store_id AND id = ?', [$link['id']]);
            $this->query(
                'INSERT OR IGNORE INTO bot_utm_visits (store_id, utm_id, user_id, is_new, visited_at) VALUES ({{store}}, ?, ?, ?, ?)',
                [$link['id'], $user, $isNew ? 1 : 0, time()],
            );
            $this->query(
                'UPDATE bot_subscribers SET utm_id = COALESCE(utm_id, ?) WHERE {{store}} = store_id AND user_id = ?',
                [$link['id'], $user],
            );

            return (int) $link['course_id'];
        });
    }

    private function missingRequiredChats(int $user): array
    {
        if (! $this->requiredSubscriptionEnabled()) {
            return [];
        }
        $chats = $this->query('SELECT * FROM {{read:required_chats}} ORDER BY chat_id')->fetchAll();
        if ($chats === []) {
            return [];
        }
        $missing = [];
        foreach ($chats as $chat) {
            $apis = [$this->api];
            if ($this->hasCommunityBot() && $this->communityApi() !== $this->api) {
                $isManaged = $this->row('SELECT 1 FROM {{read:managed_chats}} WHERE chat_id = ?', [$chat['chat_id']]) !== null
                    || $this->row('SELECT 1 FROM {{read:courses}} WHERE chat_id = ?', [$chat['chat_id']]) !== null;
                $apis = $isManaged ? [$this->communityApi(), $this->api] : [$this->api, $this->communityApi()];
            }
            $lastError = null;
            foreach ($apis as $api) {
                try {
                    $member = $api('getChatMember', ['chat_id' => $chat['chat_id'], 'user_id' => $user]);
                    $status = $member['status'] ?? '';
                    $active = in_array($status, ['member', 'administrator', 'creator'], true)
                        || ($status === 'restricted' && ! empty($member['is_member']));
                    if (! $active) {
                        $missing[] = $chat;
                    }
                    $lastError = null;
                    break;
                } catch (TelegramError $exception) {
                    if (! in_array($exception->getCode(), [400, 403], true)) {
                        throw $exception;
                    }
                    $lastError = $exception;
                }
            }
            if ($lastError !== null) {
                error_log($lastError->getMessage());
            }
        }

        return $missing;
    }

    private function sendSubscriptionGate(int $user, array $missing, bool $retry): void
    {
        if (! $this->isSlotEnabled('subscription_required')) {
            return;
        }
        $buttons = [];
        foreach ($missing as $chat) {
            $label = $chat['title'] !== '' ? $chat['title'] : $this->ui($user, 'open_channel');
            $buttons[] = [['text' => $label, 'url' => $chat['invite_url']]];
        }
        $buttons[] = [$this->button($this->ui($user, 'check_subscription'), 'check_sub')];
        $key = $retry ? 'subscription_missing' : 'subscription_required';
        if ($retry) {
            $this->send($user, $this->ui($user, $key), $buttons);

            return;
        }
        $this->sendSlot($user, 'subscription_required', $this->ui($user, 'subscription_required'), $buttons);
    }

    private function checkSubscription(int $user): void
    {
        $missing = $this->missingRequiredChats($user);
        if ($missing !== []) {
            $this->sendSubscriptionGate($user, $missing, true);

            return;
        }
        $pending = (string) ($this->row('SELECT pending_start FROM {{read:subscribers}} WHERE user_id = ?', [$user])['pending_start'] ?? '');
        if ($pending !== '') {
            $this->query('UPDATE bot_subscribers SET pending_start = NULL WHERE {{store}} = store_id AND user_id = ?', [$user]);
        }
        $this->routeStartTarget($user, $pending);
    }

    private function myAccessButton(int $user): array
    {
        return $this->allowProjects
            ? $this->button($this->ui($user, 'my_courses'), 'mine:0')
            : $this->button($this->ui($user, 'kb_subscriptions'), 'my_subs:0');
    }

    private function afterProductAccessButtons(int $user): array
    {
        if ($this->allowProjects) {
            return [
                [$this->button($this->ui($user, 'my_courses'), 'mine:0')],
                [$this->button($this->ui($user, 'home'), 'menu')],
            ];
        }

        return [[$this->myAccessButton($user)]];
    }

    private function accountOrHomeButton(int $user): array
    {
        return $this->allowProjects
            ? $this->button($this->ui($user, 'home'), 'menu')
            : $this->button($this->ui($user, 'back'), 'my_account');
    }

    private function sendCustomProjectIntro(int $user): void
    {
        $slot = $this->botMessageSlot($this->language($user), 'home_intro');
        if (! $slot || (($slot['body'] ?? '') === '' && ($slot['media_kind'] ?? '') === '' && ($slot['url'] ?? '') === '')) {
            return;
        }
        $this->sendSlot($user, 'home_intro', $this->ui($user, 'project_home_intro'), [], protected: true);
    }

    private function menu(int $user): void
    {
        if (! $this->allowProjects) {
            $this->catalog($user, false, 0);

            return;
        }
        $buttons = [
            $this->button($this->ui($user, 'catalog'), 'catalog:0'),
            $this->button($this->ui($user, 'my_courses'), 'mine:0'),
            $this->button($this->ui($user, 'notifications'), 'notifications'),
            $this->button($this->ui($user, 'support'), 'support'),
            $this->button($this->ui($user, 'language'), 'language'),
        ];
        if ($this->donationsEnabled()) {
            $buttons[] = $this->button($this->ui($user, 'donate_button'), 'donate');
        }
        if (in_array($user, $this->admins, true)) {
            $this->saveSession($user, null);
            $buttons[] = $this->button($this->adminUi($user, 'kb_admin'), 'platform_admin');
        } elseif ($this->control === null && $this->canHandleTickets($user)) {
            $buttons[] = $this->button($this->ui($user, 'support_inbox'), 'support_inbox:0');
        }
        $this->sendSlot($user, 'home_intro', $this->ui($user, 'home_intro'), array_chunk($buttons, 2), protected: true);
    }

    private function pages(int $user, array $buttons, string $action, int $page, bool $more, array $back, bool $admin = false): array
    {
        $nav = [];
        if ($page > 0) {
            $nav[] = $this->button($admin ? $this->adminUi($user, 'btn_back') : $this->ui($user, 'back'), $action.($page - 1));
        }
        if ($more) {
            $nav[] = $this->button($admin ? $this->adminUi($user, 'btn_next') : $this->ui($user, 'next'), $action.($page + 1));
        }
        if ($nav !== []) {
            $buttons[] = $nav;
        }
        if ($back !== []) {
            $buttons[] = $back;
        }

        return $buttons;
    }

    private function catalog(int $user, bool $mine, int $page, bool $checkSubscription = true): void
    {
        if (! $mine && $checkSubscription && $this->control === null && ! in_array($user, $this->admins, true)) {
            $missing = $this->missingRequiredChats($user);
            if ($missing !== []) {
                $this->sendSubscriptionGate($user, $missing, false);

                return;
            }
        }
        $offset = $page * BotConfig::PAGE;
        $limit = BotConfig::PAGE + 1;
        if ($mine) {
            $now = time();
            $courses = $this->query(
                'SELECT c.*
                 FROM {{read:courses:c}}
                 JOIN {{read:enrollments:e}} ON e.course_id = c.id AND e.user_id = ?
                 WHERE EXISTS (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = e.user_id AND a.course_id = c.id)
                   AND (
                       NOT EXISTS (SELECT 1 FROM {{read:lessons:l}} WHERE l.course_id = c.id)
                       OR EXISTS (SELECT 1 FROM {{read:lessons:l}} WHERE l.course_id = c.id AND (e.started_at + l.delay_days * ?) <= ?)
                   )
                 ORDER BY c.id DESC LIMIT ? OFFSET ?',
                [$user, BotConfig::DAY, $now, $limit, $offset],
            )->fetchAll();
            $buttons = [];
            foreach (array_slice($courses, 0, BotConfig::PAGE) as $course) {
                $buttons[] = [$this->button($this->resourceButtonLabel($course, false, false), "course:{$course['id']}")];
            }
            $title = $this->ui($user, 'my_courses');
            $body = $courses !== []
                ? $this->ui($user, 'my_resources_intro')
                : $this->ui($user, 'my_resources_empty');
            $text = $title."\n\n".$body;
            $paged = $this->pages($user, $buttons, 'mine:', $page, count($courses) === $limit, [$this->button($this->ui($user, 'home'), 'menu')]);
            $this->send($user, $text, $paged);

            return;
        }

        $products = $this->query('SELECT * FROM {{read:products}} WHERE published = 1 ORDER BY id DESC')->fetchAll();
        $courses = $this->query('SELECT * FROM {{read:courses}} WHERE published = 1 ORDER BY id DESC')->fetchAll();
        if ($page === 0 && count($products) === 1 && $courses === []) {
            $this->product($user, (int) $products[0]['id']);

            return;
        }
        $entries = [];
        foreach ($products as $p) {
            $entries[] = ['label' => $p['title'], 'action' => "product:{$p['id']}"];
        }
        foreach ($courses as $course) {
            $label = $course['title'].($course['stars'] > 0 ? " · {$course['stars']} ⭐" : $this->ui($user, 'free_suffix'));
            $entries[] = ['label' => $label, 'action' => "course:{$course['id']}"];
        }
        $slice = array_slice($entries, $offset, $limit);
        $buttons = [];
        foreach (array_slice($slice, 0, BotConfig::PAGE) as $entry) {
            $buttons[] = [$this->button($entry['label'], $entry['action'])];
        }
        $catalogText = $this->ui($user, 'course_catalog');
        $heading = strtok($catalogText, "\n") ?: $catalogText;
        $text = $slice ? $catalogText : $heading."\n\n".$this->ui($user, 'no_courses');
        $paged = $this->pages($user, $buttons, 'catalog:', $page, count($slice) === $limit,
            $this->allowProjects ? [$this->button($this->ui($user, 'home'), 'menu')] : []);
        $this->sendSlot($user, 'course_catalog', $text, $paged);
    }

    private function getCourse(int $id): ?array
    {
        return $this->row('SELECT * FROM {{read:courses}} WHERE id = ?', [$id]);
    }

    private function access(int $user, int $course): ?array
    {
        return $this->row(
            'SELECT e.started_at, a.expires_at FROM {{read:enrollments:e}} JOIN {{read:active_access:a}} USING (user_id, course_id)
             WHERE e.user_id = ? AND e.course_id = ?',
            [$user, $course],
        );
    }

    private function date(int $timestamp, ?int $user = null): string
    {
        $tz = $user !== null ? $this->learnerTimezone($user) : $this->storeTimezone();

        return (new DateTimeImmutable("@{$timestamp}"))->setTimezone($tz)->format('d.m.Y H:i T');
    }

    private function duration(int $days, ?int $user = null): string
    {
        return BotLocale::duration($user === null ? BotLocale::DEFAULT : $this->language($user), $days);
    }

    private function course(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        $access = $this->access($user, $id);
        if (! $course || (! $access && ! $course['published'])) {
            $this->send($user, $this->ui($user, 'course_closed'),
                [[$this->button($this->ui($user, 'catalog'), 'catalog:0')]]);

            return;
        }
        if (! $access && $this->control === null && ! in_array($user, $this->admins, true)) {
            $missing = $this->missingRequiredChats($user);
            if ($missing !== []) {
                $this->sendSubscriptionGate($user, $missing, false);

                return;
            }
        }
        $description = trim((string) ($course['description'] ?? ''));
        if ($description === '' || $description === trim((string) $course['title'])) {
            $description = $this->ui($user, $access
                ? (! empty($course['chat_id']) ? 'community_default_unlocked' : 'resource_default_unlocked')
                : 'resource_default_offer');
        }
        $heading = $this->resourceButtonLabel($course, false, false);
        $text = "{$heading}\n\n{$description}";
        if ($access) {
            $text .= $access['expires_at']
                ? "\n\n".$this->ui($user, 'access_until').$this->date($access['expires_at'], $user)
                : "\n\n".$this->ui($user, 'access_unlimited');
            if (! empty($course['chat_id'])) {
                $chatId = (int) $course['chat_id'];
                $this->query(
                    'INSERT OR IGNORE INTO bot_managed_access (store_id, user_id, chat_id, course_id) VALUES ({{store}}, ?, ?, ?)',
                    [$user, $chatId, $id],
                );
                $inviteUrl = $this->ensureManagedChatInvite($chatId);
                $buttons = $inviteUrl !== ''
                    ? [[['text' => $this->ui($user, 'request_access'), 'url' => $inviteUrl]]]
                    : [[$this->button($this->ui($user, 'community'), "communities:{$id}")]];
            } else {
                $buttons = [[$this->button($this->ui($user, 'open_lessons'), "learn:{$id}.0")]];
                if ($this->row('SELECT 1 FROM {{read:managed_access}} WHERE user_id = ? AND course_id = ?', [$user, $id])) {
                    $buttons[] = [$this->button($this->ui($user, 'community'), "communities:{$id}")];
                }
            }
        } else {
            $text .= "\n\n".$this->ui($user, 'access_period').$this->duration($course['days'], $user);
            $buttons = [];
            if (! $course['stars']) {
                $buttons[] = [$this->button($this->ui($user, 'enroll_free'), "join:{$id}")];
            } elseif ($this->starsEnabledSetting()) {
                $buttons[] = [$this->button($this->ui($user, 'buy', ['amount' => $course['stars']]), "buy:{$id}")];
            }
            if ($this->isTestPaymentEnabled()) {
                $buttons[] = [$this->button($this->ui($user, 'test_enroll'), "test_buy:{$id}")];
            }
            if ($buttons === [] && $this->checkout && $this->checkout->available($id)) {
                $buttons[] = [['text' => $this->ui($user, 'go_to_payment'), 'url' => $this->checkout->link('course', ['course' => $id, 'lang' => $this->language($user)])]];
            }
        }
        if ($course['published'] && $this->giftsEnabled() && ($course['stars'] > 0 || $this->isTestPaymentEnabled() || ($this->checkout && $this->checkout->available($id)))) {
            $buttons[] = [$this->button($this->ui($user, 'gift_button'), "gift_buy:{$id}")];
        }
        $buttons[] = [$this->button($this->ui($user, 'catalog'), 'catalog:0'),
            $this->myAccessButton($user)];
        $this->send($user, $text, $buttons, protected: true);
    }

    private function grant(int $user, int $course, string $source, int $at, int $days): void
    {
        $this->query('INSERT OR IGNORE INTO bot_enrollments (store_id, user_id, course_id, started_at) VALUES ({{store}}, ?, ?, ?)', [$user, $course, $at]);
        $this->query(
            'INSERT INTO bot_access_grants (store_id, user_id, course_id, source, expires_at) VALUES ({{store}}, ?, ?, ?, ?)
             ON CONFLICT(store_id, user_id, course_id, source) DO UPDATE SET expires_at = excluded.expires_at',
            [$user, $course, $source, $days === 0 ? null : $at + $days * BotConfig::DAY],
        );
        $chatId = $this->row('SELECT chat_id FROM {{read:courses}} WHERE id = ?', [$course])['chat_id'] ?? null;
        if (! empty($chatId)) {
            $this->query(
                'INSERT OR IGNORE INTO bot_managed_access (store_id, user_id, chat_id, course_id) VALUES ({{store}}, ?, ?, ?)',
                [$user, (int) $chatId, $course],
            );
        }
    }

    private function join(int $user, int $id): void
    {
        $this->transaction(function () use ($user, $id): void {
            $course = $this->getCourse($id);
            if ($course && $course['published'] && ! $course['stars'] && ! $this->access($user, $id)) {
                $now = time();
                $this->grant($user, $id, 'free', $now, $course['days']);
                $this->enqueue('enroll', "enroll:{$id}:{$now}", $user, $id, $now);
            }
        });
        $this->course($user, $id);
    }

    private function testPurchase(int $user, int $id): void
    {
        if (! $this->isTestPaymentEnabled()) {
            $this->course($user, $id);

            return;
        }

        $granted = $this->transaction(function () use ($user, $id): bool {
            $course = $this->getCourse($id);
            if (! $course || ! $course['published'] || $this->access($user, $id)) {
                return false;
            }
            $now = time();
            $this->grant($user, $id, "test:{$now}", $now, $course['days']);
            $this->enqueue('purchase', "test_purchase:{$user}:{$id}:{$now}", $user, $id, $now);

            return true;
        });

        if ($granted) {
            $this->sendSlot($user, 'payment_received', $this->ui($user, 'payment_received'), [
                [$this->button($this->ui($user, 'open_course'), "course:{$id}")],
            ]);

            return;
        }

        $this->course($user, $id);
    }

    private function courseLessons(int $user, string $argument): void
    {
        if (! preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,7})$/D', $argument, $matches)) {
            return;
        }
        $id = (int) $matches[1];
        $page = (int) $matches[2];
        $access = $this->access($user, $id);
        if (! $access) {
            $this->course($user, $id);

            return;
        }

        $now = time();
        $startedAt = (int) $access['started_at'];
        $course = $this->getCourse($id);
        $limit = BotConfig::PAGE + 1;
        $lessons = $this->query(
            'SELECT l.*, p.lesson_id IS NOT NULL AS done
             FROM {{read:lessons:l}} LEFT JOIN {{read:progress:p}} ON p.lesson_id = l.id AND p.user_id = ?
             WHERE l.course_id = ? AND (? + l.delay_days * ?) <= ?
             ORDER BY l.delay_days, l.id LIMIT ? OFFSET ?',
            [$user, $id, $startedAt, BotConfig::DAY, $now, $limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $done = $this->row(
            'SELECT COUNT(*) AS count
             FROM {{read:progress:p}} JOIN {{read:lessons:l}} ON l.id = p.lesson_id
             WHERE p.user_id = ? AND l.course_id = ? AND (? + l.delay_days * ?) <= ?',
            [$user, $id, $startedAt, BotConfig::DAY, $now],
        )['count'];
        $total = $this->row(
            'SELECT COUNT(*) AS count FROM {{read:lessons}} WHERE course_id = ? AND (? + delay_days * ?) <= ?',
            [$id, $startedAt, BotConfig::DAY, $now],
        )['count'];
        $buttons = [];
        foreach (array_slice($lessons, 0, BotConfig::PAGE) as $lesson) {
            $icon = $lesson['done'] ? '✓ ' : '';
            $buttons[] = [$this->button($icon.$lesson['title'], "lesson:{$lesson['id']}")];
        }
        $progress = $total > 0
            ? $this->ui($user, 'progress', ['done' => $done, 'total' => $total])
            : $this->ui($user, 'no_unlocked_lessons');
        $this->send($user, "{$course['title']}\n\n{$progress}",
            $this->pages($user, $buttons, "learn:{$id}.", $page, count($lessons) === $limit,
                [$this->myAccessButton($user)]), protected: true);
    }

    private function openLesson(int $user, int $id, bool $complete): void
    {
        $lesson = $this->row('SELECT * FROM {{read:lessons}} WHERE id = ?', [$id]);
        $access = $lesson ? $this->access($user, $lesson['course_id']) : null;
        if (! $access) {
            $this->send($user, $this->ui($user, 'need_access'),
                [[$this->myAccessButton($user)]]);

            return;
        }

        $back = $this->button($this->ui($user, 'back_lessons'), "learn:{$lesson['course_id']}.0");
        $unlock = $access['started_at'] + $lesson['delay_days'] * BotConfig::DAY;
        if ($unlock > time()) {
            $this->send($user, "{$lesson['title']}\n\n".$this->ui($user, 'available_from').$this->date($unlock, $user), [[$back]], protected: true);

            return;
        }
        if ($complete) {
            $this->query('INSERT OR IGNORE INTO bot_progress (store_id, user_id, lesson_id) VALUES ({{store}}, ?, ?)', [$user, $id]);
            $this->courseLessons($user, "{$lesson['course_id']}.0");

            return;
        }

        $buttons = [[$this->button($this->ui($user, 'complete'), "done:{$id}"), $back]];
        $this->sendMaterial($user, $lesson['kind'], $lesson['file_id'], $lesson['body'], $buttons);
    }

    private function sendMaterial(int $user, string $kind, ?string $file, string $body, array $buttons, bool $protected = true, ?array $entities = null): void
    {
        if ($kind === 'text') {
            $this->send($user, $body, $buttons, $protected, boldHeading: false, entities: $entities);

            return;
        }
        $data = ['chat_id' => $user, $kind => $file];
        if ($buttons !== []) {
            $data['reply_markup'] = ['inline_keyboard' => $buttons];
        }
        if ($body !== '' && $kind !== 'video_note') {
            $data['caption'] = $body;
            if ($entities !== null && $entities !== []) {
                $data['caption_entities'] = $entities;
            }
        }
        if ($protected && $this->protectContentEnabled()) {
            $data['protect_content'] = true;
        }
        $this->sendOrReplace($user, 'send'.str_replace('_', '', ucwords($kind, '_')), $data, isMedia: true);
    }

    private function notifications(int $user, string $action): void
    {
        if ($action === 'mute') {
            $this->query('INSERT OR IGNORE INTO bot_muted_users (store_id, user_id) VALUES ({{store}}, ?)', [$user]);
        } elseif ($action === 'unmute') {
            $this->query('DELETE FROM bot_muted_users WHERE {{store}} = store_id AND user_id = ?', [$user]);
        }

        $muted = $this->row('SELECT user_id FROM {{read:muted_users}} WHERE user_id = ?', [$user]);
        $this->send($user, $muted
            ? $this->ui($user, 'notifications_off')
            : $this->ui($user, 'notifications_on'), [
                [$this->button($muted ? $this->ui($user, 'turn_on') : $this->ui($user, 'turn_off'), $muted ? 'unmute' : 'mute')],
                [$this->accountOrHomeButton($user)],
            ]);
    }

    private function scheduleTariffPlansDelivery(int $user, int $delayMinutes): void
    {
        $dueAt = time() + $delayMinutes * 60;
        $this->query(
            'INSERT INTO bot_subscribers (store_id, user_id, tariff_plans_due_at) VALUES ({{store}}, ?, ?)
             ON CONFLICT(store_id, user_id) DO UPDATE SET tariff_plans_due_at = excluded.tariff_plans_due_at',
            [$user, $dueAt],
        );
    }

    private function clearScheduledTariffPlans(int $user): void
    {
        $this->query(
            'UPDATE bot_subscribers SET tariff_plans_due_at = NULL WHERE {{store}} = store_id AND user_id = ?',
            [$user],
        );
    }

    private function deliverDelayedTariffPlans(): void
    {
        if ($this->allowProjects || ! $this->hasBot()) {
            return;
        }
        $now = time();
        $rows = $this->query(
            'SELECT s.user_id, s.tariff_plans_due_at
             FROM {{read:subscribers:s}}
             WHERE s.blocked = 0 AND s.tariff_plans_due_at IS NOT NULL
               AND s.tariff_plans_due_at <= ?
             ORDER BY s.tariff_plans_due_at, s.user_id
             LIMIT 100',
            [$now],
        )->fetchAll();
        foreach ($rows as $row) {
            $user = (int) $row['user_id'];
            $muted = $this->row('SELECT 1 FROM {{read:muted_users}} WHERE user_id = ?', [$user]) !== null;
            $this->query(
                'UPDATE bot_subscribers SET tariff_plans_due_at = NULL WHERE {{store}} = store_id AND user_id = ? AND tariff_plans_due_at = ?',
                [$user, (int) $row['tariff_plans_due_at']],
            );
            if ($muted) {
                QueueMonitor::record(
                    'tariff_plans',
                    'skipped',
                    'Тарифные планы: пользователь отключил уведомления',
                    $this->database->storeId,
                    $user,
                    "tariff_plans:{$user}",
                );

                continue;
            }
            $prevVanishingUser = $this->vanishingUser;
            $prevAfterUserMsg = $this->vanishingAfterUserMessage;
            $prevCallbackMsgId = $this->vanishingCallbackMsgId;
            try {
                if ($this->vanishingModeEnabled()) {
                    $this->vanishingUser = $user;
                    $this->vanishingAfterUserMessage = true;
                    $this->vanishingCallbackMsgId = null;
                }
                $this->catalog($user, false, 0);
                QueueMonitor::record(
                    'tariff_plans',
                    'sent',
                    'Тарифные планы: отправлено',
                    $this->database->storeId,
                    $user,
                    "tariff_plans:{$user}",
                );
                usleep(40_000);
            } catch (TelegramError $exception) {
                error_log($exception->getMessage());
                QueueMonitor::record(
                    'tariff_plans',
                    'failed',
                    "Тарифные планы: {$exception->getMessage()}",
                    $this->database->storeId,
                    $user,
                    "tariff_plans:{$user}",
                );
                if (in_array($exception->getCode(), [400, 403], true)) {
                    $this->query('INSERT OR IGNORE INTO bot_muted_users (store_id, user_id) VALUES ({{store}}, ?)', [$user]);
                }
            } finally {
                $this->vanishingUser = $prevVanishingUser;
                $this->vanishingAfterUserMessage = $prevAfterUserMsg;
                $this->vanishingCallbackMsgId = $prevCallbackMsgId;
            }
        }
    }
}
