<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

final class RobokassaKzGateway extends RobokassaGateway
{
    /** @var list<string> Supported Robokassa KZ currencies. */
    public const CURRENCIES = ['KZT'];
}
