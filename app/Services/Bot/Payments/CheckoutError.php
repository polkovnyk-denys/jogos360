<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments;

use App\Services\Bot\BotLocale;
use RuntimeException;

final class CheckoutError extends RuntimeException
{
    public static function buyer(string $key, int $status): self
    {
        $error = new self(BotLocale::text(BotLocale::DEFAULT, $key), $status);
        $error->buyerKey = $key;

        return $error;
    }

    private ?string $buyerKey = null;

    public function buyerMessage(string $locale): string
    {
        if ($this->buyerKey !== null) {
            return BotLocale::text($locale, $this->buyerKey);
        }

        return $locale === BotLocale::DEFAULT ? $this->getMessage() : BotLocale::text($locale, 'checkout_error');
    }
}
