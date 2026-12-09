<?php

declare(strict_types=1);

namespace App\Services\Bot\Persistence;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class LegacyImporter
{
    private const PLATFORM_TABLES = [
        'projects',
        'selections',
        'platform_authors',
        'project_owners',
        'announcement_drafts',
        'platform_announcements',
        'announcement_deliveries',
    ];

    private const STORE_TABLES = [
        'courses',
        'muted_users',
        'admin_sessions',
        'processed_updates',
        'bot_settings',
        'subscribers',
        'automation_rules',
        'subscriber_tags',
        'expired_access',
        'managed_chats',
        'managed_access',
        'managed_members',
        'support_agents',
        'support_contacts',
        'support_tickets',
        'support_composers',
        'external_providers',
        'external_tochka_oauth',
        'lessons',
        'enrollments',
        'orders',
        'automation_jobs',
        'support_messages',
        'external_prices',
        'external_local_prices',
        'external_course_products',
        'external_orders',
        'payments',
        'access_grants',
        'progress',
        'notifications',
        'support_deliveries',
        'external_transfer_proofs',
        'external_order_context',
        'external_provider_payments',
        'external_order_products',
        'external_tochka_checks',
    ];

    public function import(string $path, bool $dryRun = false): array
    {
        $path = realpath($path);
        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Укажите существующий основной SQLite-файл.');
        }

        $sources = [];
        $projectIds = [];
        $projectsPath = $path.'.projects';
        if (is_file($projectsPath)) {
            $platform = $this->open($projectsPath);
            $projectIds = array_map('intval', $platform->query('SELECT id FROM projects ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            if (array_filter($projectIds, static fn (int $id): bool => $id <= 0)) {
                throw new RuntimeException('В старой базе есть недопустимый ID проекта.');
            }
            $sources[] = [$platform, null, self::PLATFORM_TABLES];
            foreach ($projectIds as $id) {
                if (is_file($path.'.bot-'.$id)) {
                    $sources[] = [$this->open($path.'.bot-'.$id), $id, self::STORE_TABLES];
                }
            }
        }
        $sources[] = [$this->open($path), 0, self::STORE_TABLES];

        return DB::transaction(function () use ($sources, $projectIds, $dryRun): array {
            if (! $dryRun) {
                $this->ensureTargetEmpty();
                foreach ($projectIds ?? [] as $id) {
                    DB::table('bot_stores')->insert(['id' => $id]);
                }
            }

            $counts = [];
            foreach ($sources as [$source, $store, $tables]) {
                $name = $store ?? 'platform';
                $available = $source->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
                $counts[$name] = 0;
                foreach (array_intersect($tables, $available) as $table) {
                    if ($dryRun) {
                        $counts[$name] += (int) $source->query('SELECT COUNT(*) FROM "'.$table.'"')->fetchColumn();
                    } else {
                        $counts[$name] += $this->copy($source, $table, $store);
                    }
                }
            }

            return $counts;
        });
    }

    private function open(string $path): PDO
    {
        $uri = str_replace('%2F', '/', rawurlencode($path));
        $source = new PDO('sqlite:file:'.$uri.'?mode=ro', options: [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $source->exec('PRAGMA query_only = ON');
        $source->beginTransaction();

        return $source;
    }

    private function ensureTargetEmpty(): void
    {
        if (DB::table('bot_stores')->where('id', '!=', 0)->exists()) {
            throw new RuntimeException('В базе Laravel уже есть проекты.');
        }
        foreach ([...self::PLATFORM_TABLES, ...self::STORE_TABLES] as $table) {
            if (DB::table('bot_'.$table)->exists()) {
                throw new RuntimeException('Перед импортом нужна пустая схема.');
            }
        }
    }

    private function copy(PDO $source, string $table, ?int $store): int
    {
        $query = $source->query('SELECT * FROM "'.$table.'"');
        $rows = [];
        $count = 0;
        while ($row = $query->fetch()) {
            $item = $store === null ? $row : ['store_id' => $store] + $row;
            if ($table === 'projects' && ! array_key_exists('bot_id', $item)) {
                $item['bot_id'] = ($item['token'] ?? '') !== '' ? $item['id'] : null;
            }
            $rows[] = $item;
            if (count($rows) === 100) {
                DB::table('bot_'.$table)->insert($rows);
                $count += count($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('bot_'.$table)->insert($rows);
        }

        return $count + count($rows);
    }
}
