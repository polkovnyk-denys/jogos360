<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\GoodmanLocale;
use App\Services\Goodman\Telegram\TelegramApi;

trait CourseAdministration
{
    private function adminAction(int $user, string $action, int $id, string $argument): void
    {
        if (! in_array($user, $this->admins, true)) {
            return;
        }

        if (in_array($action, ['edit_lessons', 'sales', 'automation', 'ext_orders'], true)) {
            if (preg_match('/^([0-9]{1,18})\.([0-9]{1,7})$/D', $argument, $matches)) {
                $course = (int) $matches[1];
                $page = (int) $matches[2];
                if ($action === 'edit_lessons') {
                    $this->adminLessons($user, $course, $page);
                } elseif ($action === 'sales') {
                    $this->sales($user, $course, $page);
                } elseif ($action === 'ext_orders') {
                    $this->externalOrders($user, $course, $page);
                } else {
                    $this->automations($user, $course, $page);
                }
            }

            return;
        }

        match ($action) {
            'admin' => $this->adminList($user),
            'products' => $this->productsList($user, min($id, 1_000_000)),
            'new_course' => $this->beginCourse($user, null),
            'admin_course' => $this->adminCourse($user, $id),
            'edit_course' => $this->beginCourse($user, $this->getCourse($id) ?? []),
            'new_lesson' => $this->beginLesson($user, $id, null),
            'edit_lesson' => $this->editLesson($user, $id),
            'publish', 'hide' => $this->publish($user, $id, $action === 'publish'),
            'share' => $this->share($user, $id),
            'refund_info', 'refund_confirm' => $this->refund($user, $id, $action === 'refund_confirm'),
            'settings' => $this->chatBotsMenu($user),
            'new_rule' => $this->newRule($user, $id),
            'rule_info' => $this->ruleInfo($user, $id),
            'rule_on', 'rule_off' => $this->toggleRule($user, $id, $action === 'rule_on'),
            'broadcast' => $this->broadcasts($user, min($id, 1_000_000)),
            'broadcast_send' => $this->confirmBroadcast($user, $argument),
            'broadcast_info', 'broadcast_stop' => $this->broadcastInfo($user, $id, $action === 'broadcast_stop'),
            'support_team' => $this->supportTeam($user, min($id, 1_000_000)),
            'support_add' => $this->beginSupportAgent($user),
            'support_remove' => $this->removeSupportAgent($user, $id),
            'ext_cfg' => $this->checkoutSettings($user),
            'ext_cat' => $this->checkoutCategory($user, $argument),
            'ext_stars' => $this->checkoutStars($user),
            'ext_stars_toggle' => $this->toggleStars($user, $argument),
            'ext_test_reset' => $this->resetTestAccess($user),
            'ext_detail' => $this->checkoutProvider($user, $argument),
            'ext_connect' => $this->beginCheckoutCredentials($user, $argument),
            'ext_toggle' => $this->toggleCheckoutProvider($user, $argument),
            'ext_course' => $this->externalCourse($user, $id),
            'ext_price' => $this->beginExternalPrice($user, $id),
            'ext_currency' => $this->chooseExternalCurrency($user, $argument),
            'ext_product' => $this->beginExternalProduct($user, $argument),
            'ext_order', 'ext_revoke', 'ext_confirm', 'ext_manual_ok', 'ext_manual_no', 'ext_manual_paid', 'ext_manual_reject' => $this->externalOrder($user, $id, $action),
            'cb_menu' => $this->chatBotMenu($user),
            'cb_bots' => $this->chatBotsMenu($user),
            'cb_lang' => $this->languageSettingsMenu($user),
            'cb_lang_set' => $this->selectSellingLanguage($user, $argument),
            'cb_lang_ask' => $this->toggleAskLanguage($user, $argument),
            'cb_tz' => $this->timezoneMenu($user),
            'cb_tz_set' => $this->selectTimezone($user, $argument),
            'cb_tz_input' => $this->beginTimezoneInput($user),
            'cb_msgs' => $this->botMessagesMenu($user, $argument),
            'cb_msg_slot' => $this->botMessageSlotCard($user, $argument),
            'cb_msg_edit' => $this->beginCustomMessage($user, $argument),
            'cb_msg_reset' => $this->resetBotMessage($user, $argument),
            'cb_msg_del_media' => $this->deleteBotMessageMedia($user, $argument),
            'cb_msg_preview' => $this->previewBotMessage($user, $argument),
            'cb_utm' => $this->utmList($user, min($id, 1_000_000)),
            'cb_utm_new' => $this->beginUtmCreate($user),
            'cb_utm_target' => $this->selectUtmTarget($user, $id),
            'cb_utm_info' => $this->utmInfo($user, $id),
            'cb_utm_del' => $this->deleteUtmLink($user, $id),
            'cb_protect' => $this->protectContentMenu($user),
            'cb_protect_toggle' => $this->toggleProtectContent($user, $argument),
            'cb_sub' => $this->requiredSubscriptionMenu($user),
            'cb_sub_toggle' => $this->toggleRequiredSubscription($user, $argument),
            'cb_sub_add' => $this->beginAddRequiredChat($user),
            'cb_sub_del' => $this->deleteRequiredChat($user, $argument),
            'cb_ref' => $this->referralStub($user),
            'cb_forms' => $this->formsList($user, min($id, 1_000_000)),
            'cb_form_new' => $this->beginFormCreate($user),
            'cb_form_info' => $this->formInfo($user, $id),
            'cb_form_q_text' => $this->beginFormQuestion($user, $id, 'text'),
            'cb_form_q_choice' => $this->beginFormQuestion($user, $id, 'choice'),
            'cb_form_stats' => $this->formStats($user, $argument),
            'cb_form_toggle' => $this->toggleForm($user, $id),
            'cb_form_del' => $this->deleteForm($user, $id),
            'cb_gift' => $this->giftSettingsMenu($user),
            'cb_gift_toggle' => $this->toggleGifts($user, $argument),
            'cb_donate' => $this->donateSettingsMenu($user),
            'cb_donate_toggle' => $this->toggleDonations($user, $argument),
            'cb_donate_amounts' => $this->beginDonateAmounts($user),
            'cb_promo' => $this->promoList($user, min($id, 1_000_000)),
            'cb_promo_new' => $this->beginPromoCreate($user),
            'cb_promo_target' => $this->selectPromoTarget($user, $id),
            'cb_promo_info' => $this->promoInfo($user, $id),
            'cb_promo_toggle' => $this->togglePromo($user, $id),
            'cb_promo_del' => $this->deletePromo($user, $id),
            default => null,
        };
    }

    private function adminList(int $user): void
    {
        $this->saveSession($user, null);
        $buttons = [[$this->button($this->adminUi($user, 'btn_products'), 'products:0')],
            [$this->button($this->adminUi($user, 'btn_chatbot'), 'cb_menu'), $this->button($this->adminUi($user, 'btn_payment_systems'), 'ext_cfg')],
            [$this->button($this->adminUi($user, 'btn_automation'), 'automation:0.0'), $this->button($this->adminUi($user, 'btn_support_team'), 'support_team:0')]];
        if ($this->control === null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_support_inbox'), 'support_inbox:0')];
        }
        if ($this->project !== null) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_project_settings'), 'project_settings')];
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_home'), 'menu')];
        $cabinet = $this->adminUi($user, 'admin_cabinet_title');
        $text = $cabinet;
        $entities = null;
        if ($this->project !== null) {
            if (! $this->hasBot()) {
                $header = $this->adminUi($user, 'project_header_no_bot', ['name' => $this->projectTitle()]);
            } elseif (($this->projectMeta['name'] ?? '') !== '') {
                $header = $this->adminUi($user, 'project_header_bot', ['name' => $this->projectTitle(), 'username' => $this->botUsername()]);
            } else {
                $header = '🤖 @'.$this->botUsername();
            }
            $text = "{$header}\n\n{$cabinet}";
            $cabinetTitle = explode("\n", $cabinet, 2)[0];
            $entity = TelegramApi::boldLineEntity($text, $cabinetTitle);
            $entities = $entity !== null ? [$entity] : [];
        }
        $this->send($user, $text, $buttons, entities: $entities);
    }

    /** Show the products section with creation button and existing courses/products. */
    private function productsList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $courses = $this->query(
            'SELECT * FROM {{read:courses}} ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_create_course'), 'new_course')]];
        foreach (array_slice($courses, 0, GoodmanConfig::PAGE) as $course) {
            $prefix = $course['published'] ? '● ' : '○ ';
            $buttons[] = [$this->button($prefix.$course['title'], "admin_course:{$course['id']}")];
        }
        $this->send(
            $user,
            $this->adminUi($user, 'products_screen'),
            $this->pages($user, $buttons, 'products:', $page, count($courses) === $limit, [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true),
        );
    }

    private function adminCourse(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $course = $this->getCourse($id);
        if (! $course) {
            $this->productsList($user, 0);

            return;
        }
        $lessons = $this->row('SELECT COUNT(*) AS count FROM {{read:lessons}} WHERE course_id = ?', [$id])['count'];
        $students = $this->row('SELECT COUNT(*) AS count FROM {{read:active_access}} WHERE course_id = ?', [$id])['count'];
        $status = $this->adminUi($user, $course['published'] ? 'course_open' : 'course_closed');
        $price = $course['stars'] ? "{$course['stars']} ⭐" : $this->adminUi($user, 'course_free');
        $text = $this->adminUi($user, 'course_card', [
            'title' => $course['title'],
            'id' => $id,
            'status' => $status,
            'price' => $price,
            'term' => GoodmanLocale::duration($this->adminLocale($user), (int) $course['days']),
            'lessons' => $lessons,
            'students' => $students,
        ]);
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_add_lesson'), "new_lesson:{$id}")],
            [$this->button($this->adminUi($user, 'btn_edit_lessons'), "edit_lessons:{$id}.0")],
            [$this->button($this->adminUi($user, 'btn_course_settings'), "edit_course:{$id}"), $this->button($this->adminUi($user, 'btn_payments'), "sales:{$id}.0")],
            [$this->button($this->adminUi($user, 'btn_course_actions'), "automation:{$id}.0")],
            $course['published']
                ? [$this->button($this->adminUi($user, 'btn_course_link'), "share:{$id}"), $this->button($this->adminUi($user, 'btn_close_enroll'), "hide:{$id}")]
                : [$this->button($this->adminUi($user, 'btn_publish'), "publish:{$id}")],
            [$this->button($this->adminUi($user, 'btn_to_products'), 'products:0'), $this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')],
        ];
        if ($this->checkout !== null) {
            array_splice($buttons, 3, 0, [[$this->button($this->adminUi($user, 'btn_web_sales'), "ext_course:{$id}")]]);
        }
        $this->send($user, $text, $buttons);
    }

    private function adminLessons(int $user, int $id, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $lessons = $this->query(
            'SELECT * FROM {{read:lessons}} WHERE course_id = ? ORDER BY delay_days, id LIMIT ? OFFSET ?',
            [$id, $limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [];
        foreach (array_slice($lessons, 0, GoodmanConfig::PAGE) as $lesson) {
            $buttons[] = [$this->button($this->adminUi($user, 'lesson_row', ['days' => $lesson['delay_days'], 'title' => $lesson['title']]), "edit_lesson:{$lesson['id']}")];
        }
        $this->send($user, $this->adminUi($user, $lessons ? 'lessons_choose' : 'lessons_empty'),
            $this->pages($user, $buttons, "edit_lessons:{$id}.", $page, count($lessons) === $limit, [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")], true));
    }

    private function publish(int $user, int $id, bool $published): void
    {
        $course = $this->getCourse($id);
        if (! $course) {
            $this->productsList($user, 0);

            return;
        }
        if ($published) {
            if (! $this->row('SELECT id FROM {{read:lessons}} WHERE course_id = ? LIMIT 1', [$id])) {
                $this->send($user, $this->adminUi($user, 'publish_need_lesson'), [
                    [$this->button($this->adminUi($user, 'btn_add_lesson'), "new_lesson:{$id}")],
                    [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
                ]);

                return;
            }
            if ($course['stars'] && ! $this->paymentsEnabled()) {
                if (! $this->starsEnabledSetting()) {
                    $this->send($user, $this->adminUi($user, 'publish_stars_disabled'), [
                        [$this->button('Telegram Stars ⭐', 'ext_stars')],
                        [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
                    ]);
                } else {
                    $this->send($user, $this->adminUi($user, 'publish_need_terms'), [
                        [$this->button($this->adminUi($user, 'cb_msgs'), 'cb_msgs:menu'), $this->button($this->adminUi($user, 'btn_support_team'), 'support_team:0')],
                        [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
                    ]);
                }

                return;
            }
        }
        $this->query('UPDATE goodman_courses SET published = ? WHERE {{store}} = store_id AND id = ?', [(int) $published, $id]);
        $this->adminCourse($user, $id);
    }

    private function share(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $course['published']) {
            $this->adminCourse($user, $id);

            return;
        }
        if (! $this->hasBot()) {
            $this->sendBotRequired($user, "admin_course:{$id}");

            return;
        }
        $username = $this->botUsername();
        if ($username === '') {
            $this->sendBotRequired($user, "admin_course:{$id}");

            return;
        }
        $this->send($user, $this->adminUi($user, 'course_share', ['url' => "https://t.me/{$username}?start=course_{$id}"]), [
            [$this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$id}")],
        ]);
    }

    private function botSettingLabels(int $user): array
    {
        $labels = [];
        foreach (GoodmanLocale::NAMES as $locale => $name) {
            $labels['welcome_'.$locale] = $this->adminUi($user, 'setting_welcome', ['name' => $name]);
        }
        foreach (['default_language', 'ask_language', 'support', 'terms'] as $name) {
            $labels[$name] = $this->adminUi($user, 'setting_'.$name);
        }

        return $labels;
    }

    private function settingReturnAction(string $name): string
    {
        return match ($name) {
            'support' => 'support_team:0',
            'default_language', 'ask_language' => 'cb_lang',
            'terms' => 'cb_msgs:menu',
            default => 'cb_msgs:welcome',
        };
    }

    private function beginSetting(int $user, string $name): void
    {
        $labels = $this->botSettingLabels($user);
        if (! in_array($user, $this->admins, true) || ! isset($labels[$name])) {
            return;
        }
        $prompt = match ($name) {
            'default_language' => $this->adminUi($user, 'setting_prompt_lang', ['codes' => implode(', ', array_keys(GoodmanLocale::NAMES))]),
            'ask_language' => $this->adminUi($user, 'setting_prompt_ask_lang'),
            'support' => $this->adminUi($user, 'setting_prompt_support'),
            'terms' => $this->adminUi($user, 'setting_prompt_terms'),
            default => $this->adminUi($user, 'setting_prompt_welcome'),
        };
        $this->saveSession($user, ['type' => 'setting', 'name' => $name]);
        $this->send($user, $labels[$name]."\n\n".$prompt, [[$this->button($this->adminUi($user, 'btn_cancel'), $this->settingReturnAction($name))]]);
    }

    private function settingInput(int $user, string $name, string $value): void
    {
        $value = $value === '-' ? '' : $value;
        if ($name === 'support') {
            $value = ltrim($value, '@');
        }
        $valid = match ($name) {
            'default_language' => GoodmanLocale::supports($value),
            'ask_language' => in_array($value, ['0', '1'], true),
            'support' => $value === '' || preg_match('/^[A-Za-z0-9_]{4,32}$/D', $value),
            'terms' => $value === '' || GoodmanConfig::https($value),
            default => mb_strlen($value) <= 4096,
        };
        if (! $valid) {
            $this->send($user, $this->adminUi($user, 'setting_invalid'));

            return;
        }
        $this->setSetting($name, $value);
        match ($name) {
            'support' => $this->supportTeam($user, 0),
            'default_language', 'ask_language' => $this->languageSettingsMenu($user),
            'terms' => $this->botMessagesMenu($user, 'menu'),
            default => $this->botMessagesMenu($user, 'welcome'),
        };
    }

    private function saveSession(int $user, ?array $data): void
    {
        if ($data === null) {
            $this->query('DELETE FROM goodman_admin_sessions WHERE {{store}} = store_id AND user_id = ?', [$user]);

            return;
        }
        $this->query(
            'INSERT INTO goodman_admin_sessions (store_id, user_id, data) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, user_id) DO UPDATE SET data = excluded.data',
            [$user, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    private function beginCourse(int $user, ?array $course): void
    {
        if ($course === []) {
            $this->productsList($user, 0);

            return;
        }
        $this->prompt($user, ['type' => 'course', 'id' => $course['id'] ?? 0, 'step' => 'title'], $this->adminUi($user, 'course_prompt_title'));
    }

    private function editLesson(int $user, int $id): void
    {
        $lesson = $this->row('SELECT * FROM {{read:lessons}} WHERE id = ?', [$id]);
        if ($lesson) {
            $this->beginLesson($user, $lesson['course_id'], $lesson);
        }
    }

    private function beginLesson(int $user, int $course, ?array $lesson): void
    {
        if (! $this->getCourse($course)) {
            $this->productsList($user, 0);

            return;
        }
        $this->prompt($user, [
            'type' => 'lesson', 'id' => $lesson['id'] ?? 0, 'course' => $course, 'step' => 'title',
        ], $this->adminUi($user, 'lesson_prompt_title'));
    }

    private function prompt(int $user, array $session, string $text): void
    {
        $this->saveSession($user, $session);
        $course = $session['course'] ?? $session['id'];
        $action = $course ? "admin_course:{$course}" : 'products:0';
        $this->send($user, $text, [[$this->button($this->adminUi($user, 'btn_cancel'), $action)]]);
    }

    private function advance(int $user, array $session, array $values, string $next, string $text): void
    {
        $this->prompt($user, array_replace($session, $values, ['step' => $next]), $text);
    }

    private function adminInput(int $user, array $message, array $session, ?array $content = null): void
    {
        $text = trim($message['text'] ?? '');
        if ($session['type'] === 'support_agent') {
            $this->saveSupportAgent($user, $text);

            return;
        }
        if ($session['type'] === 'checkout_credentials') {
            $this->saveCheckoutCredentials($user, $session, $text, $message['message_id'] ?? null);

            return;
        }
        if ($session['type'] === 'checkout_price') {
            $this->saveExternalPrice($user, $session['course'], $text, $session['currency'] ?? 'USD');

            return;
        }
        if ($session['type'] === 'checkout_product') {
            $this->saveExternalProduct($user, $session, $text);

            return;
        }
        if ($session['type'] === 'setting') {
            $this->settingInput($user, $session['name'], $text);

            return;
        }
        if ($session['type'] === 'rule') {
            $this->ruleInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'broadcast') {
            $this->broadcastInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'timezone') {
            $this->saveTimezoneInput($user, $text);

            return;
        }
        if ($session['type'] === 'custom_msg') {
            $this->saveCustomMessage($user, $session, $message, $content);

            return;
        }
        if ($session['type'] === 'required_chat') {
            $this->saveRequiredChat($user, $text);

            return;
        }
        if ($session['type'] === 'utm') {
            $this->utmInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'promo') {
            $this->promoInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'donate_amounts') {
            $this->saveDonateAmounts($user, $text);

            return;
        }
        if ($session['type'] === 'form_create') {
            $this->saveNewForm($user, $text);

            return;
        }
        if ($session['type'] === 'form_question') {
            $this->formQuestionInput($user, $session, $text);

            return;
        }
        $isCourse = $session['type'] === 'course';
        if ($session['step'] === 'title') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'prompt_title_invalid'));

                return;
            }
            if ($isCourse) {
                $this->advance($user, $session, ['title' => $text], 'description', $this->adminUi($user, 'course_prompt_desc'));
            } else {
                $this->advance($user, $session, ['title' => $text], 'delay', $this->adminUi($user, 'lesson_prompt_delay'));
            }

            return;
        }

        if ($isCourse) {
            $this->courseInput($user, $session, $text);

            return;
        }
        if ($session['step'] === 'delay') {
            if (! ctype_digit($text) || (int) $text > 365) {
                $this->send($user, $this->adminUi($user, 'lesson_delay_invalid'));

                return;
            }
            $course = $this->getCourse($session['course']);
            if ($course['days'] && (int) $text >= $course['days']) {
                $this->send($user, $this->adminUi($user, 'lesson_delay_over', ['days' => $course['days']]));

                return;
            }
            $this->advance($user, $session, ['delay' => (int) $text], 'content', $this->adminUi($user, 'lesson_prompt_content'));

            return;
        }

        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, $this->adminUi($user, 'lesson_content_invalid'));

            return;
        }
        $course = $this->getCourse($session['course']);
        if ($course['days'] && $session['delay'] >= $course['days']) {
            $this->advance($user, $session, [], 'delay', $this->adminUi($user, 'lesson_delay_changed'));

            return;
        }

        $fields = [$session['title'], $session['delay'], ...$content];
        if ($session['id']) {
            $this->query('UPDATE goodman_lessons SET title = ?, delay_days = ?, kind = ?, file_id = ?, body = ? WHERE {{store}} = store_id AND id = ?',
                [...$fields, $session['id']]);
        } else {
            $this->query('INSERT INTO goodman_lessons (store_id, id, title, delay_days, kind, file_id, body, course_id) VALUES ({{store}}, {{next:lessons}}, ?, ?, ?, ?, ?, ?)',
                [...$fields, $session['course']]);
        }
        $this->adminCourse($user, $session['course']);
    }

    private function courseInput(int $user, array $session, string $text): void
    {
        $id = (int) ($session['id'] ?? 0);
        if ($session['step'] === 'description') {
            if ($text === '' || mb_strlen($text) > 1500) {
                $this->send($user, $this->adminUi($user, 'course_desc_invalid'));

                return;
            }
            if ($id === 0) {
                $this->saveCourse($user, 0, $session['title'], $text, 0, 0);

                return;
            }
            $this->advance($user, $session, ['description' => $text], 'price', $this->adminUi($user, 'course_prompt_price'));

            return;
        }
        if ($session['step'] === 'price') {
            $price = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
            if ($price === false) {
                $this->send($user, $this->adminUi($user, 'course_price_invalid'));

                return;
            }
            $this->advance($user, $session, ['stars' => $price], 'days', $this->adminUi($user, 'course_prompt_days'));

            return;
        }

        if (! ctype_digit($text) || (int) $text > 3650) {
            $this->send($user, $this->adminUi($user, 'course_days_invalid'));

            return;
        }
        $days = (int) $text;
        if ($id && $days && $this->row('SELECT id FROM {{read:lessons}} WHERE course_id = ? AND delay_days >= ? LIMIT 1', [$id, $days])) {
            $this->send($user, $this->adminUi($user, 'course_days_too_short'));

            return;
        }
        $this->saveCourse($user, $id, $session['title'], $session['description'], $session['stars'], $days);
    }

    /** Persist a newly created or updated course record and show its card. */
    private function saveCourse(int $user, int $id, string $title, string $description, int $stars, int $days): void
    {
        $fields = [$title, $description, $stars, $days];
        if ($id) {
            $this->query('UPDATE goodman_courses SET title = ?, description = ?, stars = ?, days = ? WHERE {{store}} = store_id AND id = ?', [...$fields, $id]);
        } else {
            $this->query('INSERT INTO goodman_courses (store_id, id, title, description, stars, days) VALUES ({{store}}, {{next:courses}}, ?, ?, ?, ?)', $fields);
            $id = (int) $this->database->lastInsertId();
        }
        $this->adminCourse($user, $id);
    }

    private function lessonContent(array $message): ?array
    {
        if (isset($message['text']) && trim($message['text']) !== '') {
            return ['text', null, $message['text']];
        }
        if (! empty($message['photo'])) {
            return ['photo', end($message['photo'])['file_id'], $message['caption'] ?? ''];
        }
        foreach (['animation', 'video', 'audio', 'voice', 'document', 'video_note'] as $kind) {
            if (isset($message[$kind]['file_id'])) {
                return [$kind, $message[$kind]['file_id'], $message['caption'] ?? ''];
            }
        }

        return null;
    }
}
