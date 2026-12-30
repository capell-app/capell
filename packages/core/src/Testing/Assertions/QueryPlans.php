<?php

declare(strict_types=1);

namespace Capell\Core\Testing\Assertions;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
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

        self::refuseOtherDatabases($connection);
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
        $names = self::tableNames($question);
        $lookups = [];

        foreach (self::tablesReadWhole($connection, $sql, $bindings) as $name) {
            // Deleting a row also checks the tables that point at it. Those are foreignKeysWithoutIndex()'s.
            if (! isset($names[$name])) {
                continue;
            }

            // Not <>: nearly every row is another one, so an index leaves little out.
            $compared = '(?:=|<(?!>)|>|in \(|is null|between)';
            $owner = preg_quote('"' . $name . '".', '/');
            // A question about one table may leave its name out.
            preg_match_all('/' . (count($names) === 1 ? '(?:' . $owner . ')?(?<!\.)' : $owner) . '"(\w+)" ' . $compared . '/i', $question, $columns);
            // A relation is asked for with its column last: "posts"."id" = "comments"."post_id".
            preg_match_all('/" (?:=|<|>|<=|>=) ' . $owner . '"(\w+)"/i', $question, $last);
            $columns[1] = [...$columns[1], ...$last[1]];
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
        self::refuseOtherDatabases(DB::connection());

        return self::foundWhile($callback, static fn (QueryExecuted $query): array => self::lookupsWithoutIndex($query->connection, $query->sql, $query->bindings));
    }

    /**
     * The order of a page of rows that no index has ready: "table (column)". The database then sorts the whole table for
     * the few rows it shows. Only a question for more than one row counts, because that is how a list asks.
     *
     * @return list<string>
     */
    public static function ordersWithoutIndex(Connection $connection, string $sql): array
    {
        $question = str_replace('`', '"', $sql);
        $outer = $question;

        // Without what stands in brackets, so that a question inside this one does not lend it its table or its order.
        do {
            $before = $outer;
            $outer = preg_replace('/\([^()]*\)/', '', $before) ?? $before;
        } while ($outer !== $before);

        if (preg_match('/ order by (?:"(\w+)"\.)?"(\w+)"(?: asc| desc)?(?:,.*)? limit (?!1\b)\d+(?: offset \d+)?$/i', $outer, $order) !== 1) {
            return [];
        }

        $names = self::tableNames($outer);
        $table = $names[$order[1] !== '' ? $order[1] : array_key_first($names)] ?? null;
        $schema = $connection->getSchemaBuilder();

        // A count or another made-up column cannot have an index.
        if ($table === null || ! $schema->hasColumn($table, $order[2])) {
            return [];
        }

        foreach ($schema->getIndexes($table) as $index) {
            $position = array_search($order[2], $index['columns'], true);

            // An index on (site, date) has the dates of one site in order, so it serves a list of one site.
            if ($position !== false && array_all(array_slice($index['columns'], 0, $position), static fn (string $column): bool => str_contains($question, '"' . $column . '" = '))) {
                return [];
            }
        }

        return [$table . ' (' . $order[2] . ')'];
    }

    /**
     * Runs something and gives the orders in it that no index has ready, each with one question that asks for it.
     *
     * @return array<string, string>
     */
    public static function ordersWithoutIndexWhile(Closure $callback): array
    {
        return self::foundWhile($callback, static fn (QueryExecuted $query): array => self::ordersWithoutIndex($query->connection, $query->sql));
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
                // A unique index on the first of the columns already leads to a single row.
                $isIndexed = array_any($indexes, static fn (array $index): bool => array_slice($index['columns'], 0, count($columns)) === $columns
                    || ($index['unique'] && array_slice($columns, 0, count($index['columns'])) === $index['columns']));

                if (! $isIndexed && preg_match(self::PERSON_COLUMN, $columns[0]) !== 1) {
                    $missing[] = $table['name'] . '.' . implode(',', $columns);
                }
            }
        }

        $missing = array_values(array_unique($missing));
        sort($missing);

        return $missing;
    }

    /**
     * @param  Closure(QueryExecuted): list<string>  $find
     * @return array<string, string>
     */
    private static function foundWhile(Closure $callback, Closure $find): array
    {
        $seen = [];
        $lookups = [];
        $watch = (object) ['isOn' => true];

        DB::listen(static function (QueryExecuted $query) use ($find, &$seen, &$lookups, $watch): void {
            if ($watch->isOn !== true || isset($seen[$query->sql])) {
                return;
            }

            $seen[$query->sql] = true;

            try {
                foreach ($find($query) as $lookup) {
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

    /** @return array<string, string> Each table of a question by the name the question gives it. */
    private static function tableNames(string $question): array
    {
        $names = [];
        preg_match_all('/\b(?:from|join|update|into) "(\w+)"(?: as "(\w+)")?/i', $question, $found, PREG_SET_ORDER);

        foreach ($found as $match) {
            $names[$match[2] ?? $match[1]] = $match[1];
        }

        return $names;
    }

    /** Another database explains itself in other words, and every question would seem to have its index. */
    private static function refuseOtherDatabases(Connection $connection): void
    {
        throw_unless($connection instanceof SQLiteConnection || $connection instanceof MySqlConnection, LogicException::class, 'QueryPlans reads the plans of SQLite, MySQL and MariaDB only.');
    }

    private static function wholeInSqlite(string $detail): ?string
    {
        if (preg_match('/^SEARCH (\w+) USING AUTOMATIC/', $detail, $found) === 1) {
            return $found[1];
        }

        // A scan that uses an index follows it for the order only, and still reads every row to find some.
        return preg_match('/^SCAN (?!CONSTANT)(\w+)/', $detail, $found) === 1 ? $found[1] : null;
    }

    /** @param array<string, mixed> $row */
    private static function wholeInMySql(array $row): ?string
    {
        $table = $row['table'] ?? null;

        return in_array($row['type'] ?? null, ['ALL', 'index'], true) && ($row['possible_keys'] ?? null) === null && is_string($table) && ! str_starts_with($table, '<') ? $table : null;
    }
}
