<?php

declare(strict_types=1);

namespace Capell\Core\Testing\Assertions;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Throwable;

/**
 * Asks the database how it reads the tables of a question, and names the columns that need an index.
 */
final class QueryPlans
{
    /**
     * Columns that name the person who did something. They are looked up only when a person is deleted for good, and
     * MySQL and MariaDB index them by themselves, so they do not each need an index of their own.
     */
    private const string PERSON_COLUMN = '/^(\w+_by|(\w+_)?user_id|actor_id|approver_id|moderator_id)$/';

    /**
     * @param  array<mixed>  $bindings
     * @return list<string> The tables read from end to end because no index fits the question.
     */
    public static function tablesReadWhole(Connection $connection, string $sql, array $bindings = []): array
    {
        if (preg_match('/^\s*(select|update|delete)\b/i', $sql) !== 1) {
            return [];
        }

        $isSqlite = $connection instanceof SQLiteConnection;
        $statement = $connection->getPdo()->prepare(($isSqlite ? 'explain query plan ' : 'explain ') . $sql);

        foreach (array_values($connection->prepareBindings($bindings)) as $position => $binding) {
            $statement->bindValue($position + 1, $binding, is_int($binding) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $statement->execute();
        $tables = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = $isSqlite ? self::wholeInSqlite((string) $row['detail']) : self::wholeInMySql($row);

            if ($table !== null) {
                $tables[] = $table;
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * The lookups of a question that no index can help: "table (column, column)".
     *
     * @param  array<mixed>  $bindings
     * @return list<string>
     */
    public static function lookupsWithoutIndex(Connection $connection, string $sql, array $bindings = []): array
    {
        $question = str_replace('`', '"', $sql);
        $names = [];
        preg_match_all('/\b(?:from|join|update|into) "(\w+)"(?: as "(\w+)")?/i', $question, $found, PREG_SET_ORDER);

        foreach ($found as $match) {
            $names[$match[2] ?? $match[1]] = $match[1];
        }

        $lookups = [];

        foreach (self::tablesReadWhole($connection, $sql, $bindings) as $name) {
            // Deleting a row also checks the tables that point at it. Those are foreignKeysWithoutIndex()'s.
            if (! isset($names[$name])) {
                continue;
            }

            $compared = '(?:=|<|>|in \(|is null|between)';
            $owner = preg_quote('"' . $name . '".', '/');
            // A question about one table may leave its name out.
            preg_match_all('/' . (count($names) === 1 ? '(?:' . $owner . ')?(?<!\.)' : $owner) . '"(\w+)" ' . $compared . '/i', $question, $columns);
            // An index does not help to find the half of a table where a switch is on.
            $switches = array_column(array_filter($connection->getSchemaBuilder()->getColumns($names[$name]), static fn (array $column): bool => in_array($column['type'], ['tinyint(1)', 'boolean'], true)), 'name');
            $columns = array_values(array_diff(array_unique($columns[1]), ['deleted_at'], $switches));
            $leading = array_map(static fn (array $index): string => $index['columns'][0], $connection->getSchemaBuilder()->getIndexes($names[$name]));

            if ($columns !== [] && array_intersect($columns, $leading) === []) {
                sort($columns);
                $lookups[] = $names[$name] . ' (' . implode(', ', $columns) . ')';
            }
        }

        return array_values(array_unique($lookups));
    }

    /**
     * Runs something and gives the lookups in it that no index can help, each with one question that makes it.
     *
     * @return array<string, string>
     */
    public static function lookupsWithoutIndexWhile(Closure $callback): array
    {
        $seen = [];
        $lookups = [];
        $watch = (object) ['isOn' => true];

        DB::listen(static function (QueryExecuted $query) use (&$seen, &$lookups, $watch): void {
            if ($watch->isOn !== true || isset($seen[$query->sql])) {
                return;
            }

            $seen[$query->sql] = true;

            try {
                foreach (self::lookupsWithoutIndex($query->connection, $query->sql, $query->bindings) as $lookup) {
                    $lookups[$lookup] ??= $query->sql;
                }
            } catch (Throwable) {
                // A temporary table may be gone, and then there is nothing left to ask about.
            }
        });

        try {
            $callback();
        } finally {
            $watch->isOn = false;
        }

        ksort($lookups);

        return $lookups;
    }

    /**
     * MySQL and MariaDB make an index for each foreign key. PostgreSQL and SQLite do not, so a migration has to.
     *
     * @return list<string> "table.column" of each foreign key without one, but not those that only name a person
     */
    public static function foreignKeysWithoutIndex(): array
    {
        $missing = [];

        foreach (Schema::getTables() as $table) {
            $indexes = null;

            foreach (Schema::getForeignKeys($table['name']) as $key) {
                $indexes ??= Schema::getIndexes($table['name']);
                $columns = $key['columns'];
                $isIndexed = array_any($indexes, static fn (array $index): bool => array_slice($index['columns'], 0, count($columns)) === $columns);

                if (! $isIndexed && preg_match(self::PERSON_COLUMN, $columns[0]) !== 1) {
                    $missing[] = $table['name'] . '.' . implode(',', $columns);
                }
            }
        }

        $missing = array_values(array_unique($missing));
        sort($missing);

        return $missing;
    }

    private static function wholeInSqlite(string $detail): ?string
    {
        if (preg_match('/^SEARCH (\w+) USING AUTOMATIC/', $detail, $found) === 1) {
            return $found[1];
        }

        return ! str_contains($detail, ' USING ') && preg_match('/^SCAN (?!CONSTANT)(\w+)/', $detail, $found) === 1 ? $found[1] : null;
    }

    /** @param array<string, mixed> $row */
    private static function wholeInMySql(array $row): ?string
    {
        $table = $row['table'] ?? null;

        return ($row['type'] ?? null) === 'ALL' && ($row['possible_keys'] ?? null) === null && is_string($table) && ! str_starts_with($table, '<') ? $table : null;
    }
}
