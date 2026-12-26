<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Support\TableName;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Changes one column of a row in one of Capell's tables, where a unique rule may already have a row with the new value.
 *
 * The two are then one record kept twice. The older row stays with its content, everything that belongs to the newer one
 * is moved to it, and the newer row goes. A block, a suspension or an opt-out in either row holds for the one that stays.
 */
final class StoredPeopleTable
{
    /** @var list<string> what tells one row from another */
    public readonly array $key;

    /** @var list<list<string>> */
    private readonly array $unique;

    /** @var list<string> */
    private readonly array $columns;

    /** @var list<array{string, string, string, array{string, list<string>}|null}>|null read once, however many rows are there twice */
    private ?array $references = null;

    /** @var array<string, self> */
    private array $others = [];

    public function __construct(private readonly Connection $connection, private readonly string $table)
    {
        $schema = $connection->getSchemaBuilder();
        $indexes = $schema->getIndexes($table);
        $primary = array_values(array_filter($indexes, static fn (array $index): bool => $index['primary']))[0]['columns'] ?? [];
        $this->columns = array_values($schema->getColumnListing($table));
        $this->key = $primary === [] ? $this->columns : array_values($primary);
        $this->unique = array_values(array_map(
            static fn (array $index): array => array_values($index['columns']),
            array_filter($indexes, static fn (array $index): bool => $index['unique'] || $index['primary']),
        ));
    }

    public function isUniqueBy(string $column): bool
    {
        return array_any($this->unique, static fn (array $columns): bool => in_array($column, $columns, true));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null the row that already has the value, where only one may
     */
    public function double(array $row, string $column, mixed $value, bool $lock = false): ?array
    {
        foreach ($this->unique as $columns) {
            if (! in_array($column, $columns, true)) {
                continue;
            }

            $same = [...array_intersect_key($row, array_flip($columns)), $column => $value];

            // Two rows without a value do not break a unique rule.
            if (in_array(null, $same, true)) {
                continue;
            }

            foreach ($this->where($same)->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())->get() as $found) {
                if ($this->keyOf((array) $found) !== $this->keyOf($row)) {
                    return (array) $found;
                }
            }
        }

        return null;
    }

    /**
     * Call it in a transaction.
     *
     * @param  array<string, mixed>  $row
     * @return bool whether the row was there twice
     */
    public function change(array $row, string $column, mixed $value): bool
    {
        $double = $this->double($row, $column, $value, lock: true);

        if ($double !== null) {
            [$kept, $dropped] = $this->isOlder($double, $row) ? [$double, $row] : [$row, $double];
            $this->moveWhatBelongsTo($dropped, $kept);
            $this->where($this->keyOf($dropped))->delete();
            $limits = StoredPeopleLimits::carriedOver($dropped, $kept);

            if ($limits !== []) {
                $this->where($this->keyOf($kept))->update($limits);
            }

            if ($kept === $double) {
                return true;
            }
        }

        $this->where($this->keyOf($row))->update([$column => $value]);

        return $double !== null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function keyOf(array $row): array
    {
        return array_intersect_key($row, array_flip($this->key));
    }

    /** @param  array<string, mixed>  $values */
    private function where(array $values): Builder
    {
        $query = $this->connection->table($this->table);

        foreach ($values as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $other
     */
    private function isOlder(array $one, array $other): bool
    {
        $made = [$one['created_at'] ?? null, $other['created_at'] ?? null];

        if (is_string($made[0]) && is_string($made[1]) && $made[0] !== $made[1]) {
            return $made[0] < $made[1];
        }

        $id = count($this->key) === 1 ? $this->key[0] : null;

        // Without a date or a number to go by, the row with the earlier name is the older one.
        return $id !== null && is_numeric($one[$id] ?? null) && is_numeric($other[$id] ?? null) && $one[$id] < $other[$id];
    }

    /**
     * @param  array<string, mixed>  $dropped
     * @param  array<string, mixed>  $kept
     */
    private function moveWhatBelongsTo(array $dropped, array $kept): void
    {
        foreach ($this->references ??= $this->references() as [$table, $column, $target, $also]) {
            $from = $dropped[$target] ?? null;
            if ($from === null) {
                continue;
            }

            if (($kept[$target] ?? null) === null) {
                continue;
            }

            $rows = $this->others[$table] ??= new self($this->connection, $table);

            // Each change takes the row out of what is asked for, so this comes to an end.
            while (($row = $rows->where([$column => $from])->when($also !== null, static fn (Builder $query): Builder => $query->whereIn($also[0] ?? '', $also[1] ?? []))->first()) !== null) {
                $rows->change((array) $row, $column, $kept[$target]);
            }
        }
    }

    /**
     * Every column that points to a row of this table: by a foreign key, by the usual name for one, or by type and key.
     *
     * @return list<array{string, string, string, array{string, list<string>}|null}> table, column, the column pointed to, and the types that mean this table
     */
    private function references(): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $prefix = $this->connection->getTablePrefix();
        $found = [];

        foreach ($schema->getTables($schema->getCurrentSchemaName()) as $table) {
            $name = $prefix !== '' && str_starts_with($table['name'], $prefix) ? substr($table['name'], strlen($prefix)) : $table['name'];

            foreach ($schema->getForeignKeys($name) as $foreign) {
                if ($foreign['foreign_table'] === $prefix . $this->table && count($foreign['columns']) === 1) {
                    $found[$name . '.' . $foreign['columns'][0]] = [$name, $foreign['columns'][0], $foreign['foreign_columns'][0], null];
                }
            }
        }

        if (count($this->key) !== 1) {
            return array_values($found);
        }

        $usualName = Str::singular(TableName::base($this->table)) . '_id';

        foreach (StoredPeopleColumns::capellTables() as [$connection, $table]) {
            if ($connection->getName() === $this->connection->getName() && $schema->hasColumn($table, $usualName)) {
                $found[$table . '.' . $usualName] ??= [$table, $usualName, $this->key[0], null];
            }
        }

        $types = array_keys(array_filter(Relation::morphMap(), fn (string $model): bool => new $model()->getTable() === $this->table));

        foreach ($types === [] ? [] : StoredPeopleColumns::ofCapell() as $column) {
            if ($column['connection']->getName() === $this->connection->getName()) {
                $found[$column['table'] . '.' . $column['type']] = [$column['table'], $column['key'], $this->key[0], [$column['type'], array_map(strval(...), $types)]];
            }
        }

        return array_values($found);
    }
}
