<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class ManualTransferGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];

        return ['id' => $ref, 'url' => $urls['status']];
    }
}
