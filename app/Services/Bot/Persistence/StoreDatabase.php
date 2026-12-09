<?php

declare(strict_types=1);

namespace App\Services\Bot\Persistence;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOStatement;

final class StoreDatabase
{
    private int $lastId = 0;

    private function __construct(
        private readonly Connection $connection,
        public readonly ?int $storeId,
    ) {}

    public static function platform(): self
    {
        return new self(DB::connection(), null);
    }

    public static function store(int $storeId): self
    {
        if ($storeId < 0) {
            throw new LogicException('Invalid store ID.');
        }

        return new self(DB::connection(), $storeId);
    }

    public function query(string $sql, array $bindings = []): PDOStatement
    {
        if (str_contains($sql, '{{next:') && $this->connection->transactionLevel() === 0) {
            return $this->transaction(fn () => $this->query($sql, $bindings));
        }

        $statement = $this->connection->getPdo()->prepare($this->compile($sql));
        $statement->setFetchMode(PDO::FETCH_ASSOC);
        foreach (array_values($bindings) as $index => $value) {
            $statement->bindValue($index + 1, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();
        if ($this->storeId === null && preg_match('/^INSERT\b/i', $sql)) {
            $this->lastId = (int) $this->connection->getPdo()->lastInsertId();
        }

        return $statement;
    }

    public function lastInsertId(): int
    {
        return $this->lastId;
    }

    public function transaction(Closure $work): mixed
    {
        return $this->connection->transaction(function () use ($work): mixed {
            if ($this->storeId !== null) {
                $store = $this->connection->table('bot_stores')->where('id', $this->storeId);
                if ($this->connection->getDriverName() === 'sqlite') {
                    // A write acquires SQLite's reserved lock before reading scoped rows.
                    $store->update(['id' => $this->storeId]);
                } elseif ($store->lockForUpdate()->first() === null) {
                    throw new LogicException('Store record is missing.');
                }
            }

            return $work();
        });
    }

    /**
     * Raw joins use explicit store-scoped relations. The only substitutions are
     * developer-defined table/alias names and integer store/record identifiers.
     */
    private function compile(string $sql): string
    {
        $sql = preg_replace_callback('/\{\{(store|read|next)(?::([a-z_]+))?(?::([a-z_]+))?}}/', function (array $match): string {
            $store = $this->storeId ?? throw new LogicException('A store is required by this query.');
            $table = $match[2] ?? '';

            return match ($match[1]) {
                'store' => (string) $store,
                'next' => (string) ($this->lastId = 1 + (int) $this->connection->table('bot_'.$table)->where('store_id', $store)->max('id')),
                'read' => $this->relation($table, $match[3] ?? $table, $store),
            };
        }, $sql);

        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $sql = str_replace(['INSERT OR IGNORE', 'INSERT OR REPLACE'], ['INSERT IGNORE', 'REPLACE'], $sql);
            $sql = preg_replace('/ON CONFLICT\([^)]+\) DO UPDATE SET/i', 'ON DUPLICATE KEY UPDATE', $sql);
            $sql = preg_replace('/\bexcluded\.([a-z_]+)\b/i', 'VALUES($1)', $sql);
        }

        return $sql;
    }

    private function relation(string $table, string $alias, int $store): string
    {
        if ($table === 'active_access') {
            $now = time();

            return "(SELECT user_id, course_id, CASE WHEN COUNT(*) = COUNT(expires_at) THEN MAX(expires_at) END AS expires_at
                FROM bot_access_grants WHERE store_id = {$store} AND (expires_at IS NULL OR expires_at > {$now})
                GROUP BY user_id, course_id) AS {$alias}";
        }

        return "(SELECT * FROM bot_{$table} WHERE store_id = {$store}) AS {$alias}";
    }
}
