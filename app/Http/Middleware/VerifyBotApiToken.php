<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class VerifyBotApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = (string) $request->bearerToken();
        $expected = (string) config('bot.api_token');
        if ($expected !== '' && strlen($expected) >= 32 && hash_equals($expected, $bearer)) {
            return $next($request);
        }

        if (strlen($bearer) >= 32) {
            $authorId = DB::table('bot_platform_authors')
                ->where('api_token_hash', hash('sha256', $bearer))
                ->value('user_id');
            if ($authorId !== null) {
                $storeId = (int) $request->route('store');
                $admins = array_filter(array_map('intval', explode(',', (string) config('bot.admins'))));
                $ownsStore = $storeId > 0 && DB::table('bot_project_owners')
                    ->where('project_id', $storeId)
                    ->where('user_id', (int) $authorId)
                    ->exists();
                if ($ownsStore || in_array((int) $authorId, $admins, true)) {
                    return $next($request);
                }

                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        return response()->json(['message' => 'Unauthorized.'], 401);
    }
}
