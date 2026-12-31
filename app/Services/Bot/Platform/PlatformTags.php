<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

/**
 * Platform-level tags (labels) for sellers/users of the main bot,
 * stored in the existing `bot_subscriber_tags` table with store_id = 0.
 */
trait PlatformTags
{
    private function isAdminTagCallback(string $data): bool
    {
        return in_array($data, ['admin_tags', 'admin_tag_assign'], true)
            || preg_match('/^admin_tag_idx:([0-9]{1,5})$/D', $data) === 1
            || preg_match('/^admin_tag_pick:([1-9][0-9]{0,17}):([0-9]{1,5})$/D', $data) === 1
            || preg_match('/^admin_tag_rm:([1-9][0-9]{0,17}):([0-9]{1,5})$/D', $data) === 1;
    }

    /** @return list<string> */
    private function platformTagsList(): array
    {
        $rows = $this->query(
            'SELECT DISTINCT tag FROM bot_subscriber_tags WHERE store_id = 0 ORDER BY tag',
        )->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_map('strval', $rows));
    }

    private function handleAdminTagCallback(int $admin, string $data, ?array $callback): bool
    {
        if (! $this->isAdminTagCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if ($data === 'admin_tags') {
            $this->showAdminTagsMenu($admin);

            return true;
        }
        if ($data === 'admin_tag_assign') {
            $this->setAuthorInputState($admin, 'admin_tag_user');
            $this->send($admin, $this->authorUi($admin, 'ptag_user_prompt'), [
                [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_tags']],
            ]);

            return true;
        }
        if (preg_match('/^admin_tag_idx:([0-9]{1,5})$/D', $data, $m)) {
            $tags = $this->platformTagsList();
            $tag = $tags[(int) $m[1]] ?? null;
            if ($tag === null) {
                $this->showAdminTagsMenu($admin);

                return true;
            }
            $this->showAdminTagUsers($admin, $tag, (int) $m[1]);

            return true;
        }
        if (preg_match('/^admin_tag_pick:([1-9][0-9]{0,17}):([0-9]{1,5})$/D', $data, $m)) {
            $targetUser = (int) $m[1];
            $tags = $this->platformTagsList();
            $tag = $tags[(int) $m[2]] ?? null;
            if ($tag !== null) {
                $this->attachPlatformTag($targetUser, $tag);
            }
            $this->setAuthorInputState($admin, null);
            $this->showAdminTagsMenu($admin);

            return true;
        }
        if (preg_match('/^admin_tag_rm:([1-9][0-9]{0,17}):([0-9]{1,5})$/D', $data, $m)) {
            $targetUser = (int) $m[1];
            $tags = $this->platformTagsList();
            $tag = $tags[(int) $m[2]] ?? null;
            if ($tag !== null) {
                $this->query(
                    'DELETE FROM bot_subscriber_tags WHERE store_id = 0 AND user_id = ? AND tag = ?',
                    [$targetUser, $tag],
                );
            }
            $refreshed = $this->platformTagsList();
            $newIdx = $tag !== null ? array_search($tag, $refreshed, true) : false;
            if ($newIdx !== false) {
                $this->showAdminTagUsers($admin, $tag, (int) $newIdx);
            } else {
                $this->showAdminTagsMenu($admin);
            }

            return true;
        }

        return false;
    }

    private function handleAdminTagInput(int $admin, string $state, string $text): bool
    {
        if ($state === 'admin_tag_user') {
            $input = trim($text);
            $targetUser = null;
            if (preg_match('/^[1-9][0-9]{0,17}$/D', $input)) {
                $targetUser = (int) $input;
            } elseif (preg_match('/^@?([a-zA-Z0-9_]{1,64})$/D', $input, $m)) {
                $found = $this->query(
                    'SELECT user_id FROM bot_subscribers WHERE store_id = 0 AND LOWER(username) = LOWER(?) LIMIT 1',
                    [$m[1]],
                )->fetchColumn();
                if ($found !== false) {
                    $targetUser = (int) $found;
                }
            }
            if ($targetUser === null) {
                $this->send($admin, $this->authorUi($admin, 'ptag_user_not_found'), [
                    [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_tags']],
                ]);

                return true;
            }
            $this->setAuthorInputState($admin, "admin_tag_name:{$targetUser}");
            $buttons = [];
            $existing = $this->platformTagsList();
            foreach (array_slice($existing, 0, 12) as $idx => $tag) {
                $buttons[] = [['text' => "🏷 {$tag}", 'callback_data' => "admin_tag_pick:{$targetUser}:{$idx}"]];
            }
            $buttons[] = [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_tags']];
            $this->send($admin, $this->authorUi($admin, 'ptag_name_prompt', ['user' => (string) $targetUser]), $buttons);

            return true;
        }

        if (preg_match('/^admin_tag_name:([1-9][0-9]{0,17})$/D', $state, $m)) {
            $targetUser = (int) $m[1];
            $tag = trim($text);
            if ($tag === '' || mb_strlen($tag) > 64) {
                $this->send($admin, $this->authorUi($admin, 'ptag_name_invalid'), [
                    [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'admin_tags']],
                ]);

                return true;
            }
            $this->attachPlatformTag($targetUser, $tag);
            $this->setAuthorInputState($admin, null);
            $this->send($admin, $this->authorUi($admin, 'ptag_added', [
                'tag' => $tag,
                'user' => (string) $targetUser,
            ]), [
                [['text' => $this->authorUi($admin, 'btn_ptag_list'), 'callback_data' => 'admin_tags']],
            ]);

            return true;
        }

        return false;
    }

    private function attachPlatformTag(int $userId, string $tag): void
    {
        $this->query(
            'INSERT OR IGNORE INTO bot_subscriber_tags (store_id, user_id, tag) VALUES (0, ?, ?)',
            [$userId, $tag],
        );
    }

    private function showAdminTagsMenu(int $admin): void
    {
        $this->setAuthorInputState($admin, null);
        $rows = $this->query(
            'SELECT tag, COUNT(*) AS cnt FROM bot_subscriber_tags WHERE store_id = 0 GROUP BY tag ORDER BY tag',
        )->fetchAll();

        $buttons = [
            [['text' => $this->authorUi($admin, 'btn_ptag_assign'), 'callback_data' => 'admin_tag_assign']],
        ];
        $lines = [$this->authorUi($admin, 'ptag_title')];
        if ($rows === []) {
            $lines[] = $this->authorUi($admin, 'ptag_empty');
        } else {
            foreach ($rows as $idx => $row) {
                $buttons[] = [[
                    'text' => "🏷 {$row['tag']} ({$row['cnt']})",
                    'callback_data' => "admin_tag_idx:{$idx}",
                ]];
            }
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'platform_admin']];
        $this->send($admin, implode("\n\n", $lines), $buttons);
    }

    private function showAdminTagUsers(int $admin, string $tag, int $idx): void
    {
        $users = $this->query(
            'SELECT t.user_id, s.username, s.first_name
             FROM bot_subscriber_tags t
             LEFT JOIN bot_subscribers s ON s.store_id = 0 AND s.user_id = t.user_id
             WHERE t.store_id = 0 AND t.tag = ?
             ORDER BY t.user_id
             LIMIT 30',
            [$tag],
        )->fetchAll();

        $lines = [$this->authorUi($admin, 'ptag_view_title', ['tag' => $tag, 'count' => (string) count($users)])];
        $buttons = [];
        foreach ($users as $u) {
            $uid = (int) $u['user_id'];
            $name = trim((string) ($u['first_name'] ?? ''));
            $username = trim((string) ($u['username'] ?? ''), '@ ');
            $label = $name !== '' ? $name : "ID {$uid}";
            if ($username !== '') {
                $label .= " (@{$username})";
            }
            $lines[] = "• {$label} — <code>{$uid}</code>";
            $buttons[] = [['text' => "✖ {$label}", 'callback_data' => "admin_tag_rm:{$uid}:{$idx}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'admin_tags']];
        $this->send($admin, implode("\n", $lines), $buttons);
    }
}
