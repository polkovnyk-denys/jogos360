<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Bot\AdminUsersDirectory;
use App\Services\Bot\CurrencyConverter;
use App\Services\Bot\Platform\RevenueLimitService;
use App\Services\Bot\QueueMonitor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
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

    public function giftPlan(Request $request, int $telegramId): RedirectResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'duration_preset' => ['nullable', 'string'],
            'duration_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $plan = RevenueLimitService::planById((int) $validated['plan_id']);
        if ($plan === null) {
            return redirect()
                ->route('users.index')
                ->with('gift_error', 'Выбранный тариф не найден.');
        }

        $preset = (string) ($validated['duration_preset'] ?? '30');
        $customDays = isset($validated['duration_days']) && $validated['duration_days'] !== ''
            ? (int) $validated['duration_days']
            : null;

        $durationDays = match (true) {
            $preset === 'custom' && $customDays !== null => $customDays > 0 ? $customDays : null,
            $preset === 'forever' => null,
            ctype_digit($preset) && (int) $preset > 0 => (int) $preset,
            default => null,
        };

        $grant = RevenueLimitService::grantGiftedPlan(
            $telegramId,
            (int) $plan['id'],
            $durationDays,
            null,
            'gift',
            trim((string) ($validated['note'] ?? '')) !== '' ? 'Web gift: '.trim((string) $validated['note']) : 'Web admin gift',
        );

        $durationLabel = $grant['duration_days'] !== null
            ? "на {$grant['duration_days']} дн."
            : 'без ограничения срока';

        return redirect()
            ->route('users.index')
            ->with('gift_status', "Пользователю {$telegramId} выдан тариф «{$grant['plan']['name']}» {$durationLabel}.");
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
