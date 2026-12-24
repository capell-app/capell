<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * MySQL sorts the keys of a JSON object when it stores it: the shortest first, then by their bytes. SQLite and MariaDB
 * keep them as they came, so a test there cannot see that an order is lost. This rewrites a stored value the way MySQL
 * would have stored it. On MySQL itself there is nothing left to do.
 */
final class MySqlKeyOrder
{
    public static function store(string $table, string $column, mixed $id): void
    {
        $connection = DB::connection();

        if ($connection instanceof MySqlConnection && ! $connection->isMaria()) {
            return;
        }

        $stored = $connection->table($table)->where('id', $id)->value($column);

        if (is_string($stored)) {
            $connection->table($table)->where('id', $id)->update([$column => json_encode(self::sort(json_decode($stored)), JSON_THROW_ON_ERROR)]);
        }
    }

    private static function sort(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sort(...), $value);
        }

        if (! is_object($value)) {
            return $value;
        }

        $members = get_object_vars($value);
        uksort($members, static fn (int|string $one, int|string $other): int => [strlen((string) $one), (string) $one] <=> [strlen((string) $other), (string) $other]);

        return (object) array_map(self::sort(...), $members);
    }
}
