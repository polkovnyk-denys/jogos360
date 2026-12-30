<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

/**
 * Telegram UI for platform admin notification toggles.
 */
trait PlatformAdminNotifications
{
    private function isAdminNotifCallback(string $data): bool
    {
        return $data === 'admin_notifs'
            || preg_match('/^admin_notif_toggle:(new_user|subscription_purchase|support)$/D', $data) === 1;
    }

    private function handleAdminNotifCallback(int $admin, string $data, ?array $callback): bool
    {
        if (! $this->isAdminNotifCallback($data)) {
            return false;
        }
        $this->answer($callback);
        if (str_starts_with($data, 'admin_notif_toggle:')) {
            $type = substr($data, strlen('admin_notif_toggle:'));
            AdminNotificationSettings::toggle($admin, $type);
        }
        $this->showAdminNotificationsMenu($admin);

        return true;
    }

    private function showAdminNotificationsMenu(int $admin): void
    {
        $settings = AdminNotificationSettings::settingsFor($admin);
        $buttons = [];
        foreach (AdminNotificationSettings::TYPES as $type) {
            $icon = $settings[$type] ? '✅' : '⚪';
            $label = $icon.' '.$this->authorUi($admin, 'admin_notif_type_'.$type);
            $buttons[] = [['text' => $label, 'callback_data' => "admin_notif_toggle:{$type}"]];
        }
        $buttons[] = [['text' => $this->authorUi($admin, 'btn_back'), 'callback_data' => 'platform_admin']];

        $this->send($admin, $this->authorUi($admin, 'admin_notif_screen'), $buttons);
    }
}
