<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bot;

use App\Services\Bot\BotApplication;
use App\Services\Bot\BotConfig;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TelegramWebhookController
{
    public function __invoke(Request $request, BotApplication $application): Response
    {
        if (! $request->isMethod('POST')) {
            return response('', 405, ['Allow' => 'POST']);
        }

        $route = $request->query('project', '');
        $secret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');
        $project = null;
        if (! is_string($route) || $secret === '') {
            return response('', 403);
        }
        if ($route === '') {
            if (! hash_equals(BotConfig::webhookSecret(), $secret)) {
                return response('', 403);
            }
        } else {
            $project = $application->projects()->webhookProject($route, $secret);
            if ($project === null) {
                return response('', 403);
            }
        }

        $raw = $request->getContent();
        if (strlen($raw) > 2_097_152) {
            return response('', 413);
        }
        $update = json_decode($raw, true);
        if (! is_array($update) || ! is_int($update['update_id'] ?? null)) {
            return response('', 400);
        }

        return $application->update($update, $project) ? response()->noContent() : response('', 503);
    }
}
