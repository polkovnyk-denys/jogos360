<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

final class FreedomPayUzGateway extends FreedomPayGateway
{
    /** @var list<string> Supported FreedomPay UZ currencies aligned with tariff currency catalog. */
    public const CURRENCIES = ['UZS', 'USD', 'EUR', 'RUB'];
}
