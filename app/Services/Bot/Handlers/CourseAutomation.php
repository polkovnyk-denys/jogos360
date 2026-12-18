<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\BotLocale;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramError;
use PDO;

trait CourseAutomation
{
    private const ACTION_KEYS = ['message', 'link', 'course', 'tag', 'invite', 'form'];

    private const EVENT_KEYS = ['start', 'enroll', 'purchase', 'refund', 'expired'];

    private function automations(int $user, int $course, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $rules = $this->query(
            "SELECT * FROM {{read:automation_rules}} WHERE course_id = ? AND event <> 'broadcast' ORDER BY id DESC LIMIT ? OFFSET ?",
            [$course, $limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button($this->adminUi($user, 'btn_add_rule'), "new_rule:{$course}")]];
        foreach (array_slice($rules, 0, BotConfig::PAGE) as $rule) {
            $status = $rule['enabled'] ? '●' : '○';
            $buttons[] = [$this->button($status.' '.$this->adminUi($user, 'event_'.$rule['event']).' · '.$this->adminUi($user, 'action_'.$rule['kind']), "rule_info:{$rule['id']}")];
        }
        $back = $course ? $this->button($this->adminUi($user, 'btn_to_course'), "admin_course:{$course}") : $this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0');
        $this->send($user, $this->adminUi($user, $course ? 'auto_course_title' : 'auto_bot_title'), $this->pages(
            $user, $buttons, "automation:{$course}.", $page, count($rules) === $limit, [$back], true,
        ));
    }

    private function newRule(int $user, int $course): void
    {
        if ($course && ! $this->getCourse($course)) {
            return;
        }
        $this->saveSession($user, ['type' => 'rule', 'step' => 'event', 'course' => $course]);
        $buttons = [];
        foreach (self::EVENT_KEYS as $event) {
            if ($event !== 'start' || $course === 0) {
                $buttons[] = [$this->button($this->adminUi($user, 'event_'.$event), "rule_event:{$event}")];
            }
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel'), "automation:{$course}.0")];
        $this->send($user, $this->adminUi($user, 'auto_event_prompt'), $buttons);
    }

    private function ruleSession(int $user, string $step): ?array
    {
        if (! $this->canManageInChat($user)) {
            return null;
        }
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'rule' && $session['step'] === $step ? $session : null;
    }

    private function beginRule(int $user, string $event): void
    {
        $session = $this->ruleSession($user, 'event');
        if (! $session || ! in_array($event, self::EVENT_KEYS, true) || ($event === 'start' && $session['course'])) {
            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'delay', 'event' => $event]);
        $this->send($user, $this->adminUi($user, 'auto_delay_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), "automation:{$session['course']}.0")],
        ]);
    }

    private function ruleChoice(int $user, string $value): void
    {
        if (($session = $this->ruleSession($user, 'kind')) && in_array($value, self::ACTION_KEYS, true)) {
            if ($value === 'invite' && ! in_array($session['event'], ['purchase', 'enroll'], true)) {
                return;
            }
            if ($value === 'invite' && ! $this->hasBot()) {
                $this->sendBotRequired($user, "automation:{$session['course']}.0");

                return;
            }
            $prompt = $this->adminUi($user, match ($value) {
                'link', 'course', 'form', 'tag', 'invite' => 'auto_val_'.$value,
                default => 'auto_val_message',
            });
            $this->saveSession($user, [...$session, 'step' => 'value', 'kind' => $value]);
            $this->send($user, $prompt);

            return;
        }
        if (($session = $this->ruleSession($user, 'locale')) && ($value === '*' || BotLocale::supports($value))) {
            $this->transaction(function () use ($session, $user, $value): void {
                $this->query(
                    'INSERT INTO bot_automation_rules (store_id, id, event, course_id, delay_minutes, kind, value, locale) VALUES ({{store}}, {{next:automation_rules}}, ?, ?, ?, ?, ?, ?)',
                    [$session['event'], $session['course'], $session['delay'], $session['kind'], $session['value'], $value],
                );
                $this->saveSession($user, null);
            });
            $this->automations($user, $session['course'], 0);
        }
    }

    private function ruleInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'delay') {
            if (! ctype_digit($text) || (int) $text > 525600) {
                $this->send($user, $this->adminUi($user, 'auto_delay_invalid'));

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'kind', 'delay' => (int) $text]);
            $buttons = [];
            foreach (self::ACTION_KEYS as $action) {
                if ($action !== 'invite' || in_array($session['event'], ['purchase', 'enroll'], true)) {
                    $buttons[] = [$this->button($this->adminUi($user, 'action_'.$action), "rule_step:{$action}")];
                }
            }
            $this->send($user, $this->adminUi($user, 'auto_kind_prompt'), $buttons);

            return;
        }
        if ($session['step'] !== 'value') {
            $this->send($user, $this->adminUi($user, 'auto_pick_btn'));

            return;
        }

        if ($session['kind'] === 'invite') {
            $text = $this->validateChat($text);
        }
        $valid = $text !== '' && match ($session['kind']) {
            'link' => BotConfig::https(trim(explode("\n", $text, 2)[0])) && mb_strlen($text) <= 4096,
            'course' => ctype_digit($text) && $this->getCourse((int) $text) !== null,
            'form' => ctype_digit($text) && $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [(int) $text]) !== null,
            'tag' => mb_strlen($text) <= 64,
            default => mb_strlen($text) <= 4096,
        };
        if (! $valid) {
            $this->send($user, $this->adminUi($user, 'auto_val_invalid'));

            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'locale', 'value' => $text]);
        $this->send($user, $this->adminUi($user, 'auto_lang_prompt'), [
            [$this->button($this->adminUi($user, 'btn_all_langs'), 'rule_step:*')],
            ...$this->languageButtons('rule_step:'),
            [$this->button($this->adminUi($user, 'btn_cancel'), "automation:{$session['course']}.0")],
        ]);
    }

    private function ruleInfo(int $user, int $id): void
    {
        $rule = $this->row('SELECT * FROM {{read:automation_rules}} WHERE id = ?', [$id]);
        if (! $rule) {
            return;
        }
        $text = $this->adminUi($user, 'rule_card', [
            'event' => $this->adminUi($user, 'event_'.$rule['event']),
            'action' => $this->adminUi($user, 'action_'.$rule['kind']),
            'delay' => $rule['delay_minutes'],
            'locale' => $rule['locale'] === '*' ? $this->adminUi($user, 'auto_lang_all') : $rule['locale'],
            'value' => mb_strimwidth($rule['value'], 0, 1500, '…'),
        ]);
        $this->send($user, $text, [
            [
                $rule['enabled'] ? $this->button($this->adminUi($user, 'btn_disable'), "rule_off:{$id}") : $this->button($this->adminUi($user, 'btn_enable'), "rule_on:{$id}"),
                $this->button($this->adminUi($user, 'btn_prod_delete'), "rule_del:{$id}"),
            ],
            [$this->button($this->adminUi($user, 'btn_to_rules'), "automation:{$rule['course_id']}.0")],
        ]);
    }

    private function toggleRule(int $user, int $id, bool $enabled): void
    {
        $this->query('UPDATE bot_automation_rules SET enabled = ? WHERE {{store}} = store_id AND id = ?', [(int) $enabled, $id]);
        $this->ruleInfo($user, $id);
    }

    private function confirmRuleDelete(int $user, int $id, bool $confirmed): void
    {
        $rule = $this->row("SELECT * FROM {{read:automation_rules}} WHERE id = ? AND event <> 'broadcast'", [$id]);
        if (! $rule) {
            return;
        }
        if (! $confirmed) {
            $this->send($user, $this->adminUi($user, 'rule_delete_confirm', [
                'event' => $this->adminUi($user, 'event_'.$rule['event']),
                'action' => $this->adminUi($user, 'action_'.$rule['kind']),
            ]), [
                [$this->button($this->adminUi($user, 'btn_confirm_delete'), "rule_del_yes:{$id}")],
                [$this->button($this->adminUi($user, 'btn_cancel_stop'), "rule_info:{$id}")],
            ]);

            return;
        }
        $courseId = (int) $rule['course_id'];
        $this->transaction(function () use ($id): void {
            $this->query('DELETE FROM bot_automation_jobs WHERE {{store}} = store_id AND rule_id = ?', [$id]);
            $this->query("DELETE FROM bot_automation_rules WHERE {{store}} = store_id AND id = ? AND event <> 'broadcast'", [$id]);
        });
        $this->automations($user, $courseId, 0);
    }

    private function broadcasts(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $rules = $this->query(
            "SELECT * FROM {{read:automation_rules}} WHERE event = 'broadcast' ORDER BY id DESC LIMIT ? OFFSET ?",
            [$limit, $page * BotConfig::PAGE],
        )->fetchAll();
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_bc_all'), 'broadcast_scope:all'), $this->button($this->adminUi($user, 'btn_bc_lang'), 'broadcast_scope:lang')],
            [$this->button($this->adminUi($user, 'btn_bc_tag'), 'broadcast_scope:tag'), $this->button($this->adminUi($user, 'btn_bc_course'), 'broadcast_scope:course')],
            [$this->button($this->adminUi($user, 'btn_bc_tariffs'), 'broadcast_scope:tariffs')],
        ];
        $slice = array_slice($rules, 0, BotConfig::PAGE);
        $formIds = [];
        foreach ($slice as $rule) {
            if (($rule['kind'] ?? 'message') === 'form' && ctype_digit((string) $rule['value'])) {
                $formIds[] = (int) $rule['value'];
            }
        }
        $formTitles = [];
        if ($formIds !== []) {
            $placeholders = implode(',', array_fill(0, count($formIds), '?'));
            $formTitles = $this->query("SELECT id, title FROM {{read:forms}} WHERE id IN ({$placeholders})", $formIds)
                ->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($slice as $rule) {
            if (($rule['kind'] ?? 'message') === 'form') {
                $formTitle = $formTitles[(int) $rule['value']] ?? "#{$rule['value']}";
                $title = '📋 '.mb_strimwidth((string) $formTitle, 0, 32, '…');
            } elseif (($rule['kind'] ?? 'message') === 'media') {
                $mediaPayload = json_decode((string) $rule['value'], true) ?: [];
                $mediaText = trim((string) ($mediaPayload['text'] ?? ''));
                $mediaLabel = $this->productMediaLabel($user, (string) ($mediaPayload['media_kind'] ?? ''));
                $title = '📎 '.mb_strimwidth($mediaText !== '' ? preg_replace('/\s+/', ' ', $mediaText) : $mediaLabel, 0, 32, '…');
            } elseif (($rule['kind'] ?? 'message') === 'post') {
                $postPayload = json_decode((string) $rule['value'], true) ?: [];
                $postText = trim((string) ($postPayload['text'] ?? ''));
                $title = '🔗 '.mb_strimwidth($postText !== '' ? preg_replace('/\s+/', ' ', $postText) : 'Post', 0, 32, '…');
            } else {
                $title = mb_strimwidth(preg_replace('/\s+/', ' ', $rule['value']), 0, 35, '…');
            }
            $buttons[] = [$this->button("#{$rule['id']} · {$title}", "broadcast_info:{$rule['id']}")];
        }
        $this->send($user, $this->adminUi($user, 'bc_intro'),
            $this->pages($user, $buttons, 'broadcast:', $page, count($rules) === $limit, [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true));
    }

    private function beginBroadcast(int $user, string $scope): void
    {
        if (! $this->canManageInChat($user) || ! in_array($scope, ['all', 'lang', 'tag', 'course', 'tariffs'], true)) {
            return;
        }
        if ($scope === 'tariffs') {
            $this->openBroadcastTariffPicker($user, [], 0);

            return;
        }
        if ($scope === 'tag') {
            $tags = $this->collectStoreSubscriberTags();
            $this->saveSession($user, ['type' => 'broadcast', 'scope' => 'tag', 'step' => 'filter', 'filter' => '', 'tags' => $tags]);
            $buttons = [];
            if ($tags !== []) {
                $counts = $this->broadcastTagRecipientCounts();
                $tagButtons = [];
                foreach ($tags as $index => $tag) {
                    $count = (int) ($counts[$tag] ?? 0);
                    $tagButtons[] = $this->button("{$tag} ({$count})", "broadcast_tag:{$index}");
                }
                $buttons = array_chunk($tagButtons, 2);
            }
            $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')];
            $prompt = $this->adminUi($user, $tags !== [] ? 'bc_prompt_tag_pick' : 'bc_prompt_tag');
            $this->send($user, $prompt, $buttons);

            return;
        }
        if ($scope === 'lang') {
            $this->openBroadcastLangPicker($user);

            return;
        }
        if ($scope === 'course') {
            $this->openBroadcastCoursePicker($user, 0);

            return;
        }
        if ($scope === 'all') {
            $this->promptBroadcastChoiceStep($user, ['scope' => 'all', 'filter' => '']);

            return;
        }
    }

    private function openBroadcastLangPicker(int $user): void
    {
        $counts = $this->broadcastLangRecipientCounts();
        $this->saveSession($user, ['type' => 'broadcast', 'scope' => 'lang', 'step' => 'filter', 'filter' => '']);
        $buttons = [];
        if ($counts !== []) {
            $langButtons = [];
            foreach ($counts as $lang => $count) {
                $label = BotLocale::NAMES[$lang] ?? $lang;
                $langButtons[] = $this->button("{$label} ({$count})", "broadcast_lang:{$lang}");
            }
            $buttons = array_chunk($langButtons, 2);
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')];
        $prompt = $this->adminUi(
            $user,
            $counts !== [] ? 'bc_prompt_lang_pick' : 'bc_prompt_lang',
            ['codes' => implode(', ', array_keys(BotLocale::NAMES))],
        );
        $this->send($user, $prompt, $buttons);
    }

    /** Count active, unmuted subscribers per supported language for the current store. */
    private function broadcastLangRecipientCounts(): array
    {
        $rows = $this->query(
            "SELECT s.lang, COUNT(*) AS cnt
             FROM {{read:subscribers:s}}
             WHERE s.started_at IS NOT NULL AND s.blocked = 0
               AND s.lang IS NOT NULL
               AND s.lang <> ''
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)
             GROUP BY s.lang
             ORDER BY cnt DESC, s.lang ASC",
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $lang = trim((string) ($row['lang'] ?? ''));
            if (BotLocale::supports($lang)) {
                $counts[$lang] = (int) ($row['cnt'] ?? 0);
            }
        }

        return $counts;
    }

    private function selectBroadcastLang(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user) || ! BotLocale::supports($argument)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast'
            || ($session['scope'] ?? '') !== 'lang'
            || ($session['step'] ?? '') !== 'filter') {
            return;
        }
        $this->promptBroadcastChoiceStep($user, ['scope' => 'lang', 'filter' => $argument]);
    }

    private function openBroadcastCoursePicker(int $user, int $page): void
    {
        $items = $this->collectBroadcastCourseTargets();
        $this->saveSession($user, ['type' => 'broadcast', 'scope' => 'course', 'step' => 'filter', 'filter' => '']);
        if ($items === []) {
            $this->send($user, $this->adminUi($user, 'bc_prompt_course'), [
                [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
            ]);

            return;
        }
        $maxPage = max(0, (int) ceil(count($items) / BotConfig::PAGE) - 1);
        $page = max(0, min($page, $maxPage));
        $slice = array_slice($items, $page * BotConfig::PAGE, BotConfig::PAGE);
        $buttons = [];
        foreach ($slice as $item) {
            $prefix = $item['kind'] === 'product' ? 'p' : 'c';
            $icon = $item['kind'] === 'product' ? '📦 ' : '🎓 ';
            $label = $icon.mb_strimwidth($item['title'], 0, 32, '…')." ({$item['count']})";
            $buttons[] = [$this->button($label, "broadcast_course:{$prefix}{$item['id']}")];
        }
        if ($page > 0 || $page < $maxPage) {
            $nav = [];
            if ($page > 0) {
                $nav[] = $this->button('◀️', 'broadcast_course:page_'.($page - 1));
            }
            if ($page < $maxPage) {
                $nav[] = $this->button('▶️', 'broadcast_course:page_'.($page + 1));
            }
            $buttons[] = $nav;
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')];
        $this->send($user, $this->adminUi($user, 'bc_prompt_course_pick'), $buttons);
    }

    /** Collect products and standalone courses available in the store with active student counts. */
    private function collectBroadcastCourseTargets(): array
    {
        $products = $this->query('SELECT id, title FROM {{read:products}} ORDER BY id DESC')->fetchAll();
        $courses = $this->query(
            'SELECT c.id, c.title
             FROM {{read:courses:c}}
             WHERE c.product_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM {{read:product_resources:pr}} WHERE pr.course_id = c.id)
             ORDER BY c.id DESC',
        )->fetchAll();

        $productCounts = $products !== [] ? $this->broadcastProductRecipientCounts() : [];
        $courseCounts = $courses !== [] ? $this->broadcastCourseRecipientCounts() : [];
        $items = [];
        foreach ($products as $product) {
            $id = (int) $product['id'];
            $items[] = ['kind' => 'product', 'id' => $id, 'title' => (string) $product['title'], 'count' => (int) ($productCounts[$id] ?? 0)];
        }
        foreach ($courses as $course) {
            $id = (int) $course['id'];
            $items[] = ['kind' => 'course', 'id' => $id, 'title' => (string) $course['title'], 'count' => (int) ($courseCounts[$id] ?? 0)];
        }

        return $items;
    }

    private function broadcastProductRecipientCounts(): array
    {
        $rows = $this->query(
            'SELECT r.product_id, COUNT(DISTINCT s.user_id) AS cnt
             FROM (
                 SELECT ps.product_id AS product_id, ps.user_id AS user_id
                 FROM {{read:product_subscriptions:ps}}
                 WHERE ps.revoked = 0 AND (ps.expires_at IS NULL OR ps.expires_at > ?)
                 UNION ALL
                 SELECT pr.product_id AS product_id, a.user_id AS user_id
                 FROM {{read:product_resources:pr}}
                 JOIN {{read:active_access:a}} ON a.course_id = pr.course_id
                 UNION ALL
                 SELECT c.product_id AS product_id, a.user_id AS user_id
                 FROM {{read:courses:c}}
                 JOIN {{read:active_access:a}} ON a.course_id = c.id
                 WHERE c.product_id IS NOT NULL
             ) r
             JOIN {{read:subscribers:s}} ON s.user_id = r.user_id
             WHERE s.started_at IS NOT NULL AND s.blocked = 0
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)
             GROUP BY r.product_id',
            [time()],
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['product_id']] = (int) ($row['cnt'] ?? 0);
        }

        return $counts;
    }

    private function broadcastCourseRecipientCounts(): array
    {
        $rows = $this->query(
            'SELECT a.course_id, COUNT(DISTINCT s.user_id) AS cnt
             FROM {{read:active_access:a}}
             JOIN {{read:subscribers:s}} ON s.user_id = a.user_id
             WHERE s.started_at IS NOT NULL AND s.blocked = 0
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)
             GROUP BY a.course_id',
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['course_id']] = (int) ($row['cnt'] ?? 0);
        }

        return $counts;
    }

    private function selectBroadcastCourse(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast'
            || ($session['scope'] ?? '') !== 'course'
            || ($session['step'] ?? '') !== 'filter') {
            return;
        }
        if (preg_match('/^page_([0-9]{1,7})$/D', $argument, $match)) {
            $this->openBroadcastCoursePicker($user, (int) $match[1]);

            return;
        }
        if (! preg_match('/^([pc])([1-9][0-9]{0,17})$/D', $argument, $match)) {
            return;
        }
        $kind = $match[1] === 'p' ? 'product' : 'course';
        $targetId = (int) $match[2];
        $record = $kind === 'product' ? $this->getProduct($targetId) : $this->getCourse($targetId);
        if (! $record) {
            return;
        }
        $this->promptBroadcastChoiceStep($user, [
            'scope' => $kind,
            'filter' => (string) $targetId,
            'label' => (string) $record['title'],
        ]);
    }

    private function openBroadcastTariffPicker(int $user, array $tariffIds, int $page, ?string $notice = null): void
    {
        $selectedIds = $this->normalizeTariffIds($tariffIds);
        $this->saveSession($user, [
            'type' => 'broadcast',
            'scope' => 'tariffs',
            'step' => 'filter',
            'filter' => '',
            'tariff_ids' => $selectedIds,
            'page' => $page,
        ]);
        $header = $this->adminUi($user, 'bc_prompt_tariffs_pick');
        $this->renderPromoTariffPicker(
            user: $user,
            page: $page,
            selected: array_flip($selectedIds),
            header: $notice !== null ? $notice."\n\n".$header : $header,
            togglePrefix: 'broadcast_tariff:t',
            pagePrefix: 'broadcast_tariff:p',
            allAction: null,
            confirmAction: 'broadcast_tariff:done',
            backLabel: $this->adminUi($user, 'btn_cancel'),
            backAction: 'broadcast:0',
            emptyKey: 'bc_tariffs_empty',
            counts: $this->broadcastTariffRecipientCounts(),
        );
    }

    /** Count active, unmuted subscribers per tariff plan for the current store. */
    private function broadcastTariffRecipientCounts(): array
    {
        $rows = $this->query(
            'SELECT ps.tariff_id, COUNT(DISTINCT s.user_id) AS cnt
             FROM {{read:product_subscriptions:ps}}
             JOIN {{read:subscribers:s}} ON s.user_id = ps.user_id
             WHERE ps.tariff_id IS NOT NULL
               AND ps.revoked = 0
               AND (ps.expires_at IS NULL OR ps.expires_at > ?)
               AND s.started_at IS NOT NULL AND s.blocked = 0
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)
             GROUP BY ps.tariff_id',
            [time()],
        )->fetchAll();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['tariff_id']] = (int) ($row['cnt'] ?? 0);
        }

        return $counts;
    }

    private function handleBroadcastTariffAction(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast'
            || ($session['scope'] ?? '') !== 'tariffs'
            || ($session['step'] ?? '') !== 'filter') {
            return;
        }
        $current = $this->normalizeTariffIds($session['tariff_ids'] ?? []);
        $page = max(0, (int) ($session['page'] ?? 0));

        if ($argument === 'done') {
            if ($current === []) {
                $this->openBroadcastTariffPicker($user, [], $page, $this->adminUi($user, 'bc_tariffs_need_pick'));

                return;
            }
            $this->promptBroadcastChoiceStep($user, ['scope' => 'tariffs', 'filter' => implode(',', $current)]);

            return;
        }
        if (preg_match('/^p([0-9]{1,6})$/D', $argument, $match)) {
            $this->openBroadcastTariffPicker($user, $current, (int) $match[1]);

            return;
        }
        if (preg_match('/^t([1-9][0-9]{0,17})\.([0-9]{1,6})$/D', $argument, $match)) {
            $tariffId = (int) $match[1];
            $targetPage = (int) $match[2];
            if (! $this->getTariff($tariffId)) {
                return;
            }
            $updated = in_array($tariffId, $current, true)
                ? array_values(array_filter($current, static fn (int $tid): bool => $tid !== $tariffId))
                : [...$current, $tariffId];
            $this->openBroadcastTariffPicker($user, $updated, $targetPage);
        }
    }

    /** Normalize positive unique sorted tariff IDs from an array or comma-separated filter string. */
    private function normalizeTariffIds(mixed $ids): array
    {
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        if (! is_array($ids)) {
            return [];
        }
        $clean = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $tid): bool => $tid > 0,
        )));
        sort($clean);

        return $clean;
    }

    private function broadcastTariffsLabel(array $tariffIds): string
    {
        if ($tariffIds === []) {
            return '—';
        }
        $placeholders = implode(', ', array_fill(0, count($tariffIds), '?'));
        $rows = $this->query(
            "SELECT t.title, p.title AS product_title
             FROM {{read:tariffs:t}}
             JOIN {{read:products:p}} ON p.id = t.product_id
             WHERE t.id IN ({$placeholders})
             ORDER BY p.id DESC, t.sort_order ASC, t.id DESC",
            $tariffIds,
        )->fetchAll();
        if ($rows === []) {
            return '—';
        }
        $multiProduct = (int) ($this->row('SELECT COUNT(DISTINCT product_id) AS cnt FROM {{read:tariffs}}')['cnt'] ?? 0) > 1;
        $titles = array_map(
            static fn (array $r): string => $multiProduct ? $r['product_title'].' · '.$r['title'] : $r['title'],
            $rows,
        );

        return mb_strimwidth(implode(', ', $titles), 0, 140, '…');
    }

    /** Count active, unmuted subscribers per tag for the current store. */
    private function broadcastTagRecipientCounts(): array
    {
        $rows = $this->query(
            'SELECT t.tag, COUNT(DISTINCT s.user_id) AS cnt
             FROM {{read:subscriber_tags:t}}
             JOIN {{read:subscribers:s}} ON s.user_id = t.user_id
             WHERE s.started_at IS NOT NULL AND s.blocked = 0
               AND NOT EXISTS (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)
             GROUP BY t.tag',
        )->fetchAll();
        $counts = [];
        foreach ($rows as $row) {
            $tag = trim((string) ($row['tag'] ?? ''));
            if ($tag !== '') {
                $counts[$tag] = (int) ($row['cnt'] ?? 0);
            }
        }

        return $counts;
    }

    private function selectBroadcastTag(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user) || ! ctype_digit($argument)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast'
            || ($session['scope'] ?? '') !== 'tag'
            || ($session['step'] ?? '') !== 'filter') {
            return;
        }
        $index = (int) $argument;
        $tags = $session['tags'] ?? [];
        $tag = is_array($tags) && isset($tags[$index]) ? trim((string) $tags[$index]) : '';
        if ($tag === '') {
            return;
        }
        $this->promptBroadcastChoiceStep($user, ['scope' => 'tag', 'filter' => $tag]);
    }

    private function broadcastAudienceHeader(int $user, array $session): string
    {
        $scope = (string) ($session['scope'] ?? 'all');
        $filter = (string) ($session['filter'] ?? '');
        $label = trim((string) ($session['label'] ?? ''));

        if ($scope === 'tag') {
            return $this->adminUi($user, 'bc_audience_tag', [
                'tag' => $filter,
                'count' => $this->broadcastRecipientCount('tag', $filter),
            ]);
        }
        if ($scope === 'lang') {
            return $this->adminUi($user, 'bc_audience_lang', [
                'language' => BotLocale::NAMES[$filter] ?? $filter,
                'count' => $this->broadcastRecipientCount('lang', $filter),
            ]);
        }
        if ($scope === 'tariffs') {
            return $this->adminUi($user, 'bc_audience_tariffs', [
                'titles' => $this->broadcastTariffsLabel($this->normalizeTariffIds($filter)),
                'count' => $this->broadcastRecipientCount('tariffs', $filter),
            ]);
        }
        if ($scope === 'product' || $scope === 'course') {
            if ($label === '') {
                $record = $scope === 'product' ? $this->getProduct((int) $filter) : $this->getCourse((int) $filter);
                $label = (string) ($record['title'] ?? "#{$filter}");
            }

            return $this->adminUi($user, 'bc_audience_course', [
                'title' => $label,
                'count' => $this->broadcastRecipientCount($scope, $filter),
            ]);
        }

        return $this->adminUi($user, 'bc_audience_all', [
            'count' => $this->broadcastRecipientCount('all', ''),
        ]);
    }

    private function promptBroadcastChoiceStep(int $user, array $session): void
    {
        $scope = (string) ($session['scope'] ?? 'all');
        $filter = (string) ($session['filter'] ?? '');
        $label = trim((string) ($session['label'] ?? ''));

        $nextSession = [
            'type' => 'broadcast',
            'scope' => $scope,
            'filter' => $filter,
            'step' => 'choice',
            'kind' => 'message',
        ];
        if ($label !== '') {
            $nextSession['label'] = $label;
        }
        $this->saveSession($user, $nextSession);

        $header = $this->broadcastAudienceHeader($user, $nextSession);
        $this->send($user, $header."\n\n".$this->adminUi($user, 'bc_choose_format'), [
            [$this->button($this->adminUi($user, 'btn_bc_type_message'), 'broadcast_form:text'), $this->button($this->adminUi($user, 'btn_bc_type_form'), 'broadcast_form:list')],
            [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
        ]);
    }

    private function promptBroadcastTextStep(int $user, array $session): void
    {
        $scope = (string) ($session['scope'] ?? 'all');
        $filter = (string) ($session['filter'] ?? '');
        $label = trim((string) ($session['label'] ?? ''));
        $mediaKind = trim((string) ($session['media_kind'] ?? ''));
        $fileId = trim((string) ($session['file_id'] ?? ''));
        $hasMedia = $mediaKind !== '' && $fileId !== '';

        $buttons = $this->normalizeBroadcastButtons($session['buttons'] ?? []);
        $nextSession = [
            'type' => 'broadcast',
            'scope' => $scope,
            'filter' => $filter,
            'step' => 'text',
            'kind' => 'message',
        ];
        if ($label !== '') {
            $nextSession['label'] = $label;
        }
        if ($hasMedia) {
            $nextSession['media_kind'] = $mediaKind;
            $nextSession['file_id'] = $fileId;
        }
        if ($buttons !== []) {
            $nextSession['buttons'] = $buttons;
        }
        $this->saveSession($user, $nextSession);

        $text = $this->broadcastAudienceHeader($user, $nextSession);

        if ($hasMedia) {
            $text .= "\n\n".$this->adminUi($user, 'bc_media_attached', [
                'media' => $this->productMediaLabel($user, $mediaKind),
            ]);
            $rows = [
                [$this->button($this->adminUi($user, 'btn_bc_skip_text'), 'broadcast_media:skip_text')],
                [$this->button($this->adminUi($user, 'btn_bc_del_media'), 'broadcast_media:del')],
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_form:choice'), $this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
            ];
        } else {
            $text .= "\n\n".$this->adminUi($user, 'bc_prompt_msg_body');
            $rows = [
                [$this->button($this->adminUi($user, 'btn_bc_attach_media'), 'broadcast_media:add')],
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_form:choice'), $this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
            ];
        }

        $this->send($user, $text, $rows);
    }

    private function handleBroadcastMediaAction(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast') {
            return;
        }
        $step = (string) ($session['step'] ?? '');

        if (($argument === 'add' && $step === 'text')
            || ($argument === 'add_from_confirm' && $step === 'confirm' && in_array($session['kind'] ?? '', ['message', 'post'], true))) {
            if ($this->control !== null && ! $this->hasBot()) {
                $this->sendBotRequired($user, 'broadcast:0');

                return;
            }
            $next = [...$session, 'step' => 'media'];
            if ($argument === 'add_from_confirm') {
                $next['pending_text'] = $this->extractBroadcastDraftText($session);
            } else {
                unset($next['pending_text']);
            }
            $this->saveSession($user, $next);
            $this->send($user, $this->adminUi($user, 'bc_media_prompt'), [
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_media:back')],
                [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
            ]);

            return;
        }
        if ($argument === 'back' && in_array($step, ['media', 'text'], true)) {
            $pendingText = trim((string) ($session['pending_text'] ?? ''));
            unset($session['pending_text']);
            if ($step === 'media' && ($pendingText !== '' || $this->normalizeBroadcastButtons($session['buttons'] ?? []) !== [])) {
                if ($pendingText !== '') {
                    $this->showBroadcastConfirmFromSession($user, $session, $pendingText);

                    return;
                }
            }
            $this->promptBroadcastTextStep($user, $session);

            return;
        }
        if ($argument === 'del' && in_array($step, ['text', 'confirm'], true)) {
            $body = $step === 'confirm' ? trim($this->extractBroadcastDraftText($session)) : '';
            unset($session['media_kind'], $session['file_id']);
            if ($step === 'confirm' && $body !== '') {
                $this->showBroadcastConfirmFromSession($user, $session, $body);

                return;
            }
            $this->promptBroadcastTextStep($user, $session);

            return;
        }
        if ($argument === 'skip_text' && $step === 'text') {
            $mediaKind = trim((string) ($session['media_kind'] ?? ''));
            $fileId = trim((string) ($session['file_id'] ?? ''));
            if ($mediaKind === '' || $fileId === '') {
                return;
            }
            $this->showBroadcastConfirmFromSession($user, $session, '');

            return;
        }
        if ($argument === 'preview' && $step === 'confirm' && in_array($session['kind'] ?? '', ['media', 'post'], true)) {
            $payload = json_decode((string) ($session['value'] ?? ''), true) ?: [];
            $mediaKind = (string) ($payload['media_kind'] ?? '');
            $fileId = (string) ($payload['file_id'] ?? '');
            $body = (string) ($payload['text'] ?? '');
            $urlRows = $this->buildBroadcastUrlKeyboard($this->normalizeBroadcastButtons($payload['buttons'] ?? []));
            $backRow = [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_media:back_confirm')];
            if ($mediaKind !== '' && $fileId !== '') {
                if ($body !== '' && ($mediaKind === 'video_note' || mb_strlen($body) > 1000)) {
                    $this->sendPreviewMaterial($user, $mediaKind, $fileId, '', []);
                    $this->send($user, $body, [...$urlRows, $backRow], boldHeading: false);

                    return;
                }
                $this->sendPreviewMaterial($user, $mediaKind, $fileId, $body, [...$urlRows, $backRow]);

                return;
            }
            $this->send($user, $body, [...$urlRows, $backRow], boldHeading: false);

            return;
        }
        if ($argument === 'edit_text' && $step === 'confirm') {
            $this->promptBroadcastTextStep($user, $session);

            return;
        }
        if ($argument === 'back_confirm' && $step === 'confirm') {
            $this->showBroadcastConfirmFromSession($user, $session);
        }
    }

    private function handleBroadcastButtonAction(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast') {
            return;
        }
        $buttons = $this->normalizeBroadcastButtons($session['buttons'] ?? []);

        if ($argument === 'menu') {
            $this->openBroadcastButtonsMenu($user, $session);

            return;
        }
        if ($argument === 'back') {
            $this->showBroadcastConfirmFromSession($user, $session);

            return;
        }
        if ($argument === 'add') {
            if (count($buttons) >= 3) {
                $this->answerCallbackAlert($this->adminUi($user, 'bc_btn_limit'), true);

                return;
            }
            $next = [...$session, 'step' => 'btn_text'];
            unset($next['btn_draft']);
            $this->saveSession($user, $next);
            $this->send($user, $this->adminUi($user, 'bc_btn_text_prompt', ['num' => count($buttons) + 1]), [
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:menu')],
            ]);

            return;
        }
        if (preg_match('/^del_([0-2])$/D', $argument, $match)) {
            $idx = (int) $match[1];
            if (isset($buttons[$idx])) {
                array_splice($buttons, $idx, 1);
                $session['buttons'] = $buttons;
            }
            $this->openBroadcastButtonsMenu($user, $session);

            return;
        }
        if (preg_match('/^cycle_([0-2])$/D', $argument, $match)) {
            $idx = (int) $match[1];
            if (isset($buttons[$idx])) {
                $order = [null, 'primary', 'success', 'danger'];
                $current = $buttons[$idx]['style'] ?? null;
                $pos = array_search($current, $order, true);
                $buttons[$idx]['style'] = $order[(($pos === false ? 0 : $pos) + 1) % count($order)];
                $session['buttons'] = $buttons;
            }
            $this->openBroadcastButtonsMenu($user, $session);

            return;
        }
        if (preg_match('/^color_(default|primary|success|danger)$/D', $argument, $match)
            && ($session['step'] ?? '') === 'btn_color') {
            $draft = $session['btn_draft'] ?? null;
            if (! is_array($draft) || trim((string) ($draft['text'] ?? '')) === '' || trim((string) ($draft['url'] ?? '')) === '') {
                $this->openBroadcastButtonsMenu($user, $session);

                return;
            }
            if (count($buttons) >= 3) {
                $this->answerCallbackAlert($this->adminUi($user, 'bc_btn_limit'), true);
                $this->openBroadcastButtonsMenu($user, $session);

                return;
            }
            $style = $match[1] === 'default' ? null : $match[1];
            $buttons[] = ['text' => (string) $draft['text'], 'url' => (string) $draft['url'], 'style' => $style];
            $session['buttons'] = $buttons;
            unset($session['btn_draft']);
            $this->openBroadcastButtonsMenu($user, $session);
        }
    }

    private function openBroadcastButtonsMenu(int $user, array $session): void
    {
        $buttons = $this->normalizeBroadcastButtons($session['buttons'] ?? []);
        $saved = [...$session, 'step' => 'btn_menu', 'buttons' => $buttons];
        unset($saved['btn_draft']);
        $this->saveSession($user, $saved);

        $text = $this->adminUi($user, 'bc_btn_menu_title', ['count' => count($buttons)]);
        $keyboard = [];
        if ($buttons === []) {
            $text .= "\n\n".$this->adminUi($user, 'bc_btn_empty');
        } else {
            foreach ($buttons as $index => $btn) {
                $num = $index + 1;
                $style = $btn['style'] ?? null;
                $emoji = $this->broadcastColorEmoji($style);
                $text .= "\n\n{$num}. {$emoji} {$btn['text']}\n{$btn['url']}";
                $keyboard[] = [
                    $this->button($this->adminUi($user, 'btn_bc_btn_color').': '.$emoji, "broadcast_btn:cycle_{$index}", $style),
                    $this->button($this->adminUi($user, 'btn_bc_btn_del'), "broadcast_btn:del_{$index}"),
                ];
            }
        }
        if (count($buttons) < 3) {
            $keyboard[] = [$this->button($this->adminUi($user, 'btn_bc_btn_add'), 'broadcast_btn:add')];
        }
        $keyboard[] = [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:back')];

        $this->send($user, $text, $keyboard);
    }

    private function broadcastColorEmoji(?string $style): string
    {
        return match ($style) {
            'primary' => '🔵',
            'success' => '🟢',
            'danger' => '🔴',
            default => '⚪',
        };
    }

    private function normalizeBroadcastButtons(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $normalized = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['text'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            if ($label === '' || $url === '' || ! BotConfig::https($url)) {
                continue;
            }
            $style = in_array($item['style'] ?? null, ['primary', 'success', 'danger'], true) ? $item['style'] : null;
            $normalized[] = ['text' => $label, 'url' => $url, 'style' => $style];
            if (count($normalized) >= 3) {
                break;
            }
        }

        return $normalized;
    }

    private function buildBroadcastUrlKeyboard(array $buttons): array
    {
        $rows = [];
        foreach ($buttons as $item) {
            $btn = ['text' => $item['text'], 'url' => $item['url']];
            if (in_array($item['style'] ?? null, ['primary', 'success', 'danger'], true)) {
                $btn['style'] = $item['style'];
            }
            $rows[] = [$btn];
        }

        return $rows;
    }

    private function extractBroadcastDraftText(array $session): string
    {
        $kind = (string) ($session['kind'] ?? 'message');
        $raw = (string) ($session['value'] ?? '');
        if (in_array($kind, ['media', 'post'], true)) {
            $payload = json_decode($raw, true);
            if (is_array($payload)) {
                return (string) ($payload['text'] ?? '');
            }
        }

        return $raw;
    }

    private function showBroadcastConfirmFromSession(int $user, array $session, ?string $textOverride = null): void
    {
        $buttons = $this->normalizeBroadcastButtons($session['buttons'] ?? []);
        $mediaKind = trim((string) ($session['media_kind'] ?? ''));
        $fileId = trim((string) ($session['file_id'] ?? ''));
        $text = $textOverride ?? $this->extractBroadcastDraftText($session);

        if ($mediaKind !== '' && $fileId !== '') {
            $value = json_encode([
                'media_kind' => $mediaKind,
                'file_id' => $fileId,
                'text' => $text,
                'buttons' => $buttons,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->showBroadcastConfirmPreview($user, $session, 'media', $value, $mediaKind, $fileId, $text, $buttons);

            return;
        }
        if ($buttons !== []) {
            $value = json_encode([
                'text' => $text,
                'buttons' => $buttons,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->showBroadcastConfirmPreview($user, $session, 'post', $value, null, null, $text, $buttons);

            return;
        }
        $this->showBroadcastConfirmPreview($user, $session, 'message', $text);
    }

    private function showBroadcastConfirmPreview(
        int $user,
        array $session,
        string $kind,
        string $value,
        ?string $mediaKind = null,
        ?string $fileId = null,
        string $captionText = '',
        array $buttons = [],
    ): void {
        [$audience, $params] = $this->broadcastAudience($session['scope'], $session['filter']);
        $count = (int) $this->query("SELECT COUNT(*) FROM ({$audience}) recipients", $params)->fetchColumn();
        $nonce = bin2hex(random_bytes(8));
        $saved = [...$session, 'step' => 'confirm', 'kind' => $kind, 'value' => $value, 'nonce' => $nonce];
        unset($saved['pending_text'], $saved['btn_draft']);
        if ($kind === 'media' && $mediaKind !== null && $fileId !== null) {
            $saved['media_kind'] = $mediaKind;
            $saved['file_id'] = $fileId;
        } else {
            unset($saved['media_kind'], $saved['file_id']);
        }
        if ($buttons !== []) {
            $saved['buttons'] = $buttons;
        } else {
            unset($saved['buttons']);
        }
        $this->saveSession($user, $saved);

        $buttonsSummary = '';
        $btnCount = count($buttons);
        if ($btnCount > 0) {
            $buttonsSummary = "\n\n".$this->adminUi($user, 'bc_buttons_summary_hdr', ['count' => $btnCount]);
            foreach ($buttons as $idx => $item) {
                $emoji = $this->broadcastColorEmoji($item['style'] ?? null);
                $buttonsSummary .= "\n".($idx + 1).". {$emoji} {$item['text']} → {$item['url']}";
            }
        }
        $buttonsMenuBtn = $this->button($this->adminUi($user, 'btn_bc_buttons', ['count' => $btnCount]), 'broadcast_btn:menu');

        if ($kind === 'media' && $mediaKind !== null) {
            $preview = trim($captionText) !== ''
                ? mb_strimwidth($captionText, 0, 2200, '…')
                : $this->adminUi($user, 'bc_media_no_text');
            $this->send($user, $this->adminUi($user, 'bc_media_preview', [
                'count' => $count,
                'media' => $this->productMediaLabel($user, $mediaKind),
                'preview' => $preview,
            ]).$buttonsSummary, [
                [$this->button($this->adminUi($user, 'btn_bc_enqueue'), "broadcast_send:{$nonce}")],
                [$this->button($this->adminUi($user, 'btn_prod_preview'), 'broadcast_media:preview'), $this->button($this->adminUi($user, 'btn_bc_edit_text'), 'broadcast_media:edit_text')],
                [$buttonsMenuBtn, $this->button($this->adminUi($user, 'btn_bc_del_media'), 'broadcast_media:del')],
                [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
            ]);

            return;
        }

        $bodyText = $kind === 'post' ? $captionText : $value;
        $preview = mb_strimwidth($bodyText, 0, 2200, '…');
        $row3 = $btnCount > 0
            ? [$buttonsMenuBtn, $this->button($this->adminUi($user, 'btn_prod_preview'), 'broadcast_media:preview')]
            : [$buttonsMenuBtn];
        $this->send($user, $this->adminUi($user, 'bc_preview', ['count' => $count, 'preview' => $preview]).$buttonsSummary, [
            [$this->button($this->adminUi($user, 'btn_bc_enqueue'), "broadcast_send:{$nonce}")],
            [$this->button($this->adminUi($user, 'btn_bc_edit_text'), 'broadcast_media:edit_text'), $this->button($this->adminUi($user, 'btn_bc_attach_media'), 'broadcast_media:add_from_confirm')],
            $row3,
            [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
        ]);
    }

    private function broadcastRecipientCount(string $scope, string $filter): int
    {
        [$audience, $params] = $this->broadcastAudience($scope, $filter);

        return (int) $this->query("SELECT COUNT(*) FROM ({$audience}) recipients", $params)->fetchColumn();
    }

    private function handleBroadcastFormAction(int $user, string $argument): void
    {
        if (! $this->canManageInChat($user)) {
            return;
        }
        $session = $this->adminSessionData($user);
        if (($session['type'] ?? '') !== 'broadcast' || ! in_array($session['step'] ?? '', ['choice', 'text', 'confirm'], true)) {
            return;
        }
        if ($argument === 'choice') {
            $this->promptBroadcastChoiceStep($user, $session);

            return;
        }
        if ($argument === 'text') {
            $this->promptBroadcastTextStep($user, $session);

            return;
        }
        if ($argument === 'list') {
            $this->openBroadcastFormPicker($user, $session, 0);

            return;
        }
        if (preg_match('/^p([0-9]{1,7})$/D', $argument, $match)) {
            $this->openBroadcastFormPicker($user, $session, (int) $match[1]);

            return;
        }
        if (ctype_digit($argument)) {
            $this->selectBroadcastForm($user, $session, (int) $argument);
        }
    }

    private function openBroadcastFormPicker(int $user, array $session, int $page): void
    {
        $forms = $this->query(
            'SELECT f.id, f.title, COUNT(q.id) AS questions
             FROM {{read:forms:f}}
             JOIN {{read:form_questions:q}} ON q.form_id = f.id
             WHERE f.enabled = 1
             GROUP BY f.id, f.title
             ORDER BY f.id DESC',
        )->fetchAll();
        if ($forms === []) {
            $this->answerCallbackAlert($this->adminUi($user, 'bc_no_forms'), true);

            return;
        }
        $maxPage = max(0, (int) ceil(count($forms) / BotConfig::PAGE) - 1);
        $page = max(0, min($page, $maxPage));
        $slice = array_slice($forms, $page * BotConfig::PAGE, BotConfig::PAGE);
        $buttons = [];
        foreach ($slice as $form) {
            $buttons[] = [$this->button("📋 {$form['title']} ({$form['questions']})", "broadcast_form:{$form['id']}")];
        }
        if ($page > 0 || $page < $maxPage) {
            $nav = [];
            if ($page > 0) {
                $nav[] = $this->button('◀️', 'broadcast_form:p'.($page - 1));
            }
            if ($page < $maxPage) {
                $nav[] = $this->button('▶️', 'broadcast_form:p'.($page + 1));
            }
            $buttons[] = $nav;
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_bc_write_msg'), 'broadcast_form:text')];
        $buttons[] = [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_form:choice'), $this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')];
        $nextSession = [
            'type' => 'broadcast',
            'scope' => $session['scope'],
            'filter' => $session['filter'] ?? '',
            'step' => 'choice',
            'kind' => 'message',
        ];
        if (! empty($session['label'])) {
            $nextSession['label'] = $session['label'];
        }
        $this->saveSession($user, $nextSession);
        $this->send($user, $this->adminUi($user, 'bc_form_pick'), $buttons);
    }

    private function selectBroadcastForm(int $user, array $session, int $formId): void
    {
        $form = $this->row('SELECT id, title FROM {{read:forms}} WHERE id = ? AND enabled = 1', [$formId]);
        $questions = $form ? (int) $this->query('SELECT COUNT(*) FROM {{read:form_questions}} WHERE form_id = ?', [$formId])->fetchColumn() : 0;
        if (! $form || $questions === 0) {
            $this->answerCallbackAlert($this->adminUi($user, 'bc_no_forms'), true);

            return;
        }
        [$audience, $params] = $this->broadcastAudience($session['scope'], $session['filter'] ?? '');
        $count = (int) $this->query("SELECT COUNT(*) FROM ({$audience}) recipients", $params)->fetchColumn();
        $nonce = bin2hex(random_bytes(8));
        $this->saveSession($user, [
            'type' => 'broadcast',
            'scope' => $session['scope'],
            'filter' => $session['filter'] ?? '',
            'step' => 'confirm',
            'kind' => 'form',
            'value' => (string) $formId,
            'nonce' => $nonce,
        ]);
        $this->send($user, $this->adminUi($user, 'bc_form_preview', [
            'count' => $count,
            'title' => $form['title'],
            'questions' => $questions,
        ]), [
            [$this->button($this->adminUi($user, 'btn_bc_enqueue'), "broadcast_send:{$nonce}")],
            [$this->button($this->adminUi($user, 'btn_bc_pick_form'), 'broadcast_form:list'), $this->button($this->adminUi($user, 'btn_bc_write_msg'), 'broadcast_form:text')],
            [$this->button($this->adminUi($user, 'btn_cancel'), 'broadcast:0')],
        ]);
    }

    private function broadcastInput(int $user, array $session, string $text, ?array $content = null): void
    {
        if ($session['step'] === 'filter') {
            if ($session['scope'] === 'tariffs') {
                $this->send($user, $this->adminUi($user, 'promo_tariffs_use_buttons'));

                return;
            }
            $value = $session['scope'] === 'tag' ? trim($text) : $text;
            $valid = match ($session['scope']) {
                'lang' => BotLocale::supports($value),
                'course' => ctype_digit($value) && $this->getCourse((int) $value) !== null,
                default => $value !== '' && mb_strlen($value) <= 64,
            };
            if (! $valid) {
                $this->send($user, $this->adminUi($user, 'bc_filter_invalid'));

                return;
            }
            $this->promptBroadcastChoiceStep($user, ['scope' => $session['scope'], 'filter' => $value]);

            return;
        }
        if ($session['step'] === 'choice') {
            $this->send($user, $this->adminUi($user, 'bc_choose_format_invalid'));

            return;
        }
        if ($session['step'] === 'btn_text') {
            if ($text === '' || mb_strlen($text) > 64 || str_contains($text, "\n")) {
                $this->send($user, $this->adminUi($user, 'bc_btn_text_invalid'), [
                    [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:menu')],
                ]);

                return;
            }
            $num = count($this->normalizeBroadcastButtons($session['buttons'] ?? [])) + 1;
            $this->saveSession($user, [...$session, 'step' => 'btn_url', 'btn_draft' => ['text' => $text]]);
            $this->send($user, $this->adminUi($user, 'bc_btn_url_prompt', ['num' => $num, 'text' => $text]), [
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:menu')],
            ]);

            return;
        }
        if ($session['step'] === 'btn_url') {
            $url = trim($text);
            if (! BotConfig::https($url) || mb_strlen($url) > 512) {
                $this->send($user, $this->adminUi($user, 'bc_btn_url_invalid'), [
                    [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:menu')],
                ]);

                return;
            }
            $draft = [...($session['btn_draft'] ?? []), 'url' => $url];
            $num = count($this->normalizeBroadcastButtons($session['buttons'] ?? [])) + 1;
            $this->saveSession($user, [...$session, 'step' => 'btn_color', 'btn_draft' => $draft]);
            $this->send($user, $this->adminUi($user, 'bc_btn_color_prompt', ['num' => $num, 'text' => (string) ($draft['text'] ?? '')]), [
                [$this->button($this->adminUi($user, 'bc_color_primary'), 'broadcast_btn:color_primary', 'primary'), $this->button($this->adminUi($user, 'bc_color_success'), 'broadcast_btn:color_success', 'success')],
                [$this->button($this->adminUi($user, 'bc_color_danger'), 'broadcast_btn:color_danger', 'danger'), $this->button($this->adminUi($user, 'bc_color_default'), 'broadcast_btn:color_default')],
                [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_btn:menu')],
            ]);

            return;
        }
        if ($session['step'] === 'media') {
            if ($content === null || $content[0] === 'text' || ! is_string($content[1]) || $content[1] === '') {
                $this->send($user, $this->adminUi($user, 'prod_media_invalid'), [
                    [$this->button($this->adminUi($user, 'btn_back'), 'broadcast_media:back')],
                ]);

                return;
            }
            [$mediaKind, $fileId, $caption] = $content;
            $captionText = trim((string) $caption);
            if ($captionText === '') {
                $captionText = trim((string) ($session['pending_text'] ?? ''));
            }
            unset($session['pending_text']);
            if ($captionText !== '' && mb_strlen($captionText) <= 4096) {
                $this->showBroadcastConfirmFromSession($user, [...$session, 'media_kind' => $mediaKind, 'file_id' => $fileId], $captionText);

                return;
            }
            $this->promptBroadcastTextStep($user, [...$session, 'media_kind' => $mediaKind, 'file_id' => $fileId]);

            return;
        }
        if ($session['step'] !== 'text') {
            $this->send($user, $this->adminUi($user, 'bc_confirm_btn'));

            return;
        }
        if ($content !== null && $content[0] !== 'text' && is_string($content[1]) && $content[1] !== '') {
            [$mediaKind, $fileId, $caption] = $content;
            $captionText = trim((string) $caption);
            if (mb_strlen($captionText) > 4096) {
                $this->send($user, $this->adminUi($user, 'bc_text_invalid'));

                return;
            }
            if ($captionText !== '') {
                $this->showBroadcastConfirmFromSession($user, [...$session, 'media_kind' => $mediaKind, 'file_id' => $fileId], $captionText);

                return;
            }
            $this->promptBroadcastTextStep($user, [...$session, 'media_kind' => $mediaKind, 'file_id' => $fileId]);

            return;
        }
        if ($text === '' || mb_strlen($text) > 4096) {
            $this->send($user, $this->adminUi($user, 'bc_text_invalid'));

            return;
        }
        $this->showBroadcastConfirmFromSession($user, $session, $text);
    }

    private function broadcastAudience(string $scope, string $filter): array
    {
        $sql = 'SELECT DISTINCT s.user_id FROM {{read:subscribers:s}} WHERE s.started_at IS NOT NULL AND s.blocked = 0 AND NOT EXISTS
            (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)';

        return match ($scope) {
            'lang' => [$sql.' AND s.lang = ?', [$filter]],
            'tag' => [$sql.' AND EXISTS (SELECT 1 FROM {{read:subscriber_tags:t}} WHERE t.user_id = s.user_id AND t.tag = ?)', [$filter]],
            'tariffs' => $this->broadcastTariffsAudience($sql, $filter),
            'product' => [
                $sql.' AND (
                    EXISTS (
                        SELECT 1 FROM {{read:product_subscriptions:ps}}
                        WHERE ps.user_id = s.user_id AND ps.product_id = ? AND ps.revoked = 0 AND (ps.expires_at IS NULL OR ps.expires_at > ?)
                    )
                    OR EXISTS (
                        SELECT 1 FROM {{read:active_access:a}}
                        WHERE a.user_id = s.user_id
                          AND (
                              a.course_id IN (SELECT course_id FROM {{read:product_resources}} WHERE product_id = ?)
                              OR a.course_id IN (SELECT id FROM {{read:courses}} WHERE product_id = ?)
                          )
                    )
                )',
                [(int) $filter, time(), (int) $filter, (int) $filter],
            ],
            'course' => [$sql.' AND EXISTS (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = s.user_id AND a.course_id = ?)', [(int) $filter]],
            default => [$sql, []],
        };
    }

    /** Build subscriber audience query across one or more selected tariff plans. */
    private function broadcastTariffsAudience(string $baseSql, string $filter): array
    {
        $ids = $this->normalizeTariffIds($filter);
        if ($ids === []) {
            return [$baseSql.' AND 1 = 0', []];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        return [
            $baseSql." AND EXISTS (
                SELECT 1 FROM {{read:product_subscriptions:ps}}
                WHERE ps.user_id = s.user_id
                  AND ps.tariff_id IN ({$placeholders})
                  AND ps.revoked = 0
                  AND (ps.expires_at IS NULL OR ps.expires_at > ?)
            )",
            [...$ids, time()],
        ];
    }

    private function confirmBroadcast(int $user, string $nonce): void
    {
        $data = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $data ? json_decode($data['data'], true, flags: JSON_THROW_ON_ERROR) : [];
        if (($session['type'] ?? '') !== 'broadcast' || ($session['step'] ?? '') !== 'confirm'
            || ! hash_equals($session['nonce'], $nonce)) {
            return;
        }
        $kind = match ($session['kind'] ?? 'message') {
            'form' => 'form',
            'media' => 'media',
            'post' => 'post',
            default => 'message',
        };
        $id = $this->transaction(function () use ($user, $session, $kind): int {
            $this->query(
                "INSERT INTO bot_automation_rules (store_id, id, event, course_id, delay_minutes, kind, value) VALUES ({{store}}, {{next:automation_rules}}, 'broadcast', 0, 0, ?, ?)",
                [$kind, $session['value']],
            );
            $id = (int) $this->database->lastInsertId();
            [$audience, $params] = $this->broadcastAudience($session['scope'], $session['filter']);
            $this->query(
                "INSERT INTO bot_automation_jobs (store_id, id, rule_id, event_key, user_id, course_id, kind, value, locale, due_at)
                 SELECT {{store}}, {{next:automation_jobs}} - 1 + ROW_NUMBER() OVER (), ?, ?, user_id, 0, ?, ?, '*', ? FROM ({$audience}) recipients",
                [$id, "broadcast:{$id}", $kind, $session['value'], time(), ...$params],
            );
            $this->saveSession($user, null);

            return $id;
        });
        $this->broadcastInfo($user, $id, false);
    }

    private function broadcastInfo(int $user, int $id, bool $stop): void
    {
        $rule = $this->row("SELECT * FROM {{read:automation_rules}} WHERE id = ? AND event = 'broadcast'", [$id]);
        if (! $rule) {
            return;
        }
        if ($stop) {
            $this->query('UPDATE bot_automation_rules SET enabled = 0 WHERE {{store}} = store_id AND id = ?', [$id]);
            $this->query("UPDATE bot_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND rule_id = ? AND state = 'pending'", [$id]);
        }
        $counts = $this->query('SELECT state, COUNT(*) AS count FROM {{read:automation_jobs}} WHERE rule_id = ? GROUP BY state', [$id])
            ->fetchAll(PDO::FETCH_KEY_PAIR) + ['pending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        $buttons = [[$this->button($this->adminUi($user, 'btn_to_broadcasts'), 'broadcast:0')]];
        if ($counts['pending']) {
            array_unshift($buttons, [$this->button($this->adminUi($user, 'btn_bc_stop'), "broadcast_stop:{$id}")]);
        }
        $buttons[] = [$this->button($this->adminUi($user, 'btn_to_cb_menu'), 'cb_menu')];
        $this->send($user, $this->adminUi($user, 'bc_status', [
            'id' => $id,
            'sent' => $counts['sent'],
            'pending' => $counts['pending'],
            'failed' => $counts['failed'],
            'skipped' => $counts['skipped'],
        ]), $buttons);
    }

    private function enqueue(string $event, string $key, int $user, int $course, int $at): void
    {
        $this->query(
            'INSERT OR IGNORE INTO bot_automation_jobs (store_id, id, rule_id, event_key, user_id, course_id, kind, value, locale, due_at)
             SELECT {{store}}, {{next:automation_jobs}} - 1 + ROW_NUMBER() OVER (), id, ?, ?, ?, kind, value, locale, ? + delay_minutes * 60 FROM {{read:automation_rules}}
             WHERE event = ? AND enabled = 1 AND course_id IN (0, ?)',
            [$key, $user, $course, $at, $event, $course],
        );
    }

    private function scheduleExpiry(int $now): void
    {
        $this->transaction(function () use ($now): void {
            $rows = $this->query(
                'WITH due AS (
                    SELECT g.user_id, g.course_id, MAX(g.expires_at) AS expired_at FROM {{read:access_grants:g}}
                    WHERE g.expires_at BETWEEN ? AND ? AND NOT EXISTS
                      (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = g.user_id AND a.course_id = g.course_id)
                    GROUP BY g.user_id, g.course_id
                 )
                 SELECT * FROM due d WHERE NOT EXISTS (SELECT 1 FROM {{read:expired_access:e}} WHERE e.user_id = d.user_id
                     AND e.course_id = d.course_id AND e.expired_at = d.expired_at) LIMIT 100',
                [$now - BotConfig::DAY, $now],
            )->fetchAll();
            foreach ($rows as $row) {
                $this->query('INSERT OR IGNORE INTO bot_expired_access (store_id, user_id, course_id, expired_at) VALUES ({{store}}, ?, ?, ?)', [$row['user_id'], $row['course_id'], $row['expired_at']]);
                $this->enqueue('expired', "expired:{$row['course_id']}:{$row['expired_at']}", $row['user_id'], $row['course_id'], $row['expired_at']);
            }
        });
    }

    private function runAutomations(): void
    {
        $now = time();
        $this->scheduleExpiry($now);
        $jobs = $this->query(
            "SELECT j.*, r.enabled, r.event FROM {{read:automation_jobs:j}} JOIN {{read:automation_rules:r}} ON r.id = j.rule_id
             WHERE j.state = 'pending' AND j.due_at <= ? ORDER BY j.due_at, j.id LIMIT 100",
            [$now],
        )->fetchAll();

        foreach ($jobs as $job) {
            $user = (int) $job['user_id'];
            $storeId = $this->database->storeId;
            $ref = "job:{$job['id']}:r{$job['rule_id']}";
            $prefix = "Правило #{$job['rule_id']} ({$job['event']} · {$job['kind']})";
            $muted = $job['kind'] !== 'tag' && $job['kind'] !== 'invite'
                && $this->row('SELECT 1 FROM {{read:muted_users}} WHERE user_id = ?', [$user]);
            $blocked = $this->customerBlocked($user);
            if (! $job['enabled'] || $muted || $blocked || ($job['locale'] !== '*' && $this->language($user) !== $job['locale'])) {
                $reason = match (true) {
                    ! $job['enabled'] => 'правило выключено',
                    $blocked => 'клиент заблокирован',
                    $muted => 'уведомления выключены пользователем',
                    default => "язык {$this->language($user)} ≠ {$job['locale']}",
                };
                $this->query("UPDATE bot_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);
                QueueMonitor::record('automation', 'skipped', "{$prefix}: {$reason}", $storeId, $user, $ref);

                continue;
            }
            if (str_starts_with($job['event_key'], 'purchase:')
                && $this->row('SELECT 1 FROM {{read:payments}} WHERE id = ? AND refunded_at IS NOT NULL', [(int) substr($job['event_key'], 9)])) {
                $this->query("UPDATE bot_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);
                QueueMonitor::record('automation', 'skipped', "{$prefix}: платёж возвращён", $storeId, $user, $ref);

                continue;
            }
            if (str_starts_with($job['event_key'], 'external_purchase:')) {
                $order = $this->checkout?->order((int) substr($job['event_key'], strlen('external_purchase:')));
                if (($order['state'] ?? '') !== 'paid') {
                    $this->query("UPDATE bot_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);
                    QueueMonitor::record('automation', 'skipped', "{$prefix}: заказ не оплачен", $storeId, $user, $ref);

                    continue;
                }
            }
            try {
                $this->runAction($job);
                $this->query("UPDATE bot_automation_jobs SET state = 'sent' WHERE {{store}} = store_id AND id = ?", [$job['id']]);
                QueueMonitor::record('automation', 'sent', "{$prefix}: доставлено", $storeId, $user, $ref);
                usleep(80_000);
            } catch (TelegramError $exception) {
                error_log($exception->getMessage());
                $attempts = $job['attempts'] + 1;
                if (in_array($exception->getCode(), [400, 403], true) || $attempts >= 8) {
                    $this->query("UPDATE bot_automation_jobs SET state = 'failed', attempts = ? WHERE {{store}} = store_id AND id = ?", [$attempts, $job['id']]);
                    QueueMonitor::record('automation', 'failed', "{$prefix}: {$exception->getMessage()}", $storeId, $user, $ref);

                    continue;
                }
                $this->query('UPDATE bot_automation_jobs SET due_at = ?, attempts = ? WHERE {{store}} = store_id AND id = ?',
                    [time() + min(3600, 60 * 2 ** $attempts), $attempts, $job['id']]);
                QueueMonitor::record('automation', 'retry', "{$prefix}: повтор #{$attempts} — {$exception->getMessage()}", $storeId, $user, $ref);
                if ($exception->getCode() === 429) {
                    break;
                }
            }
        }
    }

    private function runAction(array $job): void
    {
        $user = $job['user_id'];
        $value = $job['value'];
        switch ($job['kind']) {
            case 'message':
                if (str_starts_with($job['event_key'], 'broadcast:')) {
                    $sub = $this->row('SELECT first_name, username FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
                    $value = strtr($value, [
                        '{id}' => (string) $user,
                        '{first_name}' => $sub['first_name'] ?? '',
                        '{username}' => ! empty($sub['username']) ? '@'.$sub['username'] : '',
                    ]);
                }
                $this->send($user, $value, protected: true, boldHeading: false);

                return;
            case 'media':
            case 'post':
                $this->deliverBroadcastPost(
                    $user,
                    json_decode((string) $value, true) ?: [],
                    str_starts_with($job['event_key'], 'broadcast:'),
                );

                return;
            case 'link':
                [$url, $text] = array_pad(explode("\n", $value, 2), 2, '');
                $label = $this->ui($user, 'open_link');
                $this->send($user, trim($text) ?: $label, [[['text' => $label, 'url' => trim($url)]]], protected: true, boldHeading: false);

                return;
            case 'course':
                $this->course($user, (int) $value);

                return;
            case 'tag':
                $this->query('INSERT OR IGNORE INTO bot_subscriber_tags (store_id, user_id, tag) VALUES ({{store}}, ?, ?)', [$user, $value]);

                return;
            case 'invite':
                if ($this->access($user, $job['course_id'])) {
                    $this->invite($user, $job['course_id'], (int) $value);
                }

                return;
            case 'form':
                $this->startForm($user, (int) $value);

                return;
        }
    }

    /** Deliver a broadcast containing optional media, personalized text, and up to 3 styled URL buttons. */
    private function deliverBroadcastPost(int $user, array $payload, bool $personalize): void
    {
        $mediaKind = (string) ($payload['media_kind'] ?? '');
        $fileId = (string) ($payload['file_id'] ?? '');
        $body = (string) ($payload['text'] ?? '');
        $keyboard = $this->buildBroadcastUrlKeyboard($this->normalizeBroadcastButtons($payload['buttons'] ?? []));

        if ($body !== '' && $personalize) {
            $sub = $this->row('SELECT first_name, username FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
            $body = strtr($body, [
                '{id}' => (string) $user,
                '{first_name}' => $sub['first_name'] ?? '',
                '{username}' => ! empty($sub['username']) ? '@'.$sub['username'] : '',
            ]);
        }

        if ($mediaKind !== '' && $fileId !== '') {
            if ($body !== '' && ($mediaKind === 'video_note' || mb_strlen($body) > 1000)) {
                $this->sendMaterial($user, $mediaKind, $fileId, '', [], protected: true);
                $this->send($user, $body, $keyboard, protected: true, boldHeading: false);

                return;
            }
            $this->sendMaterial($user, $mediaKind, $fileId, $body, $keyboard, protected: true);

            return;
        }

        if ($body === '' && $keyboard === []) {
            return;
        }
        $this->send($user, $body !== '' ? $body : '🔗', $keyboard, protected: true, boldHeading: false);
    }
}
