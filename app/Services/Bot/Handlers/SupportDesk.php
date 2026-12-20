<?php

declare(strict_types=1);

namespace App\Services\Bot\Handlers;

use App\Services\Bot\BotConfig;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramError;
use PDO;

trait SupportDesk
{
    private function canHandleTickets(int $user): bool
    {
        return in_array($user, $this->admins, true)
            || $this->row('SELECT 1 FROM {{read:support_agents}} WHERE user_id = ?', [$user]) !== null;
    }

    private function supportRecipients(): array
    {
        $agents = $this->query('SELECT user_id FROM {{read:support_agents}}')->fetchAll(PDO::FETCH_COLUMN);

        return array_unique([...($this->supportOwners ?? $this->admins), ...$agents]);
    }

    private function support(int $user): void
    {
        if (! $this->isSlotEnabled('support_intro')) {
            return;
        }
        $contact = $this->setting('support', $this->support);
        $buttons = [];
        $text = $this->ui($user, 'support_intro');
        $canWriteSupport = $this->supportRecipients() !== []
            && ($this->allowProjects || ! $this->canHandleTickets($user));
        if ($canWriteSupport) {
            $buttons[] = [$this->button($this->ui($user, 'support_write'), 'support_write:0')];
        } elseif (! $this->supportRecipients() && $contact === '') {
            $text = $this->ui($user, 'support_creator');
        }
        if ($this->row('SELECT 1 FROM {{read:support_tickets}} WHERE user_id = ? LIMIT 1', [$user])) {
            $buttons[] = [$this->button($this->ui($user, 'my_tickets'), 'support_mine:0')];
        }
        if ($this->canHandleTickets($user)) {
            $buttons[] = [$this->button($this->ui($user, 'support_inbox'), 'support_inbox:0')];
        }
        if ($contact !== '') {
            $buttons[] = [['text' => $this->ui($user, 'external_contact'), 'url' => "https://t.me/{$contact}"]];
        }
        if ($this->allowProjects) {
            $buttons[] = [$this->button($this->ui($user, 'home'), 'menu')];
        }
        if (! $this->supportRecipients() && $contact === '') {
            $this->send($user, $text, $buttons);

            return;
        }
        $this->sendSlot($user, 'support_intro', $text, $buttons);
    }

    private function ticketFor(int $user, int $id): ?array
    {
        $ticket = $this->row('SELECT * FROM {{read:support_tickets}} WHERE id = ?', [$id]);

        return $ticket && ($ticket['user_id'] === $user || $this->canHandleTickets($user)) ? $ticket : null;
    }

    private function supportList(int $user, string $list, int $page): void
    {
        if ($list !== 'mine' && ! $this->canHandleTickets($user)) {
            return;
        }
        $limit = BotConfig::PAGE + 1;
        $offset = BotConfig::PAGE * $page;
        [$query, $params] = match ($list) {
            'open' => [
                "SELECT * FROM {{read:support_tickets}} WHERE closed_at IS NULL ORDER BY (last_side = 'customer') DESC, updated_at DESC, id DESC LIMIT ? OFFSET ?",
                [$limit, $offset],
            ],
            'closed' => [
                'SELECT * FROM {{read:support_tickets}} WHERE closed_at IS NOT NULL ORDER BY closed_at DESC, id DESC LIMIT ? OFFSET ?',
                [$limit, $offset],
            ],
            default => [
                'SELECT * FROM {{read:support_tickets}} WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT ? OFFSET ?',
                [$user, $limit, $offset],
            ],
        };
        $items = $this->query($query, $params)->fetchAll();
        $buttons = [];
        foreach (array_slice($items, 0, BotConfig::PAGE) as $ticket) {
            $label = "#{$ticket['id']} · ".$this->supportStatus($user, $ticket);
            $buttons[] = [$this->button($label, "support_ticket:{$ticket['id']}")];
        }
        [$title, $action] = match ($list) {
            'open' => [$this->ui($user, 'support_inbox'), 'support_inbox:'],
            'closed' => [$this->ui($user, 'closed_tickets'), 'support_closed:'],
            default => [$this->ui($user, 'my_tickets'), 'support_mine:'],
        };
        if (! $items) {
            $title .= "\n\n".$this->ui($user, 'no_tickets');
        }
        if ($list !== 'mine') {
            $buttons[] = [$list === 'open'
                ? $this->button($this->ui($user, 'closed_tickets'), 'support_closed:0')
                : $this->button($this->ui($user, 'support_inbox'), 'support_inbox:0')];
        }
        $back = [$this->button($this->ui($user, 'support'), 'support')];
        $this->send($user, $title, $this->pages($user, $buttons, $action, $page, count($items) === $limit, $back));
    }

    private function supportStatus(int $user, array $ticket): string
    {
        if ($ticket['closed_at'] !== null) {
            return $this->ui($user, 'ticket_closed');
        }

        return $ticket['last_side'] === 'customer'
            ? $this->ui($user, 'ticket_waiting')
            : $this->ui($user, 'ticket_answered');
    }

    private function supportHistory(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{1,7})$/D', $argument, $matches)) {
            $this->supportTicket($user, (int) $matches[1], (int) $matches[2]);
        }
    }

    private function supportTicket(int $user, int $id, int $page): void
    {
        $ticket = $this->ticketFor($user, $id);
        if (! $ticket) {
            return;
        }
        $staff = $ticket['user_id'] !== $user;
        $title = $this->ui($user, 'ticket_title', ['id' => $id]).' · '.$this->supportStatus($user, $ticket);
        if ($staff) {
            $title .= "\nTelegram ID: {$ticket['user_id']}";
        }
        $limit = BotConfig::PAGE + 1;
        $thread = $this->query(
            'SELECT m.*,
                (SELECT d.state FROM {{read:support_deliveries:d}} WHERE d.message_id = m.id AND d.user_id = ?) AS delivery
             FROM {{read:support_messages:m}} WHERE m.ticket_id = ? ORDER BY m.id DESC LIMIT ? OFFSET ?',
            [$ticket['user_id'], $id, $limit, BotConfig::PAGE * $page],
        )->fetchAll();
        if ($page === 0 && $thread && $thread[0]['body'] !== '') {
            $title .= "\n\n".mb_strimwidth($thread[0]['body'], 0, 800, '…');
        }
        $buttons = [];
        if ($ticket['closed_at'] === null) {
            $buttons[] = [
                $this->button($this->ui($user, 'reply'), "support_write:{$id}"),
                $this->button($this->ui($user, 'close_ticket'), "support_close:{$id}"),
            ];
        }
        foreach (array_slice($thread, 0, BotConfig::PAGE) as $message) {
            $side = $message['side'] === 'agent'
                ? $this->ui($user, 'support')
                : $this->ui($user, $staff ? 'learner' : 'support_you');
            $label = $message['body'] !== '' ? preg_replace('/\s+/u', ' ', $message['body'])
                : $this->ui($user, 'attachment');
            $icon = $staff ? match ($message['delivery']) {
                'failed' => '⚠ ', 'pending' => '◷ ', default => '',
            } : '';
            $buttons[] = [$this->button($icon."{$side}: ".mb_strimwidth($label, 0, 38, '…'), "support_message:{$message['id']}")];
        }
        $back = $staff ? $this->button($this->ui($user, 'back_inbox'),
            $ticket['closed_at'] === null ? 'support_inbox:0' : 'support_closed:0')
            : $this->button($this->ui($user, 'my_tickets'), 'support_mine:0');
        $this->send($user, $title, $this->pages($user, $buttons, "support_history:{$id}.", $page, count($thread) === $limit, [$back]));
    }

    private function supportMessage(int $user, int $id): void
    {
        $message = $this->row('SELECT * FROM {{read:support_messages}} WHERE id = ?', [$id]);
        if (! $message || ! $this->ticketFor($user, $message['ticket_id'])) {
            return;
        }
        $this->sendMaterial($user, $message['kind'], $message['file_id'], $message['body'], [
            [$this->button($this->ui($user, 'back_ticket'), "support_ticket:{$message['ticket_id']}")],
        ], protected: false);
    }

    private function composeSupport(int $user, int $id): void
    {
        if ($id === 0 && ! $this->allowProjects && $this->canHandleTickets($user)) {
            $this->support($user);

            return;
        }
        $ticket = $id ? $this->ticketFor($user, $id)
            : $this->row('SELECT * FROM {{read:support_tickets}} WHERE user_id = ? AND closed_at IS NULL', [$user]);
        if (($id && ! $ticket) || (! $ticket && ! $this->supportRecipients())) {
            $this->support($user);

            return;
        }
        if ($ticket && $ticket['closed_at'] !== null) {
            $this->supportTicket($user, $ticket['id'], 0);

            return;
        }
        $id = $ticket['id'] ?? 0;
        $side = $ticket && $ticket['user_id'] !== $user ? 'agent' : 'customer';
        $this->saveSession($user, null);
        $this->query(
            'INSERT INTO bot_support_composers (store_id, user_id, ticket_id, side) VALUES ({{store}}, ?, ?, ?)
             ON CONFLICT(store_id, user_id) DO UPDATE SET ticket_id = excluded.ticket_id, side = excluded.side',
            [$user, $id, $side],
        );
        $prompt = $side === 'agent'
            ? $this->ui($user, 'reply_prompt', ['id' => $id])
            : $this->ui($user, 'question_prompt');
        $this->send($user, $prompt, [
            [$this->button($this->ui($user, 'cancel'), $id ? "support_ticket:{$id}" : 'support')],
        ]);
    }

    private function closeSupportTicket(int $user, int $id): void
    {
        if (! $this->ticketFor($user, $id)) {
            return;
        }
        $now = time();
        $this->query('UPDATE bot_support_tickets SET closed_at = ?, updated_at = ? WHERE {{store}} = store_id AND id = ? AND closed_at IS NULL', [$now, $now, $id]);
        $this->supportTicket($user, $id, 0);
    }

    private function submitSupportMessage(int $user, array $composer, array $message, int $update): void
    {
        $content = $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, $this->ui($user, 'support_formats'));

            return;
        }
        [$kind, $file, $body] = $content;
        $side = $composer['side'];
        $stored = $this->transaction(function () use ($user, $composer, $side, $kind, $file, $body, $update): ?array {
            $id = $composer['ticket_id'];
            $ticket = $id ? $this->ticketFor($user, $id) : null;
            if ($id && (! $ticket || $ticket['closed_at'] !== null)) {
                return null;
            }

            $now = time();
            if (! $ticket) {
                if ($side !== 'customer' || ! $this->supportRecipients()) {
                    return null;
                }
                $this->query('INSERT OR IGNORE INTO bot_support_tickets (store_id, id, user_id, updated_at) VALUES ({{store}}, {{next:support_tickets}}, ?, ?)', [$user, $now]);
                $ticket = $this->row('SELECT * FROM {{read:support_tickets}} WHERE user_id = ? AND closed_at IS NULL', [$user]);
            }
            if (($side === 'agent') !== ($ticket['user_id'] !== $user)) {
                return null;
            }
            $id = $ticket['id'];
            $this->query(
                'INSERT INTO bot_support_messages (store_id, id, ticket_id, sender_id, side, kind, file_id, body, sent_at) VALUES ({{store}}, {{next:support_messages}}, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $user, $side, $kind, $file, $body, $now],
            );
            $messageId = (int) $this->database->lastInsertId();
            $this->query('UPDATE bot_support_tickets SET last_side = ?, updated_at = ? WHERE {{store}} = store_id AND id = ?', [$side, $now, $id]);
            $recipients = $side === 'agent' ? [$ticket['user_id']] : $this->supportRecipients();
            foreach ($recipients as $recipient) {
                if ($recipient === $user) {
                    continue;
                }
                if ($side === 'customer' && ! $this->row(
                    'SELECT 1 FROM {{read:support_contacts}} WHERE user_id = ? UNION SELECT 1 FROM {{read:subscribers}} WHERE user_id = ? AND started_at IS NOT NULL',
                    [$recipient, $recipient],
                )) {
                    continue;
                }
                $this->query('INSERT OR IGNORE INTO bot_support_deliveries (store_id, id, message_id, user_id, due_at) VALUES ({{store}}, {{next:support_deliveries}}, ?, ?, ?)',
                    [$messageId, $recipient, $now]);
            }
            $this->query('DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ?', [$user]);
            $this->query('INSERT INTO bot_processed_updates (store_id, id, received_at) VALUES ({{store}}, ?, ?)', [$update, $now]);

            return ['ticket' => $id, 'message' => $messageId];
        });

        if (! $stored) {
            $this->query('DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ?', [$user]);
            $this->send($user, $this->ui($user, 'ticket_unavailable'));

            return;
        }
        $id = $stored['ticket'];
        if ($side === 'agent') {
            $this->deliverSupportMessages($stored['message']);
            $delivery = $this->row('SELECT state FROM {{read:support_deliveries}} WHERE message_id = ?', [$stored['message']]);
            $notice = match ($delivery['state'] ?? 'pending') {
                'sent' => $this->ui($user, 'reply_sent', ['id' => $id]),
                'failed' => $this->ui($user, 'reply_failed', ['id' => $id]),
                default => $this->ui($user, 'reply_queued', ['id' => $id]),
            };
        } else {
            $notice = $this->ui($user, 'question_received', ['id' => $id]);
        }
        $this->send($user, $notice, [
            [$this->button($this->ui($user, 'open_ticket'), "support_ticket:{$id}")],
            [$this->button($this->ui($user, 'send_more'), "support_write:{$id}")],
        ]);
    }

    private function deliverSupportMessages(?int $messageId = null): void
    {
        $now = time();
        $rows = $this->query(
            "SELECT d.id AS delivery_id, d.user_id, d.attempts, m.ticket_id, m.side, m.kind, m.file_id, m.body
             FROM {{read:support_deliveries:d}} JOIN {{read:support_messages:m}} ON m.id = d.message_id
             WHERE d.state = 'pending' AND d.due_at <= ? AND (? IS NULL OR d.message_id = ?)
             ORDER BY d.due_at, d.id LIMIT 50",
            [$now, $messageId, $messageId],
        )->fetchAll();
        foreach ($rows as $row) {
            $claimed = $this->query(
                "UPDATE bot_support_deliveries SET due_at = ? WHERE {{store}} = store_id AND id = ? AND state = 'pending' AND due_at <= ?",
                [time() + 90, $row['delivery_id'], time()],
            )->rowCount();
            if (! $claimed) {
                continue;
            }
            $user = $row['user_id'];
            $ticket = $row['ticket_id'];
            try {
                if ($row['side'] === 'customer') {
                    if (! $this->canHandleTickets($user) || ! in_array($user, $this->supportRecipients(), true)) {
                        $this->query("UPDATE bot_support_deliveries SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$row['delivery_id']]);
                        QueueMonitor::record('support', 'skipped', "Обращение #{$ticket}: получатель снят с поддержки", $this->database->storeId, (int) $user, "support:{$row['delivery_id']}:t{$ticket}");

                        continue;
                    }
                    $this->send($user, $this->ui($user, 'new_ticket_message', ['id' => $ticket]), [
                        [$this->button($this->ui($user, 'open_ticket'), "support_ticket:{$ticket}")],
                    ]);
                } else {
                    $body = $row['body'];
                    $prefix = $this->ui($user, 'support_header', ['id' => $ticket]);
                    if ($row['kind'] === 'text' && mb_strlen($prefix.$body) <= 4096) {
                        $body = $prefix.$body;
                    }
                    $this->sendMaterial($user, $row['kind'], $row['file_id'], $body, [
                        [$this->button($this->ui($user, 'open_ticket_number', ['id' => $ticket]), "support_ticket:{$ticket}")],
                    ]);
                }
                $this->query("UPDATE bot_support_deliveries SET state = 'sent' WHERE {{store}} = store_id AND id = ?", [$row['delivery_id']]);
                QueueMonitor::record('support', 'sent', "Обращение #{$ticket} ({$row['side']}): доставлено", $this->database->storeId, (int) $user, "support:{$row['delivery_id']}:t{$ticket}");
                if ($messageId === null) {
                    usleep(80_000);
                }
            } catch (TelegramError $exception) {
                $attempts = $row['attempts'] + 1;
                if (in_array($exception->getCode(), [400, 403], true) || $attempts >= 8) {
                    $this->query("UPDATE bot_support_deliveries SET state = 'failed', attempts = ? WHERE {{store}} = store_id AND id = ?", [$attempts, $row['delivery_id']]);
                    QueueMonitor::record('support', 'failed', "Обращение #{$ticket}: {$exception->getMessage()}", $this->database->storeId, (int) $user, "support:{$row['delivery_id']}:t{$ticket}");
                } else {
                    $this->query('UPDATE bot_support_deliveries SET due_at = ?, attempts = ? WHERE {{store}} = store_id AND id = ?',
                        [time() + min(3600, 60 * 2 ** $attempts), $attempts, $row['delivery_id']]);
                    QueueMonitor::record('support', 'retry', "Обращение #{$ticket}: повтор #{$attempts} — {$exception->getMessage()}", $this->database->storeId, (int) $user, "support:{$row['delivery_id']}:t{$ticket}");
                }
                if ($exception->getCode() === 429) {
                    break;
                }
            }
        }
    }

    private function supportTeam(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = BotConfig::PAGE + 1;
        $agents = $this->query('SELECT user_id FROM {{read:support_agents}} ORDER BY user_id LIMIT ? OFFSET ?',
            [$limit, $page * BotConfig::PAGE])->fetchAll(PDO::FETCH_COLUMN);
        $buttons = [
            [$this->button($this->adminUi($user, 'btn_add_agent'), 'support_add')],
            [$this->button($this->adminUi($user, 'setting_support'), 'welcome_setting:support')],
        ];
        foreach (array_slice($agents, 0, BotConfig::PAGE) as $agent) {
            $buttons[] = [$this->button($this->adminUi($user, 'btn_remove_agent', ['id' => $agent]), "support_remove:{$agent}")];
        }
        $text = $this->adminUi($user, 'support_team_text');
        $contact = $this->setting('support', $this->support);
        if ($contact !== '') {
            $text .= "\n\n🤝 @{$contact}";
        }
        $this->send($user, $text, $this->pages($user, $buttons, 'support_team:', $page, count($agents) === $limit,
            [$this->button($this->adminUi($user, 'btn_admin_cabinet'), 'admin:0')], true));
    }

    private function beginSupportAgent(int $user): void
    {
        $this->saveSession($user, ['type' => 'support_agent']);
        $this->send($user, $this->adminUi($user, 'agent_prompt'), [
            [$this->button($this->adminUi($user, 'btn_cancel'), 'support_team:0')],
        ]);
    }

    private function saveSupportAgent(int $user, string $id): void
    {
        if (! preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            $this->send($user, $this->adminUi($user, 'agent_invalid'));

            return;
        }
        $this->query('INSERT OR IGNORE INTO bot_support_agents (store_id, user_id) VALUES ({{store}}, ?)', [(int) $id]);
        $this->supportTeam($user, 0);
    }

    private function removeSupportAgent(int $user, int $id): void
    {
        $this->query('DELETE FROM bot_support_agents WHERE {{store}} = store_id AND user_id = ?', [$id]);
        $this->query("DELETE FROM bot_support_composers WHERE {{store}} = store_id AND user_id = ? AND side = 'agent'", [$id]);
        $this->supportTeam($user, 0);
    }
}
