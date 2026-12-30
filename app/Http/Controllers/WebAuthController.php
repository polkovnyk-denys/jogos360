<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Bot\AdminSupportDirectory;
use App\Services\Bot\AdminUsersDirectory;
use App\Services\Bot\CurrencyConverter;
use App\Services\Bot\Platform\RevenueLimitService;
use App\Services\Bot\QueueMonitor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class WebAuthController extends Controller
{
    public function home(Request $request, QueueMonitor $monitor): View
    {
        $user = $request->user();
        $starsRate = CurrencyConverter::starsUsdRateX1000();

        return view('bot.home', [
            'user' => $user,
            'section' => 'settings',
            'starsRateLabel' => CurrencyConverter::formatStarsRateUsd($starsRate).' / 1000 ⭐',
            'starsPerUnitLabel' => CurrencyConverter::formatPerStarUsd($starsRate),
            'monitor' => $user !== null
                ? $monitor->snapshot((string) $request->query('queue', ''), (string) $request->query('status', ''))
                : null,
        ]);
    }

    public function queues(Request $request, QueueMonitor $monitor): View
    {
        return $this->home($request, $monitor);
    }

    public function users(Request $request, AdminUsersDirectory $directory): View
    {
        $user = $request->user();

        return view('bot.users', [
            'user' => $user,
            'section' => 'users',
            'directory' => $directory->snapshot(
                (string) $request->query('type', 'authors'),
                (string) $request->query('q', ''),
                (string) $request->query('store', ''),
                $user?->id,
            ),
        ]);
    }

    public function support(Request $request, AdminSupportDirectory $directory): View
    {
        return view('bot.support', [
            'user' => $request->user(),
            'section' => 'support',
            'support' => $directory->snapshot(
                (string) $request->query('tab', 'stores'),
                (string) $request->query('status', 'all'),
                (string) $request->query('store', ''),
                (string) $request->query('q', ''),
            ),
        ]);
    }

    public function showUser(Request $request, int $telegramId, AdminUsersDirectory $directory): View
    {
        $detail = $directory->sellerDetail($telegramId);
        abort_if($detail === null, 404);

        return view('bot.user-detail', [
            'user' => $request->user(),
            'section' => 'users',
            'seller' => $detail,
        ]);
    }

    public function giftPlan(Request $request, int $telegramId): RedirectResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'duration_mode' => ['nullable', 'in:days,date,forever'],
            'duration_preset' => ['nullable', 'string'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'expires_date' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $plan = RevenueLimitService::planById((int) $validated['plan_id']);
        if ($plan === null) {
            return redirect()
                ->route('users.index', ['type' => 'authors'])
                ->with('gift_error', 'Выбранный тариф не найден.');
        }

        $mode = (string) ($validated['duration_mode'] ?? 'days');
        $durationDays = null;

        if ($mode === 'date') {
            $dateStr = (string) ($validated['expires_date'] ?? '');
            if ($dateStr === '') {
                return redirect()
                    ->route('users.index', ['type' => 'authors'])
                    ->with('gift_error', 'Выберите дату окончания действия тарифа.');
            }
            $tz = QueueMonitor::resolveTimezone();
            $target = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, $tz);
            if ($target === false) {
                return redirect()
                    ->route('users.index', ['type' => 'authors'])
                    ->with('gift_error', 'Некорректная дата окончания.');
            }
            $endOfDay = $target->setTime(23, 59, 59)->getTimestamp();
            $diffSeconds = $endOfDay - time();
            if ($diffSeconds <= 0) {
                return redirect()
                    ->route('users.index', ['type' => 'authors'])
                    ->with('gift_error', 'Дата окончания должна быть в будущем.');
            }
            $durationDays = max(1, (int) ceil($diffSeconds / 86400));
        } elseif ($mode === 'days') {
            $customDays = isset($validated['duration_days']) && $validated['duration_days'] !== ''
                ? (int) $validated['duration_days']
                : null;
            $preset = (string) ($validated['duration_preset'] ?? '30');
            if ($customDays !== null && $customDays > 0) {
                $durationDays = $customDays;
            } elseif (ctype_digit($preset) && (int) $preset > 0) {
                $durationDays = (int) $preset;
            } else {
                $durationDays = 30;
            }
        } else {
            $durationDays = null;
        }

        $noteText = trim((string) ($validated['note'] ?? ''));
        $grant = RevenueLimitService::grantGiftedPlan(
            $telegramId,
            (int) $plan['id'],
            $durationDays,
            null,
            'gift',
            $noteText !== '' ? 'Web gift: '.$noteText : 'Web admin gift',
        );

        $durationLabel = $grant['duration_days'] !== null
            ? "на {$grant['duration_days']} дн."
            : 'без ограничения срока';

        return redirect()
            ->route('users.index', ['type' => 'authors'])
            ->with('gift_status', "Пользователю {$telegramId} присвоен тариф «{$grant['plan']['name']}» {$durationLabel}.");
    }

    public function messageUser(Request $request, int $telegramId): RedirectResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
        ], [
            'message.required' => 'Введите текст сообщения.',
            'message.max' => 'Сообщение не должно превышать 4000 символов.',
        ]);

        $text = trim((string) $validated['message']);
        if ($text === '') {
            return redirect()
                ->route('users.show', $telegramId)
                ->with('message_error', 'Введите текст сообщения.');
        }

        $sent = RevenueLimitService::notifyOwner($telegramId, $text);
        if (! $sent) {
            return redirect()
                ->route('users.show', $telegramId)
                ->with('message_error', 'Не удалось отправить сообщение через бот. Проверьте BOT_TOKEN и что пользователь запустил бота.');
        }

        return redirect()
            ->route('users.show', $telegramId)
            ->with('message_status', "Сообщение отправлено пользователю {$telegramId} через бот.");
    }

    public function toggleProjectBlock(Request $request, int $telegramId, int $projectId): RedirectResponse
    {
        $owns = DB::table('bot_project_owners')
            ->where('user_id', $telegramId)
            ->where('project_id', $projectId)
            ->exists();
        abort_if(! $owns, 404);

        $project = DB::table('bot_projects')->where('id', $projectId)->first(['id', 'username', 'enabled']);
        abort_if($project === null, 404);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'notify_owner' => ['nullable', 'boolean'],
        ]);

        $currentlyEnabled = (int) $project->enabled === 1;
        $nextEnabled = $currentlyEnabled ? 0 : 1;
        $reason = trim((string) ($validated['reason'] ?? ''));

        DB::table('bot_projects')
            ->where('id', $projectId)
            ->update(['enabled' => $nextEnabled]);

        if ($nextEnabled === 0) {
            DB::table('bot_bot_settings')->updateOrInsert(
                ['store_id' => $projectId, 'name' => 'admin_block_reason'],
                ['value' => $reason !== '' ? $reason : 'Заблокирован администратором платформы'],
            );
        } else {
            DB::table('bot_bot_settings')
                ->where('store_id', $projectId)
                ->where('name', 'admin_block_reason')
                ->delete();
        }

        if ($request->boolean('notify_owner')) {
            $botLabel = trim((string) ($project->username ?? '')) !== ''
                ? '@'.ltrim((string) $project->username, '@')
                : "#{$projectId}";
            if ($nextEnabled === 0) {
                $msg = "🚫 Ваш бот {$botLabel} был заблокирован администратором платформы.";
                if ($reason !== '') {
                    $msg .= "\n\nПричина: {$reason}";
                }
            } else {
                $msg = "✅ Ваш бот {$botLabel} разблокирован администратором платформы и снова активен.";
            }
            RevenueLimitService::notifyOwner($telegramId, $msg);
        }

        $statusMessage = $nextEnabled === 0
            ? "Бот проекта #{$projectId} заблокирован."
            : "Бот проекта #{$projectId} разблокирован.";

        return redirect()
            ->route('users.show', $telegramId)
            ->with('message_status', $statusMessage);
    }

    public function runTick(Request $request): RedirectResponse
    {
        Artisan::call('bot:tick');

        return redirect()
            ->route('home', array_filter($request->only(['queue', 'status'])))
            ->with('tick_status', 'Тик планировщика выполнен — журнал за последние 10 минут обновлён.');
    }

    public function syncCurrencies(Request $request, CurrencyConverter $converter): RedirectResponse
    {
        $result = $converter->sync();

        return redirect()
            ->route('home', array_filter($request->only(['queue', 'status'])))
            ->with($result['ok'] ? 'currency_status' : 'currency_error', $result['message']);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'Укажите e-mail.',
            'email.email' => 'Введите корректный e-mail адрес.',
            'password.required' => 'Введите пароль.',
        ]);

        $throttleKey = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()
                ->withErrors(['email' => "Слишком много попыток входа. Повторите через {$seconds} сек."])
                ->onlyInput('email');
        }

        if (! Auth::attempt([
            'email' => trim($credentials['email']),
            'password' => $credentials['password'],
        ], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            return back()
                ->withErrors(['email' => 'Неверный e-mail или пароль.'])
                ->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        return redirect()->intended(route('home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
