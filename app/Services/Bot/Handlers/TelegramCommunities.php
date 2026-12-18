<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\Telegram\TelegramError;
use PDO;

trait TelegramCommunities
{
    private function validateChat(string $chat): string
    {
        if (! $this->hasCommunityBot() || ! preg_match('/^(?:-[1-9][0-9]{1,17}|@[A-Za-z0-9_]{4,32})$/D', $chat)) {
            return '';
        }
        $api = $this->communityApi();
        try {
            $info = $api('getChat', ['chat_id' => $chat[0] === '@' ? $chat : (int) $chat]);
            $me = $api('getMe');
            $member = $api('getChatMember', ['chat_id' => $info['id'], 'user_id' => $me['id']]);
            if (in_array($info['type'] ?? '', ['group', 'supergroup', 'channel'], true)
                && in_array($member['status'] ?? '', ['administrator', 'creator'], true)
                && (($member['status'] ?? '') === 'creator'
                    || (! empty($member['can_invite_users']) && ! empty($member['can_restrict_members'])))) {
                return (string) $info['id'];
            }
        } catch (TelegramError $exception) {
            if ($exception->getCode() !== 400 && $exception->getCode() !== 403) {
                throw $exception;
            }
        }

        return '';
    }

    /** Ensure a join-request invite link exists in bot_managed_chats and return it. */
    private function ensureManagedChatInvite(int $chat, ?string $fallbackInvite = null): string
    {
        $invite = $this->row('SELECT invite FROM {{read:managed_chats}} WHERE chat_id = ?', [$chat])['invite'] ?? '';
        if ($invite !== '') {
            return $invite;
        }
        if ($this->hasCommunityBot()) {
            try {
                $link = ($this->communityApi())('createChatInviteLink', ['chat_id' => $chat, 'name' => 'Jogos', 'creates_join_request' => true]);
                $invite = (string) ($link['invite_link'] ?? '');
            } catch (TelegramError $exception) {
                if (! in_array($exception->getCode(), [400, 403], true)) {
                    throw $exception;
                }
            }
        }
        if ($invite === '' && is_string($fallbackInvite) && $fallbackInvite !== '') {
            $invite = $fallbackInvite;
        }
        if ($invite !== '') {
            $this->query(
                'INSERT OR IGNORE INTO bot_managed_chats (store_id, chat_id, invite) VALUES ({{store}}, ?, ?)',
                [$chat, $invite],
            );
        }

        return $invite;
    }

    /** Reply with the current group/supergroup/channel numeric ID when an authorized seller or admin posts /get_id. */
    private function handleCommunityGetIdCommand(array $post): void
    {
        if ($this->communityApi !== null || ! $this->hasCommunityBot()) {
            return;
        }
        $chat = $post['chat'] ?? null;
        $chatType = is_array($chat) ? ($chat['type'] ?? '') : '';
        $chatId = is_array($chat) ? ($chat['id'] ?? null) : null;
        if (! is_int($chatId) || ! in_array($chatType, ['group', 'supergroup', 'channel'], true)) {
            return;
        }
        $rawText = trim((string) ($post['text'] ?? ''));
        if (! preg_match('/^\/get_id(?:@([A-Za-z0-9_]{4,32}))?(?:\s|$)/iD', $rawText, $match)) {
            return;
        }
        $api = $this->communityApi();
        if (isset($match[1]) && $match[1] !== '' && strcasecmp($match[1], $this->communityBotUsername()) !== 0) {
            return;
        }
        if ($chatType !== 'channel') {
            $senderId = $post['from']['id'] ?? null;
            $senderChatId = $post['sender_chat']['id'] ?? null;
            if ($senderChatId === $chatId || ! is_int($senderId) || ! $this->isPlatformSellerOrAdmin($senderId)) {
                return;
            }
            $member = $api('getChatMember', ['chat_id' => $chatId, 'user_id' => $senderId]);
            if (! in_array($member['status'] ?? '', ['administrator', 'creator'], true)) {
                return;
            }
        }
        $idText = (string) $chatId;
        $api('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $idText,
            'entities' => [['offset' => 0, 'length' => strlen($idText), 'type' => 'code']],
            'message_thread_id' => is_int($post['message_thread_id'] ?? null) ? $post['message_thread_id'] : null,
        ], static fn (mixed $v): bool => $v !== null));
    }

    private function invite(int $user, int $course, int $chat): void
    {
        $invite = $this->ensureManagedChatInvite($chat);

        $this->query('INSERT OR IGNORE INTO bot_managed_access (store_id, user_id, chat_id, course_id) VALUES ({{store}}, ?, ?, ?)', [$user, $chat, $course]);
        $this->send($user, $this->ui($user, 'community_intro'), [
            [['text' => $this->ui($user, 'request_access'), 'url' => $invite]],
        ], protected: true);
    }

    private function chatAccess(int $user, int $chat): bool
    {
        return ! $this->customerBlocked($user) && $this->row(
            'SELECT 1 FROM {{read:managed_access:m}} JOIN {{read:active_access:a}} USING (user_id, course_id) WHERE m.user_id = ? AND m.chat_id = ?',
            [$user, $chat],
        ) !== null;
    }

    private function courseCommunities(int $user, int $course): void
    {
        if (! $this->access($user, $course)) {
            $this->course($user, $course);

            return;
        }
        $links = $this->query(
            'SELECT c.invite FROM {{read:managed_chats:c}} JOIN {{read:managed_access:m}} USING (chat_id)
             WHERE m.user_id = ? AND m.course_id = ? ORDER BY c.chat_id',
            [$user, $course],
        )->fetchAll(PDO::FETCH_COLUMN);
        $buttons = [];
        foreach ($links as $index => $link) {
            $label = $this->ui($user, 'request_access').(count($links) > 1 ? ' '.($index + 1) : '');
            $buttons[] = [['text' => $label, 'url' => $link]];
        }
        $buttons[] = [$this->button($this->ui($user, 'back_course'), "course:{$course}")];
        $this->send($user, $links ? $this->ui($user, 'communities')
            : $this->ui($user, 'no_invites'), $buttons, protected: true);
    }

    private function joinRequest(array $request): void
    {
        $chat = $request['chat']['id'] ?? null;
        $user = $request['from']['id'] ?? null;
        $invite = $request['invite_link']['invite_link'] ?? '';
        if (! is_int($chat) || ! is_int($user) || $invite === '') {
            return;
        }
        if (! $this->row('SELECT 1 FROM {{read:managed_chats}} WHERE chat_id = ? AND invite = ?', [$chat, $invite])) {
            if ($this->joinRequestResolver !== null) {
                ($this->joinRequestResolver)($request);
            }

            return;
        }
        $api = $this->communityApi();
        if (! $this->chatAccess($user, $chat)) {
            $api('declineChatJoinRequest', ['chat_id' => $chat, 'user_id' => $user]);

            return;
        }
        $this->query(
            "INSERT INTO bot_managed_members (store_id, user_id, chat_id, state) VALUES ({{store}}, ?, ?, 'pending')
             ON CONFLICT(store_id, user_id, chat_id) DO UPDATE SET state = excluded.state",
            [$user, $chat],
        );
        $api('approveChatJoinRequest', ['chat_id' => $chat, 'user_id' => $user]);
        $this->query("UPDATE bot_managed_members SET state = 'joined' WHERE {{store}} = store_id AND user_id = ? AND chat_id = ?", [$user, $chat]);
    }

    private function deleteCommunityNotice(array $message): void
    {
        if ($this->projectMeta !== null || ! in_array($message['chat']['type'] ?? '', ['group', 'supergroup'], true)
            || ! isset($message['chat']['id'], $message['message_id'])) {
            return;
        }
        $type = ! empty($message['new_chat_members']) ? 'join' : (isset($message['left_chat_member']) ? 'leave' : null);
        if ($type === null) {
            return;
        }
        $chat = $message['chat']['id'];
        // Only the controller receives service messages for project groups.
        if ($this->row(
            "SELECT 1 FROM bot_courses c JOIN bot_projects p ON p.id = c.store_id AND p.enabled = 1
             JOIN bot_bot_settings s ON s.store_id = c.store_id
             WHERE c.chat_id = ? AND s.name = ? AND s.value = '1' LIMIT 1",
            [$chat, 'delete_notice_'.$type],
        )) {
            $this->deleteTelegramMessage($chat, $message['message_id']);
        }
    }

    private function expiredMemberships(int $limit): array
    {
        return $this->query(
            "SELECT m.* FROM {{read:managed_members:m}}
             WHERE m.state IN ('banning', 'banned') OR NOT EXISTS (
                 SELECT 1 FROM bot_managed_access g
                 JOIN bot_access_grants a ON a.store_id = g.store_id AND a.user_id = g.user_id AND a.course_id = g.course_id
                 LEFT JOIN bot_subscribers s ON s.store_id = g.store_id AND s.user_id = g.user_id
                 WHERE g.user_id = m.user_id AND g.chat_id = m.chat_id AND COALESCE(s.blocked, 0) = 0
                   AND (a.expires_at IS NULL OR a.expires_at > ?)
             ) ORDER BY m.user_id, m.chat_id LIMIT ?", [time(), $limit],
        )->fetchAll();
    }

    private function previewVisitors(int $user): void
    {
        $members = $this->expiredMemberships(10);
        if (! $members) {
            $this->administrationScreen($user, 'purge', $this->adminUi($user, 'pa_none'));

            return;
        }
        $body = $this->adminUi($user, 'pa_purge_preview', ['count' => count($members)]);
        foreach ($members as $member) {
            $body .= "\nID {$member['user_id']} → {$member['chat_id']}";
        }
        $this->administrationConfirm($user, 'purge', 'purge', $body, compact('members'));
    }

    private function cleanVisitors(int $user, array $members): void
    {
        $this->answerCallbackAlert('');
        $processed = $this->expireManagedMembers($members);
        $this->administrationScreen($user, 'purge', $this->adminUi($user, 'pa_cleaned', [
            'count' => $processed, 'total' => count($members),
        ]), [[$this->button($this->adminUi($user, 'pa_check'), 'pa:purge')]]);
    }

    private function expireManagedMembers(?array $preview = null): int
    {
        $api = $this->communityApi();
        $processed = 0;
        foreach ($this->expiredMemberships(50) as $member) {
            if ($preview !== null && ! in_array($member, $preview, true)) {
                continue;
            }
            $params = ['chat_id' => $member['chat_id'], 'user_id' => $member['user_id']];
            $keys = [$member['user_id'], $member['chat_id']];
            try {
                if ($member['state'] !== 'banned' && ! $this->chatAccess(...$keys)) {
                    if ($member['state'] === 'pending' || $preview !== null) {
                        $status = $api('getChatMember', $params)['status'] ?? '';
                        if (! in_array($status, ['member', 'restricted'], true)) {
                            if (in_array($status, ['left', 'kicked'], true)) {
                                $this->query('DELETE FROM bot_managed_members WHERE {{store}} = store_id AND user_id = ? AND chat_id = ?', $keys);
                            }

                            continue;
                        }
                    }
                    $this->query("UPDATE bot_managed_members SET state = 'banning' WHERE {{store}} = store_id AND user_id = ? AND chat_id = ?", $keys);
                    $api('banChatMember', $params);
                    $this->query("UPDATE bot_managed_members SET state = 'banned' WHERE {{store}} = store_id AND user_id = ? AND chat_id = ?", $keys);
                }
                $api('unbanChatMember', $params + ['only_if_banned' => true]);
                $this->query('DELETE FROM bot_managed_members WHERE {{store}} = store_id AND user_id = ? AND chat_id = ?', $keys);
                $processed++;
            } catch (TelegramError $exception) {
                error_log($exception->getMessage());
            }
        }

        return $processed;
    }
}
