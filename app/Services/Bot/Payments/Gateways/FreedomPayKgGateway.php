<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

final class FreedomPayKgGateway extends FreedomPayGateway
{
    /** @var list<string> Supported FreedomPay KG currencies aligned with tariff currency catalog. */
    public const CURRENCIES = ['KGS', 'USD', 'EUR', 'RUB'];
}
