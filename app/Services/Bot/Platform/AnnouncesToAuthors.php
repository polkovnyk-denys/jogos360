<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramError;
use Illuminate\Support\Facades\DB;
use PDO;

trait AnnouncesToAuthors
{
    private function announcementMenu(int $admin): void
    {
        $this->select($admin, null);
        $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ?', [$admin]);
        $buttons = [
            [['text' => $this->authorUi($admin, 'ann_new'), 'callback_data' => 'announce_a:all']],
            [['text' => $this->authorUi($admin, 'btn_ann_any_sub'), 'callback_data' => 'announce_a:any_sub']],
            [
                ['text' => $this->authorUi($admin, 'btn_ann_by_plan'), 'callback_data' => 'announce_pick_plan'],
                ['text' => $this->authorUi($admin, 'btn_ann_by_tag'), 'callback_data' => 'announce_pick_tag'],
            ],
        ];
        $recent = $this->query('SELECT id, body FROM bot_platform_announcements ORDER BY id DESC LIMIT 8')->fetchAll();
        foreach ($recent as $item) {
            $label = mb_strimwidth(preg_replace('/\s+/u', ' ', $item['body']), 0, 36, '…');
            $buttons[] = [['text' => "#{$item['id']} · {$label}", 'callback_data' => "announce_info:{$item['id']}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_to_admin'), 'callback_data' => 'platform_admin']];
        $this->send($admin, $this->authorUi($admin, 'ann_intro'), $buttons);
    }

    private function showAnnouncementPlanPicker(int $admin): void
    {
        $buttons = [];
        foreach (RevenueLimitService::plans(false) as $plan) {
            $buttons[] = [['text' => "📊 {$plan['name']}", 'callback_data' => "announce_a:plan:{$plan['id']}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'announcements']];
        $this->send($admin, $this->authorUi($admin, 'ann_pick_plan'), $buttons);
    }

    private function showAnnouncementTagPicker(int $admin): void
    {
        $tags = $this->platformTagsList();
        if ($tags === []) {
            $this->send($admin, $this->authorUi($admin, 'ann_no_tags'), [
                [['text' => $this->authorUi($admin, 'btn_ptag_admin'), 'callback_data' => 'admin_tags']],
                [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'announcements']],
            ]);

            return;
        }
        $buttons = [];
        foreach ($tags as $idx => $tag) {
            $buttons[] = [['text' => "🏷 {$tag}", 'callback_data' => "announce_a:tag_idx:{$idx}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'announcements']];
        $this->send($admin, $this->authorUi($admin, 'ann_pick_tag'), $buttons);
    }

    private function beginAnnouncement(int $admin, string $audience = 'all'): void
    {
        $this->select($admin, null);
        $this->query(
            'INSERT INTO bot_announcement_drafts (author_id, audience) VALUES (?, ?)
             ON CONFLICT(author_id) DO UPDATE SET audience = excluded.audience, body = NULL, nonce = NULL, recipients = NULL',
            [$admin, $audience],
        );
        $this->send($admin, $this->authorUi($admin, 'ann_prompt'), [
            [['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'announcements']],
        ]);
    }

    /** @return list<int> */
    private function announcementRecipients(string $audience): array
    {
        if ($audience === 'any_sub') {
            $rows = $this->query(
                "SELECT DISTINCT a.user_id
                 FROM bot_platform_authors a
                 JOIN bot_platform_subscriptions s ON s.user_id = a.user_id
                 JOIN bot_platform_plans p ON p.id = s.plan_id
                 WHERE a.seen_at IS NOT NULL AND s.status = 'active' AND LOWER(p.slug) <> 'free'
                 ORDER BY a.user_id",
            )->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_map('intval', $rows));
        }

        if (preg_match('/^plan:([1-9][0-9]{0,17})$/D', $audience, $m)) {
            $rows = $this->query(
                "SELECT DISTINCT a.user_id
                 FROM bot_platform_authors a
                 JOIN bot_platform_subscriptions s ON s.user_id = a.user_id
                 WHERE a.seen_at IS NOT NULL AND s.status = 'active' AND s.plan_id = ?
                 ORDER BY a.user_id",
                [(int) $m[1]],
            )->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_map('intval', $rows));
        }

        if (str_starts_with($audience, 'tag:')) {
            $tag = substr($audience, 4);
            $rows = $this->query(
                'SELECT DISTINCT a.user_id
                 FROM bot_platform_authors a
                 JOIN bot_subscriber_tags t ON t.user_id = a.user_id AND t.store_id = 0
                 WHERE a.seen_at IS NOT NULL AND t.tag = ?
                 ORDER BY a.user_id',
                [$tag],
            )->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_map('intval', $rows));
        }

        $rows = $this->query(
            'SELECT user_id FROM bot_platform_authors WHERE seen_at IS NOT NULL ORDER BY user_id',
        )->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_map('intval', $rows));
    }

    private function announcementText(string $body, string $locale = 'ru'): string
    {
        return BotLocale::adminText($locale, 'ann_body_hdr')."\n\n{$body}";
    }

    private function previewAnnouncement(int $admin, array $draft, string $body): void
    {
        if ($body === '' || mb_strlen($body) > 4000) {
            $this->send($admin, $this->authorUi($admin, 'ann_invalid'), [[['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'announcements']]]);

            return;
        }
        $targetAudience = (string) ($draft['audience'] ?? 'all');
        $audience = $this->announcementRecipients($targetAudience);
        $recipients = json_encode($audience, JSON_THROW_ON_ERROR);
        $samePreview = $draft['audience'] === $targetAudience && $draft['body'] === $body && $draft['recipients'] === $recipients;
        $nonce = $samePreview ? $draft['nonce'] : bin2hex(random_bytes(12));
        $count = count($audience);
        $this->query('UPDATE bot_announcement_drafts SET audience = ?, body = ?, nonce = ?, recipients = ? WHERE author_id = ?',
            [$targetAudience, $body, $nonce, $recipients, $admin]);
        $buttons = [[['text' => $this->authorUi($admin, 'btn_cancel'), 'callback_data' => 'announcements']]];
        if ($count) {
            array_unshift($buttons, [['text' => $this->authorUi($admin, 'btn_ann_send', ['count' => $count]), 'callback_data' => "announce_send:{$nonce}"]]);
        }
        $previewText = $this->announcementText($body, $this->authorLocale($admin));
        $this->send($admin, $this->authorUi($admin, 'ann_preview', ['count' => $count, 'text' => $previewText]), $buttons);
    }

    private function confirmAnnouncement(int $admin, string $nonce): void
    {
        $draft = $this->query('SELECT * FROM bot_announcement_drafts WHERE author_id = ? AND nonce = ?', [$admin, $nonce])->fetch();
        if (! $draft) {
            return;
        }
        $audience = json_decode($draft['recipients'], true, flags: JSON_THROW_ON_ERROR);
        if (! $audience) {
            return;
        }

        $id = $this->database->transaction(function () use ($admin, $nonce, $draft, $audience): ?int {
            $removed = $this->query('DELETE FROM bot_announcement_drafts WHERE author_id = ? AND nonce = ?', [$admin, $nonce])->rowCount();
            if (! $removed) {
                return null;
            }
            $now = time();
            $this->query(
                'INSERT INTO bot_platform_announcements (author_id, body, created_at) VALUES (?, ?, ?)',
                [$admin, $draft['body'], $now],
            );
            $id = $this->database->lastInsertId();
            foreach (array_chunk($audience, 200) as $recipients) {
                DB::table('bot_announcement_deliveries')->insert(array_map(
                    static fn (int $recipient): array => ['announcement_id' => $id, 'user_id' => $recipient, 'due_at' => $now],
                    $recipients,
                ));
            }

            return $id;
        });
        if ($id === null) {
            return;
        }
        $this->announcementStatus($admin, $id);
    }

    private function announcementStatus(int $admin, int $id): void
    {
        $counts = $this->query(
            'SELECT state, COUNT(*) FROM bot_announcement_deliveries WHERE announcement_id = ? GROUP BY state', [$id],
        )->fetchAll(PDO::FETCH_KEY_PAIR) + ['pending' => 0, 'sent' => 0, 'failed' => 0];
        $this->send($admin, $this->authorUi($admin, 'ann_status', [
            'id' => $id,
            'pending' => $counts['pending'],
            'sent' => $counts['sent'],
            'failed' => $counts['failed'],
        ]), [
            [['text' => $this->authorUi($admin, 'btn_refresh'), 'callback_data' => "announce_info:{$id}"]],
            [['text' => $this->authorUi($admin, 'btn_to_announcements'), 'callback_data' => 'announcements']],
        ]);
    }

    private function deliverAnnouncements(): void
    {
        $deliveries = $this->query(
            "SELECT d.announcement_id, d.user_id, d.attempts, a.body FROM bot_announcement_deliveries d
             JOIN bot_platform_announcements a ON a.id = d.announcement_id
             WHERE d.state = 'pending' AND d.due_at <= ? ORDER BY d.due_at, d.announcement_id, d.user_id LIMIT 50",
            [time()],
        )->fetchAll();
        foreach ($deliveries as $delivery) {
            $key = [$delivery['announcement_id'], $delivery['user_id']];
            try {
                ($this->controller)('sendMessage', [
                    'chat_id' => $delivery['user_id'],
                    'text' => $this->announcementText($delivery['body'], $this->authorLocale((int) $delivery['user_id'])),
                    'link_preview_options' => ['is_disabled' => true],
                ]);
                $this->query("UPDATE bot_announcement_deliveries SET state = 'sent' WHERE announcement_id = ? AND user_id = ?", $key);
                QueueMonitor::record('announcement', 'sent', "Объявление #{$delivery['announcement_id']}: доставлено", null, (int) $delivery['user_id'], "announce:{$delivery['announcement_id']}");
                usleep(80_000);
            } catch (TelegramError $exception) {
                $attempts = $delivery['attempts'] + 1;
                if (in_array($exception->getCode(), [400, 403], true) || $attempts >= 8) {
                    $this->query("UPDATE bot_announcement_deliveries SET state = 'failed', attempts = ? WHERE announcement_id = ? AND user_id = ?", [$attempts, ...$key]);
                    QueueMonitor::record('announcement', 'failed', "Объявление #{$delivery['announcement_id']}: {$exception->getMessage()}", null, (int) $delivery['user_id'], "announce:{$delivery['announcement_id']}");
                } else {
                    $this->query('UPDATE bot_announcement_deliveries SET attempts = ?, due_at = ? WHERE announcement_id = ? AND user_id = ?',
                        [$attempts, time() + min(3600, 60 * 2 ** $attempts), ...$key]);
                    QueueMonitor::record('announcement', 'retry', "Объявление #{$delivery['announcement_id']}: повтор #{$attempts} — {$exception->getMessage()}", null, (int) $delivery['user_id'], "announce:{$delivery['announcement_id']}");
                }
                if ($exception->getCode() === 429) {
                    break;
                }
            }
        }
    }
}
