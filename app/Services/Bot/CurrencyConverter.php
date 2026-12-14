<?php

declare(strict_types=1);

namespace App\Services\Bot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CurrencyConverter
{
    public const ENDPOINT = 'https://api.currencyapi.com/v3/latest';

    /** @var int Default USD value (scaled x100) for 1,000 Telegram Stars (1300 = $13.00). */
    public const DEFAULT_STARS_USD_RATE_X1000 = 1300;

    /** @var list<string> */
    public const FEATURED_CURRENCIES = [
        'USD', 'EUR', 'UAH', 'RUB', 'GEL', 'PLN', 'KZT', 'BYN', 'TRY', 'GBP',
        'CAD', 'CHF', 'CZK', 'MDL', 'AZN', 'AMD', 'UZS', 'BRL', 'JPY', 'THB',
        'USDT', 'USDC', 'BTC', 'ETH',
    ];

    /**
     * Fetch latest USD-based FX rates from CurrencyAPI and persist them into bot_currency_rates.
     *
     * @return array{ok: bool, status: string, count: int, message: string}
     */
    public function sync(?int $now = null): array
    {
        $now ??= time();
        $apiKey = trim((string) config('bot.currency_api_key', ''));
        if ($apiKey === '') {
            $message = 'Пропущено обновление курсов: не задан CURRENCY_API_KEY.';
            QueueMonitor::record('currency_rates', 'skipped', $message, reference: 'currencyapi', timestamp: $now);

            return ['ok' => false, 'status' => 'skipped', 'count' => 0, 'message' => $message];
        }

        $lock = Cache::lock('bot:currency_sync', 300);
        if (! $lock->get()) {
            return ['ok' => false, 'status' => 'locked', 'count' => 0, 'message' => 'Обновление курсов уже выполняется.'];
        }

        try {
            try {
                $response = Http::connectTimeout(5)->timeout(15)
                    ->withHeaders(['apikey' => $apiKey])
                    ->get(self::ENDPOINT);
            } catch (Throwable $exception) {
                $message = 'Ошибка соединения с CurrencyAPI: '.$exception->getMessage();
                QueueMonitor::record('currency_rates', 'failed', $message, reference: 'currencyapi', timestamp: $now);

                return ['ok' => false, 'status' => 'failed', 'count' => 0, 'message' => $message];
            }

            if (! $response->successful()) {
                $message = 'CurrencyAPI вернул HTTP '.$response->status().'.';
                QueueMonitor::record('currency_rates', 'failed', $message, reference: 'currencyapi:http_'.$response->status(), timestamp: $now);

                return ['ok' => false, 'status' => 'failed', 'count' => 0, 'message' => $message];
            }

            $json = $response->json();
            $data = is_array($json) ? ($json['data'] ?? null) : null;
            if (! is_array($data) || $data === []) {
                $message = 'Некорректный или пустой ответ CurrencyAPI (отсутствует data).';
                QueueMonitor::record('currency_rates', 'failed', $message, reference: 'currencyapi:invalid_json', timestamp: $now);

                return ['ok' => false, 'status' => 'failed', 'count' => 0, 'message' => $message];
            }

            $rates = ['USD' => 1.0];
            foreach ($data as $key => $entry) {
                $code = is_array($entry) && is_string($entry['code'] ?? null)
                    ? strtoupper(trim($entry['code']))
                    : strtoupper(trim((string) $key));
                $rawValue = is_array($entry) ? ($entry['value'] ?? null) : $entry;
                if (! preg_match('/^[A-Z0-9]{2,16}$/D', $code) || ! is_numeric($rawValue)) {
                    continue;
                }
                $value = (float) $rawValue;
                if ($value > 0.0 && is_finite($value)) {
                    $rates[$code] = $value;
                }
            }

            if (count($rates) <= 1) {
                $message = 'CurrencyAPI не вернул ни одного валидного курса валют.';
                QueueMonitor::record('currency_rates', 'failed', $message, reference: 'currencyapi:empty', timestamp: $now);

                return ['ok' => false, 'status' => 'failed', 'count' => 0, 'message' => $message];
            }

            $rows = [];
            foreach ($rates as $code => $rate) {
                $rows[] = [
                    'code' => $code,
                    'rate_per_usd' => number_format($rate, 10, '.', ''),
                    'updated_at' => $now,
                ];
            }

            DB::transaction(function () use ($rows): void {
                foreach (array_chunk($rows, 100) as $batch) {
                    DB::table('bot_currency_rates')->upsert($batch, ['code'], ['rate_per_usd', 'updated_at']);
                }
            });

            $count = count($rows);
            $message = "Обновлено курсов валют: {$count} (CurrencyAPI v3).";
            QueueMonitor::record('currency_rates', 'sent', $message, reference: 'currencyapi:'.$count, timestamp: $now);

            return ['ok' => true, 'status' => 'sent', 'count' => $count, 'message' => $message];
        } finally {
            $lock->release();
        }
    }

    /** Convert an integer minor-unit amount (cents) between two currencies via stored USD-based rates. */
    public static function convertMinor(int $minorAmount, string $fromCurrency, string $toCurrency): ?int
    {
        if ($minorAmount < 0) {
            return null;
        }
        $from = strtoupper(trim($fromCurrency));
        $to = strtoupper(trim($toCurrency));
        if ($from === '' || $to === '' || $from === 'FREE' || $to === 'FREE' || $from === 'XTR' || $to === 'XTR') {
            return null;
        }
        if ($from === $to) {
            return $minorAmount;
        }
        if ($minorAmount === 0) {
            return 0;
        }

        $rows = DB::table('bot_currency_rates')
            ->whereIn('code', [$from, $to])
            ->pluck('rate_per_usd', 'code')
            ->all();

        $fromRate = isset($rows[$from]) ? (float) $rows[$from] : ($from === 'USD' ? 1.0 : 0.0);
        $toRate = isset($rows[$to]) ? (float) $rows[$to] : ($to === 'USD' ? 1.0 : 0.0);
        if ($fromRate <= 0.0 || $toRate <= 0.0) {
            return null;
        }

        return (int) round(((float) $minorAmount) * ($toRate / $fromRate));
    }

    /** Resolve USD price of 1,000 Telegram Stars scaled by 1,000 (1300 = $13.00 per 1,000 Stars). */
    public static function starsUsdRateX1000(?int $override = null): int
    {
        if ($override !== null && $override > 0) {
            return $override;
        }
        $raw = config('bot.stars_usd_sell_rate_x1000', self::DEFAULT_STARS_USD_RATE_X1000);
        $parsed = is_numeric($raw) ? (int) $raw : 0;

        return $parsed > 0 ? $parsed : self::DEFAULT_STARS_USD_RATE_X1000;
    }

    /**
     * Convert a tariff minor-unit price (cents) to whole Telegram Stars via stored USD-based FX rates.
     */
    public static function convertMinorToStars(int $minorAmount, string $fromCurrency, ?int $rateX1000 = null): ?int
    {
        if ($minorAmount <= 0) {
            return $minorAmount === 0 ? 0 : null;
        }
        $from = strtoupper(trim($fromCurrency));
        if ($from === '' || $from === 'FREE') {
            return null;
        }
        if ($from === 'XTR') {
            return $minorAmount;
        }
        $starsRate = self::starsUsdRateX1000($rateX1000);
        $fromRate = $from === 'USD'
            ? 1.0
            : (float) (DB::table('bot_currency_rates')->where('code', $from)->value('rate_per_usd') ?? 0.0);
        if ($fromRate <= 0.0 || ! is_finite($fromRate)) {
            return null;
        }

        $exactStars = ((float) $minorAmount * 1000.0) / ($fromRate * (float) $starsRate);
        if (! is_finite($exactStars) || $exactStars <= 0.0 || $exactStars > 10_000_000.0) {
            return null;
        }

        return max(1, (int) ceil(round($exactStars, 6)));
    }

    /** Format rate_x1000 (USD cents per 1,000 Stars) as "$13.00". */
    public static function formatStarsRateUsd(int $rateX1000): string
    {
        return '$'.number_format(max(1, $rateX1000) / 100, 2, '.', '');
    }

    /** Format per-Star USD value from rate_x1000 as "$0.013". */
    public static function formatPerStarUsd(int $rateX1000): string
    {
        $formatted = number_format(max(1, $rateX1000) / 100000, 5, '.', '');
        $trimmed = preg_replace('/(\.\d{2,}?)0+$/', '$1', $formatted);

        return '$'.($trimmed ?? $formatted);
    }
}
