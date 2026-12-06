<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

/**
 * Matches logged SQL the same way on every database driver the suite runs on.
 *
 * SQLite and PostgreSQL quote identifiers with double quotes and MySQL and MariaDB with
 * backticks, so a query-count test that matches one driver's quoting counts nothing on the other.
 */
final class QueryMatcher
{
    /**
     * Remove identifier quoting so one pattern matches the query on every driver.
     */
    public static function normalise(string $sql): string
    {
        return str_replace(['"', '`'], '', $sql);
    }

    /**
     * The keys read by an eager-load style `select * from <table> where <table>.<column> in (...)`,
     * or null when the query is not one. Integer keys are written into the SQL; other keys are bound.
     *
     * @param  array<array-key, mixed>  $bindings
     * @return list<string>|null
     */
    public static function keysLoaded(string $sql, string $table, array $bindings = [], string $column = 'id'): ?array
    {
        $pattern = sprintf(
            '/^select \* from %1$s where %1$s\.%2$s in \(([^)]*)\)/',
            preg_quote($table, '/'),
            preg_quote($column, '/'),
        );

        if (preg_match($pattern, self::normalise($sql), $matches) !== 1) {
            return null;
        }

        $keys = array_map(trim(...), explode(',', $matches[1]));

        if (array_unique($keys) === ['?']) {
            return array_map(
                static fn (mixed $binding): string => is_scalar($binding) ? (string) $binding : '',
                array_slice(array_values($bindings), 0, count($keys)),
            );
        }

        return $keys;
    }
}
