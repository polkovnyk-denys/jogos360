<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments;

use App\Services\Bot\Persistence\StoreDatabase;

enum OrderEmailMode: string
{
    case Disabled = 'off';
    case Optional = 'optional';
    case Required = 'required';

    public static function resolve(StoreDatabase $database, ?int $productId = null): self
    {
        $key = "product_email_{$productId}";
        $settings = $database->query(
            "SELECT name, value FROM {{read:bot_settings}} WHERE name IN ('slot_disabled_order_email', 'order_email_required', ?)",
            [$key],
        )->fetchAll(\PDO::FETCH_KEY_PAIR);

        if (($settings['slot_disabled_order_email'] ?? '') === '1') {
            return self::Disabled;
        }
        if ($productId !== null && isset($settings[$key])) {
            return self::from($settings[$key]);
        }

        return ($settings['order_email_required'] ?? '') === '1' ? self::Required : self::Optional;
    }
}
