<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\Telegram\TelegramApi;

trait ProjectAdministration
{
    private function projectAdministration(int $user, string $argument): void
    {
        if ($this->project === null) {
            return;
        }
        [$action, $value] = array_pad(explode('.', $argument, 2), 2, '');
        $owner = $user === $this->projectMeta['owner_id'];
        $manager = isset($this->projectMeta['manager_id']);
        if ($action === 'ok') {
            $session = $this->adminSessionData($user);
            if (($session['type'] ?? '') !== 'pa' || ! isset($session['nonce'])
                || ! hash_equals($session['nonce'], $value) || $session['until'] < time()) {
                $this->answerCallbackAlert($this->adminUi($user, 'pa_expired'), true);

                return;
            }
            $this->saveSession($user, null);
            $op = $session['op'];
            if (in_array($op, ['transfer', 'permit', 'remove'], true)) {
                if (in_array($op, ['permit', 'remove'], true) && ! $this->requirePlanFeature($user, 'permissions', 'pa')) {
                    return;
                }
                if ($owner) {
                    $this->changeProjectAccess($user, $op, $session['target']);
                }
            } elseif ($op === 'purge') {
                if (! $this->requirePlanFeature($user, 'delete_visitors', 'pa')) {
                    return;
                }
                if (! $manager) {
                    $this->cleanVisitors($user, $session['members']);
                }
            } else {
                $this->changeCustomerAccess($user, $session);
            }

            return;
        }

        $this->saveSession($user, null);
        if ($action === '') {
            $sections = $manager ? ['users'] : ['users', 'auto', 'transfer', 'rights', 'import', 'purge'];
            $body = $this->adminUi($user, 'pa_intro')."\n";
            $buttons = [];
            foreach ($sections as $section) {
                if (! $owner && in_array($section, ['transfer', 'rights'], true)) {
                    continue;
                }
                $label = $this->adminUi($user, 'pa_'.$section);
                if ($section === 'rights') {
                    $label = $this->planLockedLabel($label, 'permissions');
                } elseif ($section === 'purge') {
                    $label = $this->planLockedLabel($label, 'delete_visitors');
                }
                $body .= "\n— ".$label.' — '.$this->adminUi($user, 'pa_info_'.$section);
                $buttons[] = $this->button($label, 'pa:'.$section);
            }
            $this->administrationScreen($user, '', $body, array_chunk($buttons, 2), 'admin:0');

            return;
        }
        if ($owner && in_array($action, ['transfer', 'permit'], true)) {
            if ($action === 'permit' && ! $this->requirePlanFeature($user, 'permissions', 'pa')) {
                return;
            }
            $this->administrationPrompt($user, $action === 'transfer' ? 'transfer' : 'rights', $action, $this->adminUi($user, 'pa_prompt_'.$action));

            return;
        }
        if ($owner && $action === 'rights') {
            if (! $this->requirePlanFeature($user, 'permissions', 'pa')) {
                return;
            }
            $this->projectPermissions($user, (int) $value);

            return;
        }
        if ($owner && $action === 'remove' && ctype_digit($value)) {
            if (! $this->requirePlanFeature($user, 'permissions', 'pa')) {
                return;
            }
            $this->administrationConfirm($user, 'rights', 'remove', $this->adminUi($user, 'pa_remove', ['id' => $value]), ['target' => (int) $value]);

            return;
        }
        if (! $manager && in_array($action, ['auto', 'import', 'template', 'purge'], true)) {
            if ($action === 'purge' && ! $this->requirePlanFeature($user, 'delete_visitors', 'pa')) {
                return;
            }
            match ($action) {
                'auto' => $this->autoDeleteMenu($user, $value),
                'import' => $this->administrationScreen($user, 'import', $this->adminUi($user, 'pa_import_body', [
                    'support' => $this->adminUi($user, 'pay_crypto_support_word'),
                ]), [[$this->button($this->adminUi($user, 'pa_download'), 'pa:template')]]),
                'template' => $this->sendDocumentBytes($user, 'jogos_import_subscription_template.xlsx',
                    file_get_contents(resource_path('templates/import_subscription_template.xlsx')),
                    $this->adminUi($user, 'pa_example'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                'purge' => $this->previewVisitors($user),
            };

            return;
        }
        $this->projectCustomerAction($user, $action, $value);
    }

    private function administrationScreen(int $user, string $section, string $body, array $rows = [], string $back = 'pa', bool $cancel = false): void
    {
        $headerPrefix = $this->adminUi($user, 'stats_project_line', ['name' => '']);
        $header = $this->adminUi($user, 'stats_project_line', ['name' => $this->projectTitle()]);
        $title = $this->adminUi($user, 'pa_title');
        $subtitle = $section === '' ? '' : $this->adminUi($user, 'pa_'.$section);
        if ($section === 'import') {
            $body = $this->adminUi($user, 'pa_intro')."\n\n".$body;
        }
        $text = implode("\n\n", array_filter([$header, $title, $subtitle, $body]));
        $entities = [];
        $labels = [trim($headerPrefix), $title, $subtitle];
        if ($section === '' || $section === 'import') {
            $labels[] = $this->adminUi($user, 'pa_intro');
        } elseif ($section === 'auto') {
            $labels[] = $this->adminUi($user, 'product_info_heading');
        } elseif (str_contains($body, 'USERNAME')) {
            $labels[] = 'USERNAME';
            $labels[] = 'ID';
        }
        foreach ($labels as $label) {
            if ($label !== '' && ($entity = TelegramApi::inlineEntity($text, $label))) {
                $entities[] = $entity;
            }
        }
        if ($section === 'import') {
            $entities[] = TelegramApi::inlineEntity($text, $this->adminUi($user, 'pay_crypto_support_word'), 'text_link', $this->cryptoSupportUrl());
        }
        if ($section === 'auto') {
            foreach (['join', 'leave'] as $type) {
                $entities[] = TelegramApi::inlineEntity($text, $this->adminUi($user, 'pa_'.$type), 'italic');
            }
        }
        $rows[] = [$this->button($this->adminUi($user, $cancel ? 'btn_cancel_stop' : 'btn_back'), $back)];
        $this->send($user, $text, $rows, entities: array_values(array_filter($entities)));
    }

    private function administrationPrompt(int $user, string $section, string $op, string $body, array $params = [], string $back = 'pa'): void
    {
        $this->saveSession($user, ['type' => 'pa', 'op' => $op, 'section' => $section, 'back' => $back] + $params);
        $this->administrationScreen($user, $section, $body, [], $back, true);
    }

    private function administrationConfirm(int $user, string $section, string $op, string $body, array $params, string $back = 'pa'): void
    {
        $nonce = bin2hex(random_bytes(8));
        $this->saveSession($user, ['type' => 'pa', 'op' => $op, 'nonce' => $nonce, 'until' => time() + 600] + $params);
        $this->administrationScreen($user, $section, $body, [
            [$this->button($this->adminUi($user, 'btn_confirm_yes'), 'pa:ok.'.$nonce)],
        ], $back, true);
    }

    private function administrationInput(int $user, array $session, string $text): void
    {
        if ($this->project === null || isset($session['nonce'])) {
            return;
        }
        $op = $session['op'];
        if ($op === 'duration' || $op === 'expiry') {
            $this->customerDurationInput($user, $session, $text);

            return;
        }
        $author = $op !== 'users';
        if ($author && $this->projectMeta['owner_id'] !== $user) {
            return;
        }
        $numeric = preg_match('/^[1-9][0-9]{0,17}$/D', $text);
        if (! $numeric && ! preg_match('/^@?[a-zA-Z0-9_]{1,64}$/D', $text)) {
            $this->administrationScreen($user, $session['section'], $this->adminUi($user, $author ? 'pa_author_missing' : 'pa_missing'), [], $session['back'], true);

            return;
        }
        $source = $author
            ? 'bot_platform_authors a LEFT JOIN bot_subscribers s ON s.user_id = a.user_id AND s.store_id = 0'
            : '{{read:subscribers:s}}';
        $id = $author ? 'a.user_id' : 's.user_id';
        $where = $numeric ? "{$id} = ?" : 'LOWER(s.username) = LOWER(?)';
        $found = $this->query("SELECT {$id} AS user_id, s.username FROM {$source} WHERE {$where} LIMIT 2", [ltrim($text, '@')])->fetchAll();
        if (count($found) !== 1 || ($author && $user === (int) $found[0]['user_id'])) {
            $this->administrationScreen($user, $session['section'], $this->adminUi($user, $author ? 'pa_author_missing' : 'pa_missing'), [], $session['back'], true);

            return;
        }
        $target = (int) $found[0]['user_id'];
        if (! $author) {
            $this->customerCard($user, $target);

            return;
        }
        $label = ($found[0]['username'] ? '@'.$found[0]['username'].' ' : '')."ID {$target}";
        $this->administrationConfirm($user, $session['section'], $op, $this->adminUi($user, 'pa_confirm_'.$op, ['id' => $label]), ['target' => $target]);
    }

    private function projectPermissions(int $user, int $page = 0): void
    {
        $page = min(100000, max(0, $page));
        $managers = $this->query('SELECT user_id FROM {{read:project_managers}} ORDER BY user_id LIMIT 9 OFFSET ?', [$page * 8])->fetchAll();
        $rows = [[$this->button($this->adminUi($user, 'pa_add'), 'pa:permit')]];
        foreach (array_slice($managers, 0, 8) as $manager) {
            $rows[] = [$this->button('❌ ID '.$manager['user_id'], 'pa:remove.'.$manager['user_id'])];
        }
        $this->administrationPages($user, $rows, 'rights', $page, count($managers));
        $this->administrationScreen($user, 'rights', $this->adminUi($user, 'pa_role'), $rows);
    }

    private function administrationPages(int $user, array &$rows, string $route, int $page, int $count): void
    {
        $nav = [];
        if ($page > 0) {
            $nav[] = $this->button($this->adminUi($user, 'btn_back'), "pa:{$route}.".($page - 1));
        }
        if ($count > 8) {
            $nav[] = $this->button($this->adminUi($user, 'btn_next'), "pa:{$route}.".($page + 1));
        }
        if ($nav) {
            $rows[] = $nav;
        }
    }

    private function changeProjectAccess(int $user, string $op, int $target): void
    {
        $changed = $this->transaction(function () use ($user, $op, $target): bool {
            if (! $this->row('SELECT 1 FROM bot_project_owners WHERE project_id = {{store}} AND user_id = ?', [$user])
                || ! $this->row('SELECT 1 FROM bot_platform_authors WHERE user_id = ?', [$target]) || $target === $user) {
                return false;
            }
            if ($op === 'transfer') {
                $this->query('UPDATE bot_project_owners SET user_id = ? WHERE project_id = {{store}} AND user_id = ?', [$target, $user]);
                $this->query('DELETE FROM bot_project_managers WHERE store_id = {{store}}');
                $this->query('DELETE FROM bot_admin_sessions WHERE store_id = {{store}}');
                $this->query('DELETE FROM bot_selections WHERE project_id = {{store}}');
            } elseif ($op === 'permit') {
                $this->query('INSERT OR IGNORE INTO bot_project_managers (store_id, user_id) VALUES ({{store}}, ?)', [$target]);
            } else {
                if (! $this->query('DELETE FROM bot_project_managers WHERE store_id = {{store}} AND user_id = ?', [$target])->rowCount()) {
                    return false;
                }
                $this->query('DELETE FROM bot_admin_sessions WHERE store_id = {{store}} AND user_id = ?', [$target]);
                $this->query('DELETE FROM bot_selections WHERE project_id = {{store}} AND user_id = ?', [$target]);
            }

            return true;
        });
        if (! $changed) {
            $this->answerCallbackAlert($this->adminUi($user, 'pa_expired'), true);
        } elseif ($op === 'transfer') {
            $this->send($user, $this->adminUi($user, 'pa_transferred', ['id' => $target]), [[$this->button($this->adminUi($user, 'btn_home'), 'menu')]]);
        } else {
            $this->projectPermissions($user);
        }
    }

    private function autoDeleteMenu(int $user, string $toggle): void
    {
        $body = $this->adminUi($user, 'pa_auto_body')."\n\n".$this->adminUi($user, 'product_info_heading')."\n";
        $rows = [];
        foreach (['join' => '📥', 'leave' => '📤'] as $key => $icon) {
            $setting = 'delete_notice_'.$key;
            $enabled = $this->setting($setting) === '1';
            if ($toggle === $key) {
                $enabled = ! $enabled;
                $this->setSetting($setting, $enabled ? '1' : '0');
            }
            $label = $this->adminUi($user, 'pa_'.$key).': '.$this->adminUi($user, $enabled ? 'pa_on' : 'pa_off');
            $body .= "\n— ".$label;
            $rows[] = [$this->button($icon.' '.$label, 'pa:auto.'.$key)];
        }
        $this->administrationScreen($user, 'auto', $body, $rows);
    }
}
