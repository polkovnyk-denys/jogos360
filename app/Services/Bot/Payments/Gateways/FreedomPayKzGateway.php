<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

final class FreedomPayKzGateway extends FreedomPayGateway
{
    /** @var list<string> Supported FreedomPay KZ currencies aligned with tariff currency catalog. */
    public const CURRENCIES = ['KZT', 'USD', 'EUR', 'RUB'];
}
