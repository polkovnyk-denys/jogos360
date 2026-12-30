<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PDO;
use Throwable;

/**
 * Hybrid support for sellers in the main bot: AI first line (Gemini via gateway) with a hand-off to human
 * managers who answer through the same main bot. Statuses: ai_active -> waiting_for_manager -> manager_active -> resolved.
 */
trait HybridSupport
{
    private const SUP_OPEN = ['ai_active', 'waiting_for_manager', 'manager_active'];

    private const SUP_HANDOFF_MAX_ATTEMPTS = 12;

    private const SUP_HISTORY_PHOTOS = 15;

    private ?string $supError = null;

    /** Telegram `from` of the update being handled (name/username for the ticket card). */
    private array $supSender = [];

    // ───────────────────────── configuration & helpers ─────────────────────────

    private function supEnabled(): bool
    {
        return (bool) config('bot.ai_support_enabled', true) && AiSupportService::isConfigured();
    }

    /** @return list<int> */
    private function supManagerIds(): array
    {
        $extra = array_map('intval', preg_split('/[\s,]+/', (string) config('bot.ai_support_manager_ids', ''), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter([...$this->admins, ...$extra], static fn (int $id): bool => $id > 0)));
    }

    private function isSupportManager(int $user): bool
    {
        return in_array($user, $this->supManagerIds(), true);
    }

    /** @return list<int> */
    private function supRecipients(array $ticket): array
    {
        return array_values(array_filter(
            $this->supManagerIds(),
            static fn (int $id): bool => $id !== (int) $ticket['user_id'],
        ));
    }

    private function supNumber(int $id): string
    {
        return sprintf('#SUP-%04d', $id);
    }

    private function supLocale(int $user): string
    {
        $lang = $this->query('SELECT lang FROM bot_platform_authors WHERE user_id = ?', [$user])->fetchColumn();

        return BotLocale::resolve(is_string($lang) ? $lang : null);
    }

    private function supT(int $user, string $key, array $replace = []): string
    {
        return BotLocale::adminText($this->supLocale($user), $key, $replace);
    }

    private function supSeen(array $update): bool
    {
        $id = $update['update_id'] ?? null;
        if (! is_int($id)) {
            return false;
        }

        return ! Cache::add("bot:support:update:{$id}", 1, 3600);
    }

    private function supTg(string $method, array $params): mixed
    {
        $this->supError = null;
        try {
            return ($this->controller)($method, $params);
        } catch (TelegramError $exception) {
            $this->supError = mb_strimwidth($exception->getMessage(), 0, 160, '…', 'UTF-8');

            return null;
        }
    }

    /** Send a text message; returns the Telegram message id or null on failure. */
    private function supSendText(int $chat, string $text, array $buttons = [], bool $boldHeading = false): ?int
    {
        $payload = ['chat_id' => $chat, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        if ($buttons !== []) {
            $payload['reply_markup'] = ['inline_keyboard' => $buttons];
        }
        $entities = $boldHeading ? TelegramApi::boldHeadingEntities($text) : [];
        if ($entities !== []) {
            $payload['entities'] = $entities;
        }
        $result = $this->supTg('sendMessage', $payload);
        if ($result === null) {
            return null;
        }

        return is_array($result) ? (int) ($result['message_id'] ?? 0) : 0;
    }

    /** Send long text as several messages (last chunk gets the buttons). */
    private function supSendLong(int $chat, string $text, array $buttons = []): bool
    {
        $chunks = $this->supChunks($text);
        $ok = false;
        foreach ($chunks as $i => $chunk) {
            $sent = $this->supSendText($chat, $chunk, $i === count($chunks) - 1 ? $buttons : []);
            $ok = $ok || $sent !== null;
        }

        return $ok;
    }

    /** @return list<string> */
    private function supChunks(string $text, int $size = 3800): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $chunks = [];
        while (mb_strlen($text, 'UTF-8') > $size) {
            $cut = mb_strrpos(mb_substr($text, 0, $size, 'UTF-8'), "\n", 0, 'UTF-8');
            $cut = $cut !== false && $cut > $size / 2 ? $cut : $size;
            $chunks[] = trim(mb_substr($text, 0, $cut, 'UTF-8'));
            $text = trim(mb_substr($text, $cut, null, 'UTF-8'));
        }
        $chunks[] = $text;

        return array_values(array_filter($chunks, static fn (string $c): bool => $c !== ''));
    }

    /** Send an attachment by Telegram file_id (photo or image document) with a caption. */
    private function supSendAttachment(int $chat, string $type, string $fileId, string $caption, array $buttons = []): bool
    {
        $caption = mb_strimwidth($caption, 0, 1000, '…', 'UTF-8');
        $payload = ['chat_id' => $chat, $type === 'photo' ? 'photo' : 'document' => $fileId];
        if ($caption !== '') {
            $payload['caption'] = $caption;
        }
        if ($buttons !== []) {
            $payload['reply_markup'] = ['inline_keyboard' => $buttons];
        }

        return $this->supTg($type === 'photo' ? 'sendPhoto' : 'sendDocument', $payload) !== null;
    }

    private function supClearKeyboard(int $chat, ?int $messageId): void
    {
        if ($messageId === null || $messageId <= 0) {
            return;
        }
        $this->supTg('editMessageReplyMarkup', [
            'chat_id' => $chat,
            'message_id' => $messageId,
            'reply_markup' => ['inline_keyboard' => []],
        ]);
    }

    private function supAnswer(?array $callback, ?string $text = null, bool $alert = false): void
    {
        if ($callback === null) {
            return;
        }
        $params = ['callback_query_id' => $callback['id']];
        if ($text !== null) {
            $params['text'] = $text;
            $params['show_alert'] = $alert;
        }
        $this->supTg('answerCallbackQuery', $params);
    }

    private function supTyping(int $chat): void
    {
        $this->supTg('sendChatAction', ['chat_id' => $chat, 'action' => 'typing']);
    }

    private function supHomeRow(int $user): array
    {
        return [['text' => $this->supT($user, 'btn_home'), 'callback_data' => 'projects:0']];
    }

    private function supAiButtons(int $user, int $ticketId): array
    {
        return [
            [['text' => $this->supT($user, 'sup_btn_resolved'), 'callback_data' => "sup_ok:{$ticketId}"]],
            [['text' => $this->supT($user, 'sup_btn_manager'), 'callback_data' => "sup_mgr:{$ticketId}"]],
        ];
    }

    // ───────────────────────── tickets & messages ─────────────────────────

    private function supTicket(int $id): ?array
    {
        $row = $this->query('SELECT * FROM bot_ai_support_tickets WHERE id = ?', [$id])->fetch();

        return $row ?: null;
    }

    private function supOpenTicket(int $user): ?array
    {
        $row = $this->query(
            "SELECT * FROM bot_ai_support_tickets WHERE user_id = ? AND status IN ('ai_active', 'waiting_for_manager', 'manager_active') ORDER BY id DESC LIMIT 1",
            [$user],
        )->fetch();

        return $row ?: null;
    }

    private function supProjectFor(int $user): ?int
    {
        $id = $this->query('SELECT project_id FROM bot_selections WHERE user_id = ?', [$user])->fetchColumn();
        if ($id === false) {
            $owned = $this->query('SELECT project_id FROM bot_project_owners WHERE user_id = ?', [$user])->fetchAll(PDO::FETCH_COLUMN);
            $id = count($owned) === 1 ? $owned[0] : null;
        }

        return $id === false || $id === null ? null : (int) $id;
    }

    private function supCreateTicket(int $user): array
    {
        $now = time();
        $name = isset($this->supSender['first_name']) ? mb_substr((string) $this->supSender['first_name'], 0, 128, 'UTF-8') : null;
        $username = isset($this->supSender['username']) ? mb_substr((string) $this->supSender['username'], 0, 64, 'UTF-8') : null;
        $this->query(
            'INSERT INTO bot_ai_support_tickets (user_id, telegram_chat_id, project_id, source_bot_id, status, language, user_first_name, user_username, created_at, updated_at)
             VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?)',
            [$user, $user, $this->supProjectFor($user), 'ai_active', $this->supLocale($user), $name, $username, $now, $now],
        );
        $id = (int) $this->database->lastInsertId();
        AdminNotificationSettings::notifyAdmins(AdminNotificationSettings::TYPE_SUPPORT, [
            'ticket_id' => (string) $id,
            'user_id' => (string) $user,
            'name' => $name !== null && $name !== '' ? $name : '—',
        ]);

        return $this->supTicket($id) ?? throw new \RuntimeException('Support ticket was not created.');
    }

    /** Open (or continue) the user's current ticket under a lock so double taps do not create duplicates. */
    private function supEnsureTicket(int $user): array
    {
        $lock = Cache::lock("bot:ai_support:open:{$user}", 10);
        $lock->block(3);
        try {
            return $this->supOpenTicket($user) ?? $this->supCreateTicket($user);
        } finally {
            $lock->release();
        }
    }

    private function supAddMessage(int $ticketId, string $sender, ?int $senderId, string $type, ?string $content, ?string $ref = null, ?int $telegramId = null, int $processed = 1): int
    {
        $this->query(
            'INSERT INTO bot_ai_support_messages (ticket_id, sender_type, sender_id, message_type, content, attachment_reference, telegram_message_id, ai_processed, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$ticketId, $sender, $senderId, $type, $content, $ref, $telegramId, $processed, time()],
        );
        $id = (int) $this->database->lastInsertId();
        $this->query('UPDATE bot_ai_support_tickets SET updated_at = ? WHERE id = ?', [time(), $ticketId]);

        return $id;
    }

    /**
     * Atomic status change: succeeds only if the ticket is still in one of the allowed source statuses.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $extra  trusted column => value pairs
     */
    private function supTransition(int $id, array $from, string $to, array $extra = []): bool
    {
        $sets = ['status = ?', 'updated_at = ?'];
        $params = [$to, time()];
        foreach ($extra as $column => $value) {
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        $in = implode(',', array_fill(0, count($from), '?'));
        $statement = $this->query(
            'UPDATE bot_ai_support_tickets SET '.implode(', ', $sets)." WHERE id = ? AND status IN ({$in})",
            [...$params, $id, ...$from],
        );

        return $statement->rowCount() > 0;
    }

    /** @return array{type: string, text: string, ref: ?string}|null */
    private function supParseIncoming(array $message): ?array
    {
        $caption = trim((string) ($message['caption'] ?? ''));
        if (! empty($message['photo']) && is_array($message['photo'])) {
            $largest = end($message['photo']);
            if (is_array($largest) && is_string($largest['file_id'] ?? null)) {
                return ['type' => 'photo', 'text' => mb_substr($caption, 0, 1024, 'UTF-8'), 'ref' => $largest['file_id']];
            }
        }
        $document = $message['document'] ?? null;
        if (is_array($document) && is_string($document['file_id'] ?? null)
            && str_starts_with((string) ($document['mime_type'] ?? ''), 'image/')) {
            return ['type' => 'document', 'text' => mb_substr($caption, 0, 1024, 'UTF-8'), 'ref' => $document['file_id']];
        }
        $text = trim((string) ($message['text'] ?? ''));
        if ($text !== '') {
            return ['type' => 'text', 'text' => mb_substr($text, 0, 4000, 'UTF-8'), 'ref' => null];
        }

        return null;
    }

    private function supProjectName(?int $projectId): string
    {
        if ($projectId === null || $projectId <= 0) {
            return '—';
        }
        $name = $this->query('SELECT name FROM bot_projects WHERE id = ?', [$projectId])->fetchColumn();

        return is_string($name) && $name !== '' ? $name : "#{$projectId}";
    }

    /** Safe, non-secret context about the user's project. */
    private function supProjectContext(?int $projectId): ?string
    {
        if ($projectId === null || $projectId <= 0) {
            return null;
        }
        $project = $this->query('SELECT name, username, bot_id FROM bot_projects WHERE id = ?', [$projectId])->fetch();
        if (! $project) {
            return null;
        }
        $products = (int) $this->query('SELECT COUNT(*) FROM bot_products WHERE store_id = ?', [$projectId])->fetchColumn();
        $tariffs = (int) $this->query('SELECT COUNT(*) FROM bot_tariffs WHERE store_id = ?', [$projectId])->fetchColumn();
        $bot = $project['bot_id'] !== null && $project['username'] ? 'yes (@'.$project['username'].')' : 'no';

        return "Project name: {$project['name']}\nTelegram bot connected: {$bot}\nProducts: {$products}\nTariff plans: {$tariffs}";
    }

    // ───────────────────────── user flow ─────────────────────────

    /** Called when the seller taps «Поддержка». */
    private function supOpen(int $user): void
    {
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$user]);
        $ticket = $this->supEnsureTicket($user);
        $this->select($user, null);
        $this->setAuthorInputState($user, 'ai_support');
        $id = (int) $ticket['id'];
        if ($ticket['status'] === 'ai_active') {
            $this->supSendText($user, $this->supT($user, 'sup_intro'), [$this->supHomeRow($user)], true);

            return;
        }
        $this->supSendText($user, $this->supT($user, 'sup_waiting_manager', ['number' => $this->supNumber($id)]), [
            [['text' => $this->supT($user, 'sup_btn_resolved'), 'callback_data' => "sup_ok:{$id}"]],
            $this->supHomeRow($user),
        ]);
    }

    /** Should a plain (non-command) message from this user be routed to support? */
    private function supRoutesUserMessage(int $user, ?string $state): bool
    {
        if ($state === 'ai_support') {
            return true;
        }
        if ($state !== null) {
            return false;
        }
        if ($this->query('SELECT 1 FROM bot_selections WHERE user_id = ?', [$user])->fetchColumn() !== false) {
            return false;
        }
        $ticket = $this->supOpenTicket($user);

        return $ticket !== null && $ticket['status'] !== 'ai_active';
    }

    private function supHandleUserMessage(int $user, array $update, array $message): bool
    {
        if ($this->supSeen($update)) {
            return true;
        }
        try {
            $parsed = $this->supParseIncoming($message);
            if ($parsed === null) {
                $this->supSendText($user, $this->supT($user, 'sup_unsupported'), [$this->supHomeRow($user)]);

                return true;
            }
            $ticket = $this->supEnsureTicket($user);
            $ticketId = (int) $ticket['id'];
            $telegramId = isset($message['message_id']) ? (int) $message['message_id'] : null;
            if ($telegramId !== null && $this->query(
                "SELECT 1 FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user' AND telegram_message_id = ?",
                [$ticketId, $telegramId],
            )->fetchColumn() !== false) {
                return true;
            }
            $type = $parsed['type'] === 'text' ? 'text' : $parsed['type'];
            if ($ticket['status'] === 'ai_active') {
                $messageId = $this->supAddMessage($ticketId, 'user', $user, $type, $parsed['text'], $parsed['ref'], $telegramId, 0);
                app()->terminating(function () use ($ticketId, $messageId): void {
                    $this->supRunAi($ticketId, $messageId);
                });

                return true;
            }
            $this->supAddMessage($ticketId, 'user', $user, $type, $parsed['text'], $parsed['ref'], $telegramId);
            if ($ticket['handoff_delivered_at'] !== null && ! $this->supForwardToManagers($ticket, $parsed)) {
                $this->supSendText($user, $this->supT($user, 'sup_deliver_failed_user'));
            }

            return true;
        } catch (Throwable $exception) {
            Cache::forget('bot:support:update:'.($update['update_id'] ?? ''));
            throw $exception;
        }
    }

    private function supHandleUserCallback(int $user, array $update, string $data, array $callback): bool
    {
        if (! preg_match('/^sup_(ok|mgr):([1-9][0-9]{0,17})$/D', $data, $match)) {
            return false;
        }
        if ($this->supSeen($update)) {
            return true;
        }
        $ticketId = (int) $match[2];
        $ticket = $this->supTicket($ticketId);
        $callbackMessageId = isset($callback['message']['message_id']) ? (int) $callback['message']['message_id'] : null;
        if (! $ticket || (int) $ticket['user_id'] !== $user) {
            $this->supAnswer($callback, $this->supT($user, 'sup_denied'), true);

            return true;
        }

        if ($match[1] === 'ok') {
            $wasHandedOff = $ticket['status'] !== 'ai_active';
            if (! $this->supTransition($ticketId, self::SUP_OPEN, 'resolved', ['resolved_at' => time(), 'resolved_by' => 'user'])) {
                $this->supAnswer($callback, $this->supT($user, 'sup_already'), true);
                $this->supClearKeyboard($user, $callbackMessageId);

                return true;
            }
            $this->supAnswer($callback);
            $this->supClearKeyboard($user, $callbackMessageId);
            $this->supClearKeyboard($user, $ticket['last_ai_message_id'] !== null ? (int) $ticket['last_ai_message_id'] : null);
            $this->supAddMessage($ticketId, 'system', null, 'text', 'resolved_by_user');
            $this->setAuthorInputState($user, null);
            $this->supDropReplySessions($ticketId);
            $this->supDisableCards($ticketId);
            if ($wasHandedOff) {
                $this->supNotifyManagers($ticketId, 'sup_manager_closed_notice', 'sup_who_user');
            }
            $this->supSendText($user, $this->supT($user, 'sup_thanks'), [$this->supHomeRow($user)]);

            return true;
        }

        if ($this->supRecipients($ticket) === []) {
            $this->supAnswer($callback, $this->supT($user, 'sup_handoff_none'), true);

            return true;
        }
        if (! $this->supTransition($ticketId, ['ai_active'], 'waiting_for_manager', ['handoff_next_at' => time()])) {
            $this->supAnswer($callback, $this->supT($user, 'sup_already'), true);
            $this->supClearKeyboard($user, $callbackMessageId);

            return true;
        }
        $this->supAnswer($callback);
        $this->supClearKeyboard($user, $callbackMessageId);
        $this->supClearKeyboard($user, $ticket['last_ai_message_id'] !== null ? (int) $ticket['last_ai_message_id'] : null);
        $this->supAddMessage($ticketId, 'system', null, 'text', 'handoff_requested');
        $this->setAuthorInputState($user, 'ai_support');
        app()->terminating(function () use ($ticketId): void {
            $this->supSafe(fn () => $this->supDeliverHandoff($ticketId));
        });

        return true;
    }

    // ───────────────────────── AI processing ─────────────────────────

    /** Debounced background processing of everything the user wrote since the last AI answer. */
    private function supRunAi(int $ticketId, int $messageId): void
    {
        $this->supSafe(function () use ($ticketId, $messageId): void {
            $ticket = $this->supTicket($ticketId);
            if (! $ticket) {
                return;
            }
            $user = (int) $ticket['user_id'];
            $this->supTyping($user);
            $debounce = max(0, (int) config('bot.ai_support_debounce_seconds', 2));
            if ($debounce > 0) {
                sleep($debounce);
            }
            $latest = (int) $this->query(
                "SELECT MAX(id) FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user'",
                [$ticketId],
            )->fetchColumn();
            if ($latest > $messageId) {
                return; // a newer message started its own debounce window
            }
            for ($round = 0; $round < 3; $round++) {
                $lock = Cache::lock("bot:ai_support:ticket:{$ticketId}", 120);
                if (! $lock->get()) {
                    return;
                }
                try {
                    $processed = $this->supProcessPending($ticketId);
                } finally {
                    $lock->release();
                }
                if (! $processed || $this->supPendingCount($ticketId) === 0) {
                    return;
                }
            }
        });
    }

    private function supPendingCount(int $ticketId): int
    {
        return (int) $this->query(
            "SELECT COUNT(*) FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user' AND ai_processed = 0",
            [$ticketId],
        )->fetchColumn();
    }

    private function supMarkProcessed(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->query("UPDATE bot_ai_support_messages SET ai_processed = 1 WHERE id IN ({$in})", array_values($ids));
    }

    private function supProcessPending(int $ticketId): bool
    {
        $ticket = $this->supTicket($ticketId);
        $pending = $ticket ? $this->query(
            "SELECT * FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user' AND ai_processed = 0 ORDER BY id",
            [$ticketId],
        )->fetchAll() : [];
        if (! $ticket || $pending === []) {
            return false;
        }
        $ids = array_map(static fn (array $m): int => (int) $m['id'], $pending);
        if ($ticket['status'] !== 'ai_active') {
            $this->supMarkProcessed($ids);

            return false;
        }
        $user = (int) $ticket['user_id'];

        $limitKey = "ai_support:{$user}";
        if (RateLimiter::tooManyAttempts($limitKey, max(1, (int) config('bot.ai_support_rate_limit', 8)))) {
            $this->supMarkProcessed($ids);
            $this->supSendText($user, $this->supT($user, 'sup_rate_limited'));

            return true;
        }
        RateLimiter::hit($limitKey, 60);
        $this->supTyping($user);

        $lines = [];
        $images = [];
        foreach ($pending as $message) {
            $content = trim((string) $message['content']);
            if (($message['attachment_reference'] ?? '') !== '') {
                $images[] = (string) $message['attachment_reference'];
                $content = trim('[screenshot] '.$content);
            }
            if ($content !== '') {
                $lines[] = $content;
            }
        }
        $prompt = $lines === [] ? '[screenshot]' : implode("\n", $lines);
        $image = null;
        if ($images !== []) {
            $image = $this->supLoadImage(end($images));
            if (count($images) > 1) {
                $prompt .= "\n\n[Note: the user attached ".count($images).' images; only the latest one is visible to you.]';
            }
            if ($image === null) {
                $prompt .= "\n\n[Note: an attached image could not be processed (unsupported format or too large). Ask the user to describe it in text.]";
            }
        }

        $budget = max(1000, (int) config('bot.ai_support_context_max_chars', 12000) - mb_strlen($prompt, 'UTF-8'));
        [$history, $older] = $this->supBuildHistory($ticket, (int) $pending[0]['id'], $budget);
        $recentUserText = implode(' ', array_map(static fn (array $h): string => $h['role'] === 'user' ? $h['content'] : '', $history));
        $system = AiSupportService::systemPrompt(
            (string) $ticket['language'],
            $prompt.' '.$recentUserText,
            $this->supProjectContext($ticket['project_id'] !== null ? (int) $ticket['project_id'] : null),
        );

        $result = AiSupportService::reply($system, $prompt, $history, $image);
        $this->supMarkProcessed($ids);
        // The status may have changed (e.g. hand-off) while Gemini was thinking.
        $fresh = $this->supTicket($ticketId);
        if (! $fresh || $fresh['status'] !== 'ai_active') {
            return true;
        }

        if (! ($result['ok'] ?? false)) {
            $this->supAddMessage($ticketId, 'system', null, 'text', 'ai_error');
            $this->supSendText($user, $this->supT($user, 'sup_ai_error'), [
                [['text' => $this->supT($user, 'sup_btn_manager'), 'callback_data' => "sup_mgr:{$ticketId}"]],
            ]);

            return true;
        }

        $answer = (string) $result['text'];
        $this->supClearKeyboard($user, $fresh['last_ai_message_id'] !== null ? (int) $fresh['last_ai_message_id'] : null);
        $sentId = $this->supSendText($user, $answer, $this->supAiButtons($user, $ticketId));
        $this->supAddMessage($ticketId, 'ai', null, 'text', $answer, null, $sentId);
        if ($sentId !== null) {
            $this->query('UPDATE bot_ai_support_tickets SET last_ai_message_id = ? WHERE id = ?', [$sentId, $ticketId]);
        }
        $this->supSafe(fn () => $this->supMaybeRefreshSummary($ticketId, $older));

        return true;
    }

    /** @return array{0: list<array{role: string, content: string}>, 1: int} history and number of older messages left out */
    private function supBuildHistory(array $ticket, int $beforeId, int $budget): array
    {
        $ticketId = (int) $ticket['id'];
        $limit = max(1, (int) config('bot.ai_support_context_messages', 10));
        $rows = $this->query(
            "SELECT sender_type, message_type, content FROM bot_ai_support_messages
             WHERE ticket_id = ? AND id < ? AND sender_type IN ('user', 'ai') ORDER BY id DESC LIMIT ?",
            [$ticketId, $beforeId, $limit],
        )->fetchAll();
        $total = (int) $this->query(
            "SELECT COUNT(*) FROM bot_ai_support_messages WHERE ticket_id = ? AND id < ? AND sender_type IN ('user', 'ai')",
            [$ticketId, $beforeId],
        )->fetchColumn();

        $history = [];
        $used = 0;
        foreach ($rows as $row) {
            $content = trim((string) $row['content']);
            if ($row['message_type'] !== 'text') {
                $content = trim('[screenshot] '.$content);
            }
            if ($content === '') {
                continue;
            }
            $length = mb_strlen($content, 'UTF-8');
            if ($used + $length > $budget && $history !== []) {
                break;
            }
            array_unshift($history, [
                'role' => $row['sender_type'] === 'ai' ? 'assistant' : 'user',
                'content' => mb_strimwidth($content, 0, $budget, '…', 'UTF-8'),
            ]);
            $used += $length;
        }
        $older = max(0, $total - count($history));
        if ($older > 0) {
            $summary = trim((string) $ticket['summary']);
            if ($summary === '') {
                $firstUser = $this->query(
                    "SELECT content FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user' ORDER BY id LIMIT 2",
                    [$ticketId],
                )->fetchAll(PDO::FETCH_COLUMN);
                $summary = mb_strimwidth(implode(' / ', array_map('strval', $firstUser)), 0, 500, '…', 'UTF-8');
            }
            if ($summary !== '') {
                array_unshift($history, ['role' => 'system', 'content' => 'Summary of the earlier part of this support conversation: '.$summary]);
            }
        }

        return [$history, $older];
    }

    private function supMaybeRefreshSummary(int $ticketId, int $older): void
    {
        $ticket = $this->supTicket($ticketId);
        if (! $ticket || $older < 6) {
            return;
        }
        $total = (int) $this->query("SELECT COUNT(*) FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type IN ('user', 'ai')", [$ticketId])->fetchColumn();
        if ($total - (int) $ticket['summary_message_count'] < 10) {
            return;
        }
        $result = AiSupportService::summarize($this->supTranscript($ticketId, 60));
        if ($result['ok'] ?? false) {
            $this->query(
                'UPDATE bot_ai_support_tickets SET summary = ?, summary_message_count = ? WHERE id = ?',
                [mb_strimwidth((string) $result['text'], 0, 900, '…', 'UTF-8'), $total, $ticketId],
            );
        }
    }

    /** Plain transcript used as input for summaries (internal, not shown to users). */
    private function supTranscript(int $ticketId, int $maxMessages = 40): string
    {
        $rows = $this->query(
            "SELECT sender_type, message_type, content FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type <> 'system' ORDER BY id DESC LIMIT ?",
            [$ticketId, $maxMessages],
        )->fetchAll();
        $lines = [];
        foreach (array_reverse($rows) as $row) {
            $label = match ($row['sender_type']) {
                'ai' => 'AI',
                'manager' => 'Manager',
                default => 'User',
            };
            $content = trim(($row['message_type'] !== 'text' ? '[screenshot] ' : '').trim((string) $row['content']));
            if ($content !== '') {
                $lines[] = "{$label}: ".mb_strimwidth($content, 0, 800, '…', 'UTF-8');
            }
        }

        return implode("\n", $lines);
    }

    /** Download a Telegram image and return a data URI the AI gateway accepts, or null. */
    private function supLoadImage(string $fileId): ?string
    {
        try {
            [$bytes, , $mime] = $this->controller->downloadMedia($fileId);
        } catch (Throwable) {
            return null;
        }
        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (! in_array($mime, $allowed, true) || strlen($bytes) > max(1024, (int) config('bot.ai_support_image_max_bytes', 10 * 1024 * 1024))) {
            return null;
        }

        return "data:{$mime};base64,".base64_encode($bytes);
    }

    private function supSafe(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            // Never include request payloads or credentials in logs.
            error_log('AI support: '.get_class($exception).': '.mb_strimwidth($exception->getMessage(), 0, 200, '…', 'UTF-8'));
        }
    }

    // ───────────────────────── hand-off to managers ─────────────────────────

    private function supBuildSummary(array $ticket): string
    {
        $result = AiSupportService::summarize($this->supTranscript((int) $ticket['id']));
        if ($result['ok'] ?? false) {
            return mb_strimwidth((string) $result['text'], 0, 900, '…', 'UTF-8');
        }
        $first = $this->query(
            "SELECT content FROM bot_ai_support_messages WHERE ticket_id = ? AND sender_type = 'user' AND content <> '' ORDER BY id LIMIT 3",
            [(int) $ticket['id']],
        )->fetchAll(PDO::FETCH_COLUMN);

        return mb_strimwidth(implode(' / ', array_map('strval', $first)), 0, 600, '…', 'UTF-8');
    }

    private function supCardText(array $ticket, int $manager): string
    {
        $locale = $this->supLocale($manager);
        $name = trim((string) ($ticket['user_first_name'] ?? ''));
        $username = trim((string) ($ticket['user_username'] ?? ''));
        $language = BotLocale::NAMES[$ticket['language']] ?? $ticket['language'];
        $date = (new DateTimeImmutable('@'.(int) $ticket['created_at']))->setTimezone($this->timezone)->format('d.m.Y H:i');
        $summary = trim((string) $ticket['summary']);

        return BotLocale::adminText($locale, 'sup_card', [
            'number' => $this->supNumber((int) $ticket['id']),
            'name' => $name !== '' ? $name : ($username !== '' ? $username : (string) $ticket['user_id']),
            'username' => $username !== '' ? '@'.$username : '—',
            'tg' => (string) $ticket['user_id'],
            'project' => $this->supProjectName($ticket['project_id'] !== null ? (int) $ticket['project_id'] : null),
            'lang' => $language.' ('.$ticket['language'].')',
            'date' => $date,
            'status' => BotLocale::adminText($locale, 'sup_status_'.$ticket['status']),
            'summary' => $summary !== '' ? $summary : '—',
        ]);
    }

    private function supManagerButtons(int $manager, int $ticketId): array
    {
        $locale = $this->supLocale($manager);

        return [
            [
                ['text' => BotLocale::adminText($locale, 'btn_sup_reply'), 'callback_data' => "sup_reply:{$ticketId}"],
                ['text' => BotLocale::adminText($locale, 'btn_sup_history'), 'callback_data' => "sup_hist:{$ticketId}"],
            ],
            [['text' => BotLocale::adminText($locale, 'btn_sup_close'), 'callback_data' => "sup_close:{$ticketId}"]],
        ];
    }

    /** Deliver the ticket card + full history to managers; confirm to the user only after real delivery. */
    private function supDeliverHandoff(int $ticketId): void
    {
        $lock = Cache::lock("bot:ai_support:handoff:{$ticketId}", 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $ticket = $this->supTicket($ticketId);
            if (! $ticket || $ticket['status'] !== 'waiting_for_manager' || $ticket['handoff_delivered_at'] !== null) {
                return;
            }
            $user = (int) $ticket['user_id'];
            $attempts = (int) $ticket['handoff_attempts'] + 1;
            if (trim((string) $ticket['summary']) === '' || $attempts === 1) {
                $summary = $this->supBuildSummary($ticket);
                $this->query('UPDATE bot_ai_support_tickets SET summary = ? WHERE id = ?', [$summary, $ticketId]);
                $ticket['summary'] = $summary;
            }

            $cards = json_decode((string) $ticket['manager_cards'], true);
            $cards = is_array($cards) ? $cards : [];
            $delivered = false;
            foreach ($this->supRecipients($ticket) as $manager) {
                $messageId = $this->supSendText($manager, $this->supCardText($ticket, $manager), $this->supManagerButtons($manager, $ticketId));
                if ($messageId === null) {
                    continue;
                }
                $delivered = true;
                $cards[$manager] = $messageId;
                $this->supSendHistory($ticket, $manager);
            }
            $this->supSendNotifyChatCopy($ticket);

            $cardsJson = json_encode($cards, JSON_THROW_ON_ERROR);
            if ($delivered) {
                $this->query(
                    'UPDATE bot_ai_support_tickets SET handoff_delivered_at = ?, handoff_attempts = ?, handoff_next_at = NULL, manager_cards = ? WHERE id = ?',
                    [time(), $attempts, $cardsJson, $ticketId],
                );
                $this->supSendText($user, $this->supT($user, 'sup_handoff_done'), [$this->supHomeRow($user)]);

                return;
            }
            $next = $attempts >= self::SUP_HANDOFF_MAX_ATTEMPTS ? null : time() + min(3600, 60 * (2 ** min($attempts, 6)));
            $this->query(
                'UPDATE bot_ai_support_tickets SET handoff_attempts = ?, handoff_next_at = ?, manager_cards = ? WHERE id = ?',
                [$attempts, $next, $cardsJson, $ticketId],
            );
            if ($attempts === 1) {
                $this->supSendText($user, $this->supT($user, 'sup_handoff_pending'), [$this->supHomeRow($user)]);
            }
        } finally {
            $lock->release();
        }
    }

    private function supSendNotifyChatCopy(array $ticket): void
    {
        $chat = trim((string) config('bot.ai_support_notify_chat_id', ''));
        if ($chat === '' || ! preg_match('/^-?[0-9]{5,20}$/D', $chat)) {
            return;
        }
        $this->supSendText((int) $chat, $this->supCardText($ticket, (int) ($this->supManagerIds()[0] ?? 0)));
    }

    /** Re-send the full conversation (text transcript + photos/screenshots) to one manager. */
    private function supSendHistory(array $ticket, int $manager): bool
    {
        $ticketId = (int) $ticket['id'];
        $locale = $this->supLocale($manager);
        $rows = $this->query('SELECT * FROM bot_ai_support_messages WHERE ticket_id = ? ORDER BY id', [$ticketId])->fetchAll();
        $attachments = array_values(array_filter($rows, static fn (array $r): bool => ($r['attachment_reference'] ?? '') !== ''));
        $keep = array_flip(array_map(
            static fn (array $r): int => (int) $r['id'],
            array_slice($attachments, -self::SUP_HISTORY_PHOTOS),
        ));
        $name = trim((string) ($ticket['user_first_name'] ?? '')) ?: ((string) ($ticket['user_username'] ?? '') ?: (string) $ticket['user_id']);

        $buffer = BotLocale::adminText($locale, 'sup_history_header', ['number' => $this->supNumber($ticketId)])."\n";
        if (count($attachments) > self::SUP_HISTORY_PHOTOS) {
            $buffer .= BotLocale::adminText($locale, 'sup_history_truncated', ['count' => self::SUP_HISTORY_PHOTOS])."\n";
        }
        $ok = false;
        $flush = function () use (&$buffer, $manager, &$ok): void {
            foreach ($this->supChunks($buffer) as $chunk) {
                $ok = $this->supSendText($manager, $chunk) !== null || $ok;
            }
            $buffer = '';
        };
        foreach ($rows as $row) {
            if ($row['sender_type'] === 'system') {
                continue;
            }
            $label = match ($row['sender_type']) {
                'ai' => BotLocale::adminText($locale, 'sup_sender_ai'),
                'manager' => BotLocale::adminText($locale, 'sup_sender_manager'),
                default => $name,
            };
            $time = (new DateTimeImmutable('@'.(int) $row['created_at']))->setTimezone($this->timezone)->format('d.m H:i');
            $content = trim((string) $row['content']);
            $hasFile = ($row['attachment_reference'] ?? '') !== '';
            if ($hasFile && isset($keep[(int) $row['id']])) {
                $flush();
                $ok = $this->supSendAttachment($manager, (string) $row['message_type'], (string) $row['attachment_reference'], "[{$time}] {$label}: {$content}") || $ok;
                usleep(50_000);

                continue;
            }
            $buffer .= "\n[{$time}] {$label}: ".($hasFile ? '📷 ' : '').$content;
        }
        $flush();

        return $ok;
    }

    /** Forward a user's follow-up message to the assigned manager (or all managers when nobody has taken the ticket). */
    private function supForwardToManagers(array $ticket, array $parsed): bool
    {
        $ticketId = (int) $ticket['id'];
        $assigned = $ticket['assigned_manager_id'] !== null ? (int) $ticket['assigned_manager_id'] : null;
        $targets = $assigned !== null && in_array($assigned, $this->supManagerIds(), true) ? [$assigned] : $this->supRecipients($ticket);
        $name = trim((string) ($ticket['user_first_name'] ?? '')) ?: ((string) ($ticket['user_username'] ?? '') ?: (string) $ticket['user_id']);
        $delivered = false;
        foreach ($targets as $manager) {
            $header = BotLocale::adminText($this->supLocale($manager), 'sup_user_message', ['number' => $this->supNumber($ticketId), 'name' => $name]);
            $buttons = [[['text' => BotLocale::adminText($this->supLocale($manager), 'btn_sup_reply'), 'callback_data' => "sup_reply:{$ticketId}"]]];
            if ($parsed['ref'] !== null) {
                $sent = $this->supSendAttachment($manager, $parsed['type'], $parsed['ref'], trim($header."\n\n".$parsed['text']), $buttons);
            } else {
                $sent = $this->supSendText($manager, $header."\n\n".$parsed['text'], $buttons) !== null;
            }
            $delivered = $delivered || $sent;
        }

        return $delivered;
    }

    private function supDisableCards(int $ticketId): void
    {
        $ticket = $this->supTicket($ticketId);
        $cards = $ticket ? json_decode((string) $ticket['manager_cards'], true) : null;
        foreach (is_array($cards) ? $cards : [] as $manager => $messageId) {
            $this->supClearKeyboard((int) $manager, (int) $messageId);
        }
    }

    private function supNotifyManagers(int $ticketId, string $key, string $whoKey): void
    {
        $ticket = $this->supTicket($ticketId);
        $cards = $ticket ? json_decode((string) $ticket['manager_cards'], true) : null;
        foreach (is_array($cards) ? array_keys($cards) : [] as $manager) {
            $locale = $this->supLocale((int) $manager);
            $this->supSendText((int) $manager, BotLocale::adminText($locale, $key, [
                'number' => $this->supNumber($ticketId),
                'who' => BotLocale::adminText($locale, $whoKey),
            ]));
        }
    }

    private function supDropReplySessions(int $ticketId): void
    {
        $this->query('DELETE FROM bot_ai_support_reply_sessions WHERE ticket_id = ?', [$ticketId]);
    }

    // ───────────────────────── manager flow ─────────────────────────

    private function supReplySession(int $manager): ?int
    {
        $id = $this->query('SELECT ticket_id FROM bot_ai_support_reply_sessions WHERE manager_id = ?', [$manager])->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function supSetReplySession(int $manager, ?int $ticketId): void
    {
        $this->query('DELETE FROM bot_ai_support_reply_sessions WHERE manager_id = ?', [$manager]);
        if ($ticketId !== null) {
            $this->query('INSERT INTO bot_ai_support_reply_sessions (manager_id, ticket_id, updated_at) VALUES (?, ?, ?)', [$manager, $ticketId, time()]);
        }
    }

    /** Entry point for managers (admins and AI_SUPPORT_MANAGER_IDS). Returns true when the update was consumed. */
    private function supHandleManager(int $user, array $update, ?array $message, ?array $callback, string $data, string $command, ?string $replyAction): bool
    {
        if (! $this->isSupportManager($user)) {
            return false;
        }
        $isSupportCallback = $callback !== null && preg_match('/^sup_(reply|hist|close|cancel)(?::([1-9][0-9]{0,17}))?$/D', $data, $match) === 1;
        $session = $this->supReplySession($user);

        if (! $isSupportCallback) {
            if ($session !== null && ($command !== '' || $callback !== null || $replyAction !== null)) {
                $this->supSetReplySession($user, null);
                if ($command === '/cancel') {
                    $this->supSendText($user, $this->supT($user, 'sup_reply_cancelled'));

                    return true;
                }
            }
            if ($session !== null && $callback === null && $command === '' && $replyAction === null && $message !== null) {
                return $this->supManagerReply($user, $update, $message, $session);
            }

            return false;
        }

        if ($this->supSeen($update)) {
            return true;
        }
        $action = $match[1];
        $ticketId = isset($match[2]) ? (int) $match[2] : 0;

        if ($action === 'cancel') {
            $this->supSetReplySession($user, null);
            $this->supAnswer($callback);
            $this->supSendText($user, $this->supT($user, 'sup_reply_cancelled'));

            return true;
        }
        $ticket = $this->supTicket($ticketId);
        if (! $ticket || (int) $ticket['user_id'] === $user) {
            $this->supAnswer($callback, $this->supT($user, 'sup_denied'), true);

            return true;
        }
        $number = $this->supNumber($ticketId);

        if ($action === 'hist') {
            $this->supAnswer($callback);
            $this->supSendHistory($ticket, $user);

            return true;
        }
        $handled = in_array($ticket['status'], ['waiting_for_manager', 'manager_active'], true);
        if (! $handled) {
            $this->supAnswer($callback, $this->supT($user, 'sup_reply_closed', ['number' => $number]), true);
            $messageId = isset($callback['message']['message_id']) ? (int) $callback['message']['message_id'] : null;
            $this->supClearKeyboard($user, $messageId);

            return true;
        }

        if ($action === 'reply') {
            $this->supSetReplySession($user, $ticketId);
            $this->supAnswer($callback);
            $this->supSendText($user, $this->supT($user, 'sup_reply_prompt', ['number' => $number]), [
                [['text' => $this->supT($user, 'btn_sup_cancel'), 'callback_data' => 'sup_cancel']],
            ]);

            return true;
        }

        // close
        if (! $this->supTransition($ticketId, ['waiting_for_manager', 'manager_active'], 'resolved', ['resolved_at' => time(), 'resolved_by' => 'manager'])) {
            $this->supAnswer($callback, $this->supT($user, 'sup_already'), true);

            return true;
        }
        $this->query('UPDATE bot_ai_support_tickets SET assigned_manager_id = COALESCE(assigned_manager_id, ?) WHERE id = ?', [$user, $ticketId]);
        $this->supAddMessage($ticketId, 'system', $user, 'text', 'resolved_by_manager');
        $this->supDropReplySessions($ticketId);
        $this->supDisableCards($ticketId);
        $this->supAnswer($callback);
        $this->supSendText($user, $this->supT($user, 'sup_closed_confirm', ['number' => $number]));
        $customer = (int) $ticket['user_id'];
        $this->setAuthorInputState($customer, null);
        $this->supSendText($customer, $this->supT($customer, 'sup_closed_by_manager', ['number' => $number]), [$this->supHomeRow($customer)]);

        return true;
    }

    private function supManagerReply(int $manager, array $update, array $message, int $ticketId): bool
    {
        if ($this->supSeen($update)) {
            return true;
        }
        $ticket = $this->supTicket($ticketId);
        $number = $this->supNumber($ticketId);
        if (! $ticket || ! in_array($ticket['status'], ['waiting_for_manager', 'manager_active'], true)) {
            $this->supSetReplySession($manager, null);
            $this->supSendText($manager, $this->supT($manager, 'sup_reply_closed', ['number' => $number]));

            return true;
        }
        $parsed = $this->supParseIncoming($message);
        if ($parsed === null) {
            $this->supSendText($manager, $this->supT($manager, 'sup_unsupported'));

            return true;
        }

        $this->supTransition($ticketId, ['waiting_for_manager'], 'manager_active', ['assigned_manager_id' => $manager]);
        $this->query('UPDATE bot_ai_support_tickets SET assigned_manager_id = COALESCE(assigned_manager_id, ?) WHERE id = ?', [$manager, $ticketId]);
        $this->supAddMessage($ticketId, 'manager', $manager, $parsed['type'], $parsed['text'], $parsed['ref'], isset($message['message_id']) ? (int) $message['message_id'] : null);

        $customer = (int) $ticket['user_id'];
        $prefix = $this->supT($customer, 'sup_manager_prefix');
        $body = $prefix.($parsed['text'] !== '' ? "\n\n".$parsed['text'] : '');
        if ($parsed['ref'] !== null) {
            $sent = $this->supSendAttachment($customer, $parsed['type'], $parsed['ref'], $body);
        } else {
            $sent = $this->supSendText($customer, $body, [], true) !== null;
        }
        if (! $sent) {
            $this->supSendText($manager, $this->supT($manager, 'sup_reply_failed', ['number' => $number, 'error' => $this->supError ?? '—']), [
                [['text' => $this->supT($manager, 'btn_sup_cancel'), 'callback_data' => 'sup_cancel']],
            ]);

            return true;
        }
        $this->setAuthorInputState($customer, 'ai_support');
        $this->supSendText($manager, $this->supT($manager, 'sup_reply_sent', ['number' => $number]), [
            [['text' => $this->supT($manager, 'btn_sup_cancel'), 'callback_data' => 'sup_cancel']],
        ]);

        return true;
    }

    // ───────────────────────── background maintenance ─────────────────────────

    /** Called from the scheduler: retry undelivered hand-offs and apply the retention policy. */
    private function supTick(): void
    {
        $this->supSafe(function (): void {
            $due = $this->query(
                "SELECT id FROM bot_ai_support_tickets WHERE status = 'waiting_for_manager' AND handoff_delivered_at IS NULL
                 AND handoff_next_at IS NOT NULL AND handoff_next_at <= ? AND handoff_attempts < ? ORDER BY id LIMIT 20",
                [time(), self::SUP_HANDOFF_MAX_ATTEMPTS],
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($due as $id) {
                $this->supSafe(fn () => $this->supDeliverHandoff((int) $id));
            }
        });
        $this->supSafe(function (): void {
            $days = (int) config('bot.ai_support_retention_days', 365);
            if ($days <= 0 || ! Cache::add('bot:ai_support:prune', 1, 86400)) {
                return;
            }
            $this->supPrune($days);
        });
    }

    /** Delete resolved tickets (with their messages) older than the retention period. */
    private function supPrune(int $days): int
    {
        $before = time() - $days * 86400;
        $ids = $this->query(
            "SELECT id FROM bot_ai_support_tickets WHERE status = 'resolved' AND resolved_at IS NOT NULL AND resolved_at < ?",
            [$before],
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $this->query("DELETE FROM bot_ai_support_reply_sessions WHERE ticket_id IN ({$in})", $chunk);
            $this->query("DELETE FROM bot_ai_support_messages WHERE ticket_id IN ({$in})", $chunk);
            $this->query("DELETE FROM bot_ai_support_tickets WHERE id IN ({$in})", $chunk);
        }

        return count($ids);
    }
}
