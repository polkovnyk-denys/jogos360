<?php

declare(strict_types=1);

namespace App\Services\Bot;

use Illuminate\Support\Facades\DB;

final class AdminSupportDirectory
{
    private const MAX_TICKETS = 100;

    /**
     * Collect both store-level customer↔seller tickets and platform-level AI/manager support tickets.
     *
     * @return array<string, mixed>
     */
    public function snapshot(
        string $tab = 'stores',
        string $status = 'all',
        string $storeFilter = '',
        string $query = '',
    ): array {
        $tz = QueueMonitor::resolveTimezone();
        $projects = QueueMonitor::projectLabels();
        $tab = in_array($tab, ['stores', 'platform'], true) ? $tab : 'stores';
        $status = in_array($status, ['all', 'open', 'closed'], true) ? $status : 'all';
        $search = trim($query);
        $storeIdFilter = ctype_digit($storeFilter) && isset($projects[(int) $storeFilter])
            ? (string) (int) $storeFilter
            : '';

        $totals = [
            'storeTotal' => (int) DB::table('bot_support_tickets')->count(),
            'storeOpen' => (int) DB::table('bot_support_tickets')->whereNull('closed_at')->count(),
            'platformTotal' => (int) DB::table('bot_ai_support_tickets')->count(),
            'platformOpen' => (int) DB::table('bot_ai_support_tickets')->whereNull('resolved_at')->count(),
        ];

        $storeTickets = $tab === 'stores'
            ? $this->loadStoreTickets($status, $storeIdFilter, $search, $projects, $tz)
            : [];

        $platformTickets = $tab === 'platform'
            ? $this->loadPlatformTickets($status, $search, $projects, $tz)
            : [];

        return [
            'timezone' => $tz->getName(),
            'tab' => $tab,
            'status' => $status,
            'storeFilter' => $storeIdFilter,
            'stores' => $projects,
            'query' => $search,
            'totals' => $totals,
            'storeTickets' => $storeTickets,
            'platformTickets' => $platformTickets,
        ];
    }

    /**
     * @param  array<int, string>  $projects
     * @return list<array<string, mixed>>
     */
    private function loadStoreTickets(
        string $status,
        string $storeFilter,
        string $search,
        array $projects,
        \DateTimeZone $tz,
    ): array {
        $q = DB::table('bot_support_tickets as t')
            ->leftJoin('bot_subscribers as s', function ($join): void {
                $join->on('s.store_id', '=', 't.store_id')->on('s.user_id', '=', 't.user_id');
            });

        if ($storeFilter !== '') {
            $q->where('t.store_id', (int) $storeFilter);
        }
        if ($status === 'open') {
            $q->whereNull('t.closed_at');
        } elseif ($status === 'closed') {
            $q->whereNotNull('t.closed_at');
        }

        $rows = $q->orderByDesc('t.updated_at')
            ->orderByDesc('t.id')
            ->limit(self::MAX_TICKETS)
            ->get([
                't.store_id',
                't.id',
                't.user_id',
                't.updated_at',
                't.last_side',
                't.closed_at',
                's.first_name',
                's.username',
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $messagesByTicket = [];
        foreach (DB::table('bot_support_messages')
            ->whereIn('store_id', $rows->pluck('store_id')->unique()->all())
            ->whereIn('ticket_id', $rows->pluck('id')->unique()->all())
            ->orderBy('id')
            ->get(['store_id', 'ticket_id', 'id', 'sender_id', 'side', 'kind', 'body', 'sent_at']) as $msg) {
            $key = ((int) $msg->store_id).':'.((int) $msg->ticket_id);
            $messagesByTicket[$key][] = [
                'id' => (int) $msg->id,
                'senderId' => (int) $msg->sender_id,
                'side' => (string) $msg->side,
                'kind' => (string) $msg->kind,
                'body' => trim((string) $msg->body),
                'sentAt' => QueueMonitor::formatTimestamp((int) $msg->sent_at, $tz),
            ];
        }

        $needle = mb_strtolower($search);
        $list = [];
        foreach ($rows as $row) {
            $storeId = (int) $row->store_id;
            $ticketId = (int) $row->id;
            $key = "{$storeId}:{$ticketId}";
            $messages = $messagesByTicket[$key] ?? [];
            $firstName = trim((string) ($row->first_name ?? ''));
            $username = trim((string) ($row->username ?? ''), '@ ');
            $storeLabel = QueueMonitor::storeLabel($storeId, $projects);

            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $ticketId,
                    (string) $row->user_id,
                    $firstName,
                    $username !== '' ? '@'.$username : '',
                    $storeLabel,
                    implode(' ', array_column($messages, 'body')),
                ]));
                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $list[] = [
                'storeId' => $storeId,
                'storeLabel' => $storeLabel,
                'ticketId' => $ticketId,
                'userId' => (int) $row->user_id,
                'customerName' => $firstName !== '' ? $firstName : '—',
                'customerUsername' => $username !== '' ? '@'.$username : null,
                'isOpen' => $row->closed_at === null,
                'lastSide' => (string) $row->last_side,
                'updatedAt' => QueueMonitor::formatTimestamp((int) $row->updated_at, $tz),
                'closedAt' => $row->closed_at !== null ? QueueMonitor::formatTimestamp((int) $row->closed_at, $tz) : null,
                'messagesCount' => count($messages),
                'lastMessage' => $messages !== [] ? $messages[count($messages) - 1]['body'] : '',
                'messages' => $messages,
            ];
        }

        return $list;
    }

    /**
     * @param  array<int, string>  $projects
     * @return list<array<string, mixed>>
     */
    private function loadPlatformTickets(
        string $status,
        string $search,
        array $projects,
        \DateTimeZone $tz,
    ): array {
        $q = DB::table('bot_ai_support_tickets');
        if ($status === 'open') {
            $q->whereNull('resolved_at');
        } elseif ($status === 'closed') {
            $q->whereNotNull('resolved_at');
        }

        $rows = $q->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::MAX_TICKETS)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $messagesByTicket = [];
        foreach (DB::table('bot_ai_support_messages')
            ->whereIn('ticket_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get(['ticket_id', 'id', 'sender_type', 'sender_id', 'message_type', 'content', 'created_at']) as $msg) {
            $messagesByTicket[(int) $msg->ticket_id][] = [
                'id' => (int) $msg->id,
                'senderType' => (string) $msg->sender_type,
                'senderId' => $msg->sender_id !== null ? (int) $msg->sender_id : null,
                'type' => (string) $msg->message_type,
                'body' => trim((string) ($msg->content ?? '')),
                'sentAt' => QueueMonitor::formatTimestamp((int) $msg->created_at, $tz),
            ];
        }

        $needle = mb_strtolower($search);
        $list = [];
        foreach ($rows as $row) {
            $ticketId = (int) $row->id;
            $messages = $messagesByTicket[$ticketId] ?? [];
            $firstName = trim((string) ($row->user_first_name ?? ''));
            $username = trim((string) ($row->user_username ?? ''), '@ ');
            $projectLabel = $row->project_id !== null ? ($projects[(int) $row->project_id] ?? '#'.$row->project_id) : 'Главный бот';

            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $ticketId,
                    (string) $row->user_id,
                    $firstName,
                    $username !== '' ? '@'.$username : '',
                    $projectLabel,
                    implode(' ', array_column($messages, 'body')),
                ]));
                if (! str_contains($haystack, $needle)) {
                    continue;
                }
            }

            $list[] = [
                'ticketId' => $ticketId,
                'userId' => (int) $row->user_id,
                'userName' => $firstName !== '' ? $firstName : '—',
                'userUsername' => $username !== '' ? '@'.$username : null,
                'projectLabel' => $projectLabel,
                'status' => (string) $row->status,
                'isOpen' => $row->resolved_at === null,
                'updatedAt' => QueueMonitor::formatTimestamp((int) $row->updated_at, $tz),
                'messagesCount' => count($messages),
                'lastMessage' => $messages !== [] ? $messages[count($messages) - 1]['body'] : '',
                'messages' => $messages,
            ];
        }

        return $list;
    }
}
