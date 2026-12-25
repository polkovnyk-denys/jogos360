<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bot;

use App\Services\Bot\BotApplication;
use App\Services\Bot\Handlers\CourseBot;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProviderWebhookController
{
    public function cryptobot(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleCryptoBotWebhook($request) : response('', 404);
    }

    public function stripe(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleStripeWebhook($request) : response('', 404);
    }

    public function wayforpay(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleWayForPayWebhook($request) : response('', 404);
    }

    public function paypal(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handlePayPalWebhook($request) : response('', 404);
    }

    public function freedompayKz(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleFreedomPayKzWebhook($request) : response('', 404);
    }

    public function freedompayKg(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleFreedomPayKgWebhook($request) : response('', 404);
    }

    public function freedompayUz(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleFreedomPayUzWebhook($request) : response('', 404);
    }

    public function yoomoney(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleYooMoneyWebhook($request) : response('', 404);
    }

    public function robokassaKz(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleRobokassaKzWebhook($request) : response('', 404);
    }

    public function coinpayments(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleCoinPaymentsWebhook($request) : response('', 404);
    }

    public function cryptomus(Request $request, string $store, BotApplication $application): Response
    {
        $bot = $this->resolveBot($store, $application);

        return $bot !== null ? $bot->handleCryptomusWebhook($request) : response('', 404);
    }

    private function resolveBot(string $store, BotApplication $application): ?CourseBot
    {
        if ($store === 'main') {
            return $application->mainBot();
        }
        if (! preg_match('/^[1-9][0-9]{0,17}$/D', $store)) {
            return null;
        }
        $projects = $application->projects();
        $project = $projects->checkoutProject($store);

        return $project !== null ? $projects->bot($project) : null;
    }
}
