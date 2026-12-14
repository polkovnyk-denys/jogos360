<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bot;

use App\Services\Bot\BotApplication;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CryptoBotWebhookController
{
    public function __invoke(Request $request, string $store, BotApplication $application): Response
    {
        if ($store === 'main') {
            $bot = $application->mainBot();
        } elseif (preg_match('/^[1-9][0-9]{0,17}$/D', $store)) {
            $projects = $application->projects();
            $project = $projects->checkoutProject($store);
            if ($project === null) {
                return response('', 404);
            }
            $bot = $projects->bot($project);
        } else {
            return response('', 404);
        }

        return $bot->handleCryptoBotWebhook($request);
    }
}
