<?php

declare(strict_types=1);

namespace App\Services\Bot\Payments\Gateways;

use Closure;

final class TestGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        return ['id' => $order['reference'], 'url' => $urls['status']];
    }
}
