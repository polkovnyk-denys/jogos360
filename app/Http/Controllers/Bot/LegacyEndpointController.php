<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bot;

use App\Services\Bot\BotApplication;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LegacyEndpointController
{
    public function __invoke(Request $request, BotApplication $application): Response
    {
        return $request->query->has('checkout')
            ? (new CheckoutController)($request, $application)
            : (new TelegramWebhookController)($request, $application);
    }
}
