<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\Telegram\TelegramError;
use DateTimeZone;
use PDO;

trait ChatBotAdministration
{
    private const POPULAR_TIMEZONES = [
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

    private function setSetting(string $name, string $value): void
    {
        $this->query(
            'INSERT INTO bot_bot_settings (store_id, name, value) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, name) DO UPDATE SET value = excluded.value',
            [$name, $value],
        );
    }

    private function storeTimezone(): DateTimeZone
    {
        $tz = $this->setting('timezone');
        if ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return new DateTimeZone($tz);
        }

        return $this->timezone;
    }

    private function protectContentEnabled(): bool
    {
        return $this->setting('protect_content', '0') === '1';
    }

    private function requiredSubscriptionEnabled(): bool
    {
        return $this->setting('required_sub_enabled', '0') === '1';
    }

    private function vanishingModeEnabled(): bool
    {
        return $this->setting('display_style', 'sequential') === 'vanishing';
    }

    private function chatBotMenu(int $user): void
    {
        $this->saveSession($user, null);
        $this->send($user, $this->adminUi($user, 'cb_menu_text'), [
            [$this->button($this->adminUi($user, 'cb_bots'), 'cb_bots'), $this->button($this->adminUi($user, 'cb_lang'), 'cb_lang')],
            [$this->button($this->adminUi($user, 'cb_tz'), 'cb_tz'), $this->button($this->adminUi($user, 'cb_msgs'), 'cb_msgs:menu')],
            [$this->button($this->adminUi($user, 'cb_utm'), 'cb_utm:0'), $this->button($this->planLockedLabel($this->adminUi($user, 'cb_forms'), 'user_auth'), 'cb_forms:0')],
            [$this->button($this->planLockedLabel($this->adminUi($user, 'cb_broadcast'), 'broadcast'), 'broadcast:0'), $this->button($this->adminUi($user, 'cb_ref'), 'cb_ref')],
            [$this->button($this->adminUi($user, 'cb_protect'), 'cb_protect'), $this->button($this->adminUi($user, 'cb_sub'), 'cb_sub')],
            [$this->button($this->adminUi($user, 'cb_gift'), 'cb_gift'), $this->button($this->adminUi($user, 'cb_donate'), 'cb_donate')],
            [$this->button($this->planLockedLabel($this->adminUi($user, 'cb_promo'), 'promo_codes'), 'cb_promo:0'), $this->button($this->adminUi($user, 'cb_display'), 'cb_display')],
            [$this->button($this->adminUi($user, 'btn_back'), 'admin:0')],
        ]);
    }

    private function chatBotsMenu(int $user): void
    {
        $this->saveSession($user, null);
        if ($this->project !== null) {
            if ($this->hasBot()) {
                $text = $this->adminUi($user, 'cb_bots_project_connected', [
                    'name' => $this->projectTitle(),
                    'username' => $this->botUsername(),
                    'bot_id' => $this->projectMeta['bot_id'] ?? $this->project,
                ]);
                $botRow = [
                    $this->button($this->adminUi($user, 'btn_change_bot'), 'connect_bot'),
                    $this->button($this->adminUi($user, 'btn_disconnect_bot'), 'disconnect_bot'),
                ];
            } else {
                $text = $this->adminUi($user, 'cb_bots_project_empty', ['name' => $this->projectTitle()]);
                $botRow = [$this->button($this->adminUi($user, 'btn_connect_bot'), 'connect_bot')];
            }

            $this->send($user, $text, [
                $botRow,
                [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
            ]);

            return;
        }

        $buttons = [];
        if ($this->allowProjects) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_connected_bots'), 'projects')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')];
        $this->send($user, $this->adminUi($user, 'cb_bots_main_text'), $buttons);
    }

    private function languageSettingsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $default = $this->sellingLocale();
        $ask = $this->setting('ask_language', '1') === '1';
        $text = $this->adminUi($user, 'cb_lang_text', [
            'name' => BotLocale::NAMES[$default],
            'code' => $default,
            'ask' => $this->adminUi($user, $ask ? 'state_on_f' : 'state_off_f'),
        ]);
        $toggle = $ask ? 'off' : 'on';
        $langButtons = array_map(
            fn (string $code, string $name): array => $this->button(($code === $default ? '● ' : '').$name, "cb_lang_set:{$code}"),
            array_keys(BotLocale::NAMES),
            array_values(BotLocale::NAMES),
        );
        $this->send($user, $text, [
            ...array_chunk($langButtons, 2),
            [$this->button($this->adminUi($user, $ask ? 'btn_ask_lang_off' : 'btn_ask_lang_on'), "cb_lang_ask:{$toggle}")],
            [$this->button($this->adminUi($user, 'cb_msgs'), 'cb_msgs:menu')],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function selectSellingLanguage(int $user, string $locale): void
    {
        if (! BotLocale::supports($locale)) {
            return;
        }
        $this->setSetting('default_language', $locale);
        $this->languageSettingsMenu($user);
    }

    private function toggleAskLanguage(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('ask_language', $argument === 'on' ? '1' : '0');
        $this->languageSettingsMenu($user);
    }

    private function timezoneMenu(int $user): void
    {
        $this->saveSession($user, null);
        $current = $this->storeTimezone()->getName();
        $buttons = [];
        foreach (array_chunk(self::POPULAR_TIMEZONES, 2) as $row) {
            $buttons[] = array_map(
                fn (string $tz): array => $this->button(($tz === $current ? '● ' : '').$tz, "cb_tz_set:{$tz}"),
                $row,
            );
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cb_tz_manual'), 'cb_tz_input')];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')];
        $this->send($user, $this->adminUi($user, 'cb_tz_text', ['tz' => $current]), $buttons);
    }

    private function selectTimezone(int $user, string $tz): void
    {
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return;
        }
        $this->setSetting('timezone', $tz);
        $this->timezoneMenu($user);
    }

    private function beginTimezoneInput(int $user): void
    {
        $this->saveSession($user, ['type' => 'timezone']);
        $this->send($user, $this->adminUi($user, 'acc_tz_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_tz')],
        ]);
    }

    private function saveTimezoneInput(int $user, string $text): void
    {
        if (! in_array($text, DateTimeZone::listIdentifiers(), true)) {
            $this->send($user, $this->adminUi($user, 'cb_tz_invalid'));

            return;
        }
        $this->setSetting('timezone', $text);
        $this->timezoneMenu($user);
    }

    private function protectContentMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->protectContentEnabled();
        $text = $this->adminUi($user, 'cb_protect_text', [
            'state' => $this->adminUi($user, $enabled ? 'protect_on' : 'protect_off'),
        ]);
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($this->adminUi($user, $enabled ? 'btn_protect_off' : 'btn_protect_on'), "cb_protect_toggle:{$toggle}")],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function toggleProtectContent(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('protect_content', $argument === 'on' ? '1' : '0');
        $this->protectContentMenu($user);
    }

    private function requiredSubscriptionMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->requiredSubscriptionEnabled();
        $chats = $this->query('SELECT * FROM {{read:required_chats}} ORDER BY chat_id')->fetchAll();
        $text = $this->adminUi($user, 'cb_sub_text', [
            'state' => $this->adminUi($user, $enabled ? 'sub_on' : 'sub_off'),
            'count' => count($chats),
        ]);
        $toggle = $enabled ? 'off' : 'on';
        $buttons = [
            [$this->button($this->adminUi($user, $enabled ? 'btn_sub_off' : 'btn_sub_on'), "cb_sub_toggle:{$toggle}")],
        ];
        if (count($chats) < 5) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_sub_add'), 'cb_sub_add')];
            if ($this->resourceCommunityChats() !== []) {
                $buttons[] = [$this->button($this->adminUi($user, 'btn_sub_from_res'), 'cb_sub_res:0')];
            }
        }
        foreach ($chats as $chat) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_sub_del', ['title' => $chat['title']]), "cb_sub_del:{$chat['chat_id']}")];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')];
        $this->send($user, $text, $buttons);
    }

    private function toggleRequiredSubscription(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('required_sub_enabled', $argument === 'on' ? '1' : '0');
        $this->requiredSubscriptionMenu($user);
    }

    private function displayStyleMenu(int $user): void
    {
        $this->saveSession($user, null);
        $vanishing = $this->vanishingModeEnabled();
        $text = $this->adminUi($user, 'cb_display_text', [
            'mode' => $this->adminUi($user, $vanishing ? 'display_mode_vanishing' : 'display_mode_sequential'),
        ]);
        $this->send($user, $text, [
            [$this->button(($vanishing ? '' : '● ').$this->adminUi($user, 'display_mode_sequential'), 'cb_display_set:sequential')],
            [$this->button(($vanishing ? '● ' : '').$this->adminUi($user, 'display_mode_vanishing'), 'cb_display_set:vanishing')],
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function selectDisplayStyle(int $user, string $style): void
    {
        if (! in_array($style, ['sequential', 'vanishing'], true)) {
            return;
        }
        $this->setSetting('display_style', $style);
        $this->displayStyleMenu($user);
    }

    private function beginAddRequiredChat(int $user): void
    {
        if (! $this->hasBot()) {
            $this->sendBotRequired($user, 'cb_sub');

            return;
        }
        $this->saveSession($user, ['type' => 'required_chat']);
        $botUsername = $this->hasCommunityBot() ? ltrim($this->communityBotUsername(), '@') : '';
        $cancel = [[$this->button($this->adminUi($user, 'btn_cancel'), 'cb_sub')]];
        if ($botUsername === '') {
            $this->send($user, $this->adminUi($user, 'sub_add_prompt'), $cancel);

            return;
        }
        $supportWord = $this->adminUi($user, 'pay_crypto_support_word');
        $text = $this->adminUi($user, 'sub_add_guide', [
            'bot' => $botUsername,
            'support_word' => $supportWord,
        ]);
        $entities = $this->communityGuideEntities($user, $text, $supportWord, ['🎫']);
        $this->send($user, $text, $cancel, entities: $entities ?: null);
    }

    /** Return unique attached Telegram group/channel resources for this store ordered from newest to oldest. */
    private function resourceCommunityChats(): array
    {
        $rows = $this->query(
            'SELECT id, chat_id, chat_type, title FROM {{read:courses}} WHERE chat_id IS NOT NULL ORDER BY id DESC',
        )->fetchAll();
        $seen = [];
        $result = [];
        foreach ($rows as $row) {
            $chatId = (int) $row['chat_id'];
            if (isset($seen[$chatId])) {
                continue;
            }
            $seen[$chatId] = true;
            $result[] = $row;
        }

        return $result;
    }

    private function requiredSubscriptionResourcePicker(int $user, int $page = 0): void
    {
        $this->saveSession($user, null);
        $resources = $this->resourceCommunityChats();
        if ($resources === []) {
            $this->requiredSubscriptionMenu($user);

            return;
        }
        $existing = array_flip(array_map(
            'intval',
            $this->query('SELECT chat_id FROM {{read:required_chats}}')->fetchAll(PDO::FETCH_COLUMN),
        ));
        $total = count($resources);
        $maxPage = max(0, (int) ceil($total / BotConfig::PAGE) - 1);
        $page = max(0, min($page, $maxPage));
        $slice = array_slice($resources, $page * BotConfig::PAGE, BotConfig::PAGE);
        $buttons = [];
        foreach ($slice as $resource) {
            $icon = ($resource['chat_type'] ?? '') === 'channel' ? '📢' : '👥';
            $added = isset($existing[(int) $resource['chat_id']]);
            $label = ($added ? '✅ ' : '')."{$icon} {$resource['title']}";
            $buttons[] = [$this->button($label, "cb_sub_pick:{$resource['id']}.{$page}")];
        }
        if ($page > 0 || $page < $maxPage) {
            $nav = [];
            if ($page > 0) {
                $nav[] = $this->button('◀️', 'cb_sub_res:'.($page - 1));
            }
            if ($page < $maxPage) {
                $nav[] = $this->button('▶️', 'cb_sub_res:'.($page + 1));
            }
            $buttons[] = $nav;
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'cb_sub')];
        $this->send($user, $this->adminUi($user, 'sub_res_pick'), $buttons);
    }

    private function toggleRequiredResourceChat(int $user, string $argument): void
    {
        $parts = explode('.', $argument, 2);
        $courseId = ctype_digit($parts[0] ?? '') ? (int) $parts[0] : 0;
        $page = ctype_digit($parts[1] ?? '') ? min((int) $parts[1], 1_000_000) : 0;
        $course = $this->getCourse($courseId);
        if (! $course || empty($course['chat_id'])) {
            $this->requiredSubscriptionMenu($user);

            return;
        }
        $chatId = (int) $course['chat_id'];
        $exists = $this->row('SELECT 1 FROM {{read:required_chats}} WHERE chat_id = ?', [$chatId]) !== null;
        if ($exists) {
            $this->query('DELETE FROM bot_required_chats WHERE {{store}} = store_id AND chat_id = ?', [$chatId]);
            $this->requiredSubscriptionResourcePicker($user, $page);

            return;
        }
        $count = (int) $this->query('SELECT COUNT(*) FROM {{read:required_chats}}')->fetchColumn();
        if ($count >= 5) {
            $this->answerCallbackAlert($this->adminUi($user, 'sub_limit_reached'), true);

            return;
        }
        $check = $this->inspectRequiredChat($chatId, '', preferCommunity: true);
        if (! $check['ok']) {
            $key = match ($check['reason']) {
                'need_invite' => 'sub_need_invite',
                'not_admin' => 'sub_not_admin',
                default => 'sub_check_failed',
            };
            $this->answerCallbackAlert($this->adminUi($user, $key), true);

            return;
        }
        $title = trim((string) ($course['title'] ?? '')) ?: $check['title'];
        $this->upsertRequiredChat($check['chat_id'], $title, $check['invite_url']);
        $this->requiredSubscriptionResourcePicker($user, $page);
    }

    /** @return array<int, callable> */
    private function requiredChatCandidateApis(bool $preferCommunity): array
    {
        $apis = [];
        $community = $this->hasCommunityBot() ? $this->communityApi() : null;
        if ($preferCommunity && $community !== null) {
            $apis[] = $community;
        }
        if ($this->hasBot() && $this->api !== $community) {
            $apis[] = $this->api;
        }
        if (! $preferCommunity && $community !== null && ! in_array($community, $apis, true)) {
            $apis[] = $community;
        }

        return $apis;
    }

    private function inspectRequiredChat(int|string $target, string $explicitInviteUrl = '', bool $preferCommunity = true): array
    {
        $chatArg = is_int($target) ? $target : ($target[0] === '@' ? $target : (int) $target);
        $sawNotAdmin = false;
        $sawNeedInvite = false;
        foreach ($this->requiredChatCandidateApis($preferCommunity) as $api) {
            try {
                $info = $api('getChat', ['chat_id' => $chatArg]);
                $me = $api('getMe');
                if (! is_array($info) || ! isset($info['id']) || ! is_array($me) || ! isset($me['id'])) {
                    continue;
                }
                $member = $api('getChatMember', ['chat_id' => $info['id'], 'user_id' => $me['id']]);
            } catch (TelegramError $exception) {
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }

                continue;
            }
            if (! is_array($member)
                || ! in_array($info['type'] ?? '', ['channel', 'supergroup', 'group'], true)
                || ! in_array($member['status'] ?? '', ['administrator', 'creator'], true)) {
                $sawNotAdmin = true;

                continue;
            }
            $inviteUrl = $explicitInviteUrl;
            if ($inviteUrl === '' && ! empty($info['username'])) {
                $inviteUrl = 'https://t.me/'.$info['username'];
            }
            if ($inviteUrl === '' && ! empty($info['invite_link'])) {
                $inviteUrl = (string) $info['invite_link'];
            }
            if ($inviteUrl === '' && ! empty($member['can_invite_users'])) {
                try {
                    $inviteUrl = (string) ($api('createChatInviteLink', ['chat_id' => $info['id']])['invite_link'] ?? '');
                } catch (TelegramError $exception) {
                    if (! in_array($exception->getCode(), [400, 403], true)) {
                        throw $exception;
                    }
                }
            }
            if (! BotConfig::https($inviteUrl)) {
                $sawNeedInvite = true;

                continue;
            }

            return [
                'ok' => true,
                'chat_id' => (int) $info['id'],
                'title' => (string) ($info['title'] ?? $target),
                'invite_url' => $inviteUrl,
            ];
        }
        if ($sawNeedInvite) {
            return ['ok' => false, 'reason' => 'need_invite'];
        }
        if ($sawNotAdmin) {
            return ['ok' => false, 'reason' => 'not_admin'];
        }

        return ['ok' => false, 'reason' => 'check_failed'];
    }

    private function upsertRequiredChat(int $chatId, string $title, string $inviteUrl): void
    {
        $trimmed = mb_strimwidth(trim($title) !== '' ? trim($title) : (string) $chatId, 0, 60, '…');
        $this->query(
            'INSERT INTO bot_required_chats (store_id, chat_id, title, invite_url) VALUES ({{store}}, ?, ?, ?)
             ON CONFLICT(store_id, chat_id) DO UPDATE SET title = excluded.title, invite_url = excluded.invite_url',
            [$chatId, $trimmed, $inviteUrl],
        );
    }

    private function saveRequiredChat(int $user, string $text): void
    {
        if (! $this->hasBot()) {
            $this->sendBotRequired($user, 'cb_sub');

            return;
        }
        $parts = preg_split('/\s+/u', trim($text), 2);
        $target = $parts[0] ?? '';
        $inviteUrl = trim($parts[1] ?? '');
        if (! preg_match('/^(?:-[1-9][0-9]{1,17}|@[A-Za-z0-9_]{4,32})$/D', $target)) {
            $this->send($user, $this->adminUi($user, 'sub_target_invalid'));

            return;
        }
        $check = $this->inspectRequiredChat($target, $inviteUrl, preferCommunity: true);
        if (! $check['ok']) {
            $key = match ($check['reason']) {
                'need_invite' => 'sub_need_invite',
                'not_admin' => 'sub_not_admin',
                default => 'sub_check_failed',
            };
            $this->send($user, $this->adminUi($user, $key));

            return;
        }
        $this->upsertRequiredChat($check['chat_id'], $check['title'], $check['invite_url']);
        $this->requiredSubscriptionMenu($user);
    }

    private function deleteRequiredChat(int $user, string $argument): void
    {
        if (! preg_match('/^-[1-9][0-9]{1,17}$/D', $argument)) {
            return;
        }
        $this->query('DELETE FROM bot_required_chats WHERE {{store}} = store_id AND chat_id = ?', [(int) $argument]);
        $this->requiredSubscriptionMenu($user);
    }

    private function utmList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $links = $this->query(
            'SELECT l.*, (SELECT COUNT(*) FROM {{read:utm_visits:v}} WHERE v.utm_id = l.id) AS leads
             FROM {{read:utm_links:l}} ORDER BY l.id DESC LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_utm_new'), 'cb_utm_new')]];
        foreach (array_slice($links, 0, BotConfig::PAGE) as $link) {
            $buttons[] = [$this->button("{$link['name']} · {$link['clicks']} / {$link['leads']}", "cb_utm_info:{$link['id']}")];
        }
        $this->send($user, $this->adminUi($user, 'utm_title'), $this->pages(
            $user, $buttons, 'cb_utm:', $page, count($links) === $limit, [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')], true,
        ));
    }

    private function beginUtmCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'utm', 'step' => 'name']);
        $this->send($user, $this->adminUi($user, 'utm_name_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_utm:0')],
        ]);
    }

    private function utmSession(int $user, string $step): ?array
    {
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'utm' && ($session['step'] ?? '') === $step ? $session : null;
    }

    private function utmInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'name') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'code', 'name' => $text]);
            $this->send($user, $this->adminUi($user, 'utm_code_prompt'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_utm:0')],
            ]);

            return;
        }
        if ($session['step'] === 'code') {
            $code = $text === '-' ? substr(bin2hex(random_bytes(5)), 0, 10) : $text;
            if (! preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $code)) {
                $this->send($user, $this->adminUi($user, 'utm_code_invalid'));

                return;
            }
            if ($this->row('SELECT 1 FROM {{read:utm_links}} WHERE code = ?', [$code])) {
                $this->send($user, $this->adminUi($user, 'utm_code_exists'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'course', 'code' => $code]);
            $this->send($user, $this->adminUi($user, 'utm_target_prompt'), [
                [$this->button($this->adminUi($user, 'btn_utm_main'), 'cb_utm_target:0')],
                [$this->button($this->adminUi($user, 'btn_cancel'), 'cb_utm:0')],
            ]);

            return;
        }
        if ($session['step'] === 'course') {
            if (! ctype_digit($text) || ((int) $text > 0 && ! $this->getCourse((int) $text))) {
                $this->send($user, $this->adminUi($user, 'utm_course_invalid'));

                return;
            }
            $this->createUtmLink($user, $session, (int) $text);
        }
    }

    private function selectUtmTarget(int $user, int $course): void
    {
        $session = $this->utmSession($user, 'course');
        if (! $session || ($course > 0 && ! $this->getCourse($course))) {
            return;
        }
        $this->createUtmLink($user, $session, $course);
    }

    private function createUtmLink(int $user, array $session, int $course): void
    {
        $id = $this->transaction(function () use ($session, $course): int {
            $this->query(
                'INSERT INTO bot_utm_links (store_id, id, code, name, course_id, clicks, created_at)
                 VALUES ({{store}}, {{next:utm_links}}, ?, ?, ?, 0, ?)',
                [$session['code'], $session['name'], $course, time()],
            );

            return (int) $this->database->lastInsertId();
        });
        $this->saveSession($user, null);
        $this->utmInfo($user, $id);
    }

    private function utmInfo(int $user, int $id): void
    {
        $link = $this->row('SELECT * FROM {{read:utm_links}} WHERE id = ?', [$id]);
        if (! $link) {
            $this->utmList($user, 0);

            return;
        }
        $visits = $this->row(
            'SELECT COUNT(*) AS unique_users, COALESCE(SUM(is_new), 0) AS new_users FROM {{read:utm_visits}} WHERE utm_id = ?',
            [$id],
        );
        $enrollments = (int) $this->query(
            'SELECT COUNT(*) FROM {{read:enrollments:e}} JOIN {{read:subscribers:s}} USING (user_id) WHERE s.utm_id = ?',
            [$id],
        )->fetchColumn();
        $starsSales = $this->row(
            'SELECT COUNT(p.id) AS count, COALESCE(SUM(o.stars), 0) AS total
             FROM {{read:payments:p}} JOIN {{read:orders:o}} USING (payload)
             JOIN {{read:subscribers:s}} ON s.user_id = o.user_id
             WHERE s.utm_id = ? AND p.refunded_at IS NULL',
            [$id],
        );
        $webSales = (int) $this->query(
            "SELECT COUNT(*) FROM {{read:external_orders:o}} JOIN {{read:subscribers:s}} ON s.user_id = o.claimed_by
             WHERE s.utm_id = ? AND o.state = 'paid' AND o.provider <> 'test'",
            [$id],
        )->fetchColumn();

        $botLink = "utm_{$link['code']}";
        $username = $this->botUsername();
        if ($username !== '') {
            $botLink = $this->telegramStartLink($username, "utm_{$link['code']}");
        }
        $target = $link['course_id']
            ? $this->adminUi($user, 'utm_target_course', ['id' => $link['course_id']])
            : $this->adminUi($user, 'utm_target_menu');
        $totalOrders = (int) $starsSales['count'] + $webSales;

        $text = $this->adminUi($user, 'utm_card', [
            'name' => $link['name'],
            'target' => $target,
            'link' => $botLink,
            'clicks' => $link['clicks'],
            'unique' => $visits['unique_users'],
            'new' => $visits['new_users'],
            'enrollments' => $enrollments,
            'orders' => $totalOrders,
        ]).($starsSales['total'] ? " ({$starsSales['total']} ⭐)" : '');

        $this->send($user, $text, [
            [$this->button($this->adminUi($user, 'btn_utm_del'), "cb_utm_del:{$id}")],
            [$this->button($this->adminUi($user, 'btn_to_utm'), 'cb_utm:0')],
        ]);
    }

    private function deleteUtmLink(int $user, int $id): void
    {
        $this->transaction(function () use ($id): void {
            $this->query('UPDATE bot_subscribers SET utm_id = NULL WHERE {{store}} = store_id AND utm_id = ?', [$id]);
            $this->query('DELETE FROM bot_utm_visits WHERE {{store}} = store_id AND utm_id = ?', [$id]);
            $this->query('DELETE FROM bot_utm_links WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->utmList($user, 0);
    }

    private function referralStub(int $user): void
    {
        $this->saveSession($user, null);
        $this->send($user, $this->adminUi($user, 'cb_ref_stub'), [
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }

    private function chatBotComingSoon(int $user, string $title): void
    {
        $this->saveSession($user, null);
        $this->send($user, $this->adminUi($user, 'cb_soon', ['title' => $title]), [
            [$this->button($this->adminUi($user, 'btn_back'), 'cb_menu')],
        ]);
    }
}
