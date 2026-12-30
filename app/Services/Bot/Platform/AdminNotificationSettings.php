<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use App\Services\Bot\Persistence\StoreDatabase;

/**
 * Per-admin notification preferences stored in `bot_bot_settings` (store_id = 0).
 * All toggles default to disabled until explicitly turned on by the admin.
 */
final class AdminNotificationSettings
{
    public const TYPE_NEW_USER = 'new_user';

    public const TYPE_SUBSCRIPTION_PURCHASE = 'subscription_purchase';

    public const TYPE_SUPPORT = 'support';

    /** @var list<string> */
    public const TYPES = [
        self::TYPE_NEW_USER,
        self::TYPE_SUBSCRIPTION_PURCHASE,
        self::TYPE_SUPPORT,
    ];

    public static function key(int $adminId, string $type): string
    {
        return "admin_notif_{$adminId}_{$type}";
    }

    public static function isEnabled(int $adminId, string $type): bool
    {
        if ($adminId <= 0 || ! in_array($type, self::TYPES, true)) {
            return false;
        }
        $value = StoreDatabase::platform()->query(
            'SELECT value FROM bot_bot_settings WHERE store_id = 0 AND name = ? LIMIT 1',
            [self::key($adminId, $type)],
        )->fetchColumn();

        return $value === '1';
    }

    public static function setEnabled(int $adminId, string $type, bool $enabled): void
    {
        if ($adminId <= 0 || ! in_array($type, self::TYPES, true)) {
            return;
        }
        StoreDatabase::platform()->query(
            'INSERT INTO bot_bot_settings (store_id, name, value) VALUES (0, ?, ?)
             ON CONFLICT(store_id, name) DO UPDATE SET value = excluded.value',
            [self::key($adminId, $type), $enabled ? '1' : '0'],
        );
    }

    public static function toggle(int $adminId, string $type): bool
    {
        $next = ! self::isEnabled($adminId, $type);
        self::setEnabled($adminId, $type, $next);

        return $next;
    }

    /** @return array<string, bool> */
    public static function settingsFor(int $adminId): array
    {
        $result = [];
        foreach (self::TYPES as $type) {
            $result[$type] = self::isEnabled($adminId, $type);
        }

        return $result;
    }

    /** @return list<int> */
    public static function adminIds(): array
    {
        $raw = (string) config('bot.admins', '');
        if (trim($raw) === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $part) {
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Send a notification to every platform admin who enabled this notification type.
     *
     * @param  array<string, string|int>  $params
     * @param  array<int, array<int, array<string, string>>>  $buttons
     */
    public static function notifyAdmins(string $type, array $params = [], array $buttons = []): int
    {
        if (! in_array($type, self::TYPES, true)) {
            return 0;
        }
        $sent = 0;
        foreach (self::adminIds() as $adminId) {
            if (! self::isEnabled($adminId, $type)) {
                continue;
            }
            $locale = RevenueLimitService::ownerLocale($adminId);
            $text = BotLocale::adminText($locale, 'admin_notif_msg_'.$type, $params);
            if (RevenueLimitService::notifyOwner($adminId, $text, $buttons)) {
                $sent++;
            }
        }

        return $sent;
    }
}
