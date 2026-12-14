<?php

namespace App\Console\Commands;

use App\Services\Bot\CurrencyConverter;
use Illuminate\Console\Command;

final class BotSyncCurrencies extends Command
{
    protected $signature = 'bot:sync-currencies';

    protected $description = 'Fetch latest currency rates from CurrencyAPI and store them in bot_currency_rates';

    public function handle(CurrencyConverter $converter): int
    {
        $result = $converter->sync();
        if ($result['ok']) {
            $this->info($result['message']);

            return self::SUCCESS;
        }
        $this->warn($result['message']);

        return $result['status'] === 'skipped' ? self::SUCCESS : self::FAILURE;
    }
}
