<?php

namespace App\Console\Commands;

use App\Services\Bot\Persistence\LegacyImporter;
use Illuminate\Console\Command;

final class BotImport extends Command
{
    protected $signature = 'bot:import {sqlite : Path to the old main SQLite file}
        {--dry-run : Count rows without writing to Laravel}';

    protected $description = 'Import the legacy SQLite database and its sibling project databases';

    public function handle(LegacyImporter $importer): int
    {
        $counts = $importer->import($this->argument('sqlite'), (bool) $this->option('dry-run'));

        $this->table(['Store', 'Rows'], array_map(
            static fn (int|string $store, int $rows): array => [$store === 0 ? 'main' : $store, $rows],
            array_keys($counts), $counts,
        ));

        return self::SUCCESS;
    }
}
