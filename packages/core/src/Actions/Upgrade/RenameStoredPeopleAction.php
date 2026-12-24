<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Data\StoredPeopleReportData;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\StoredPeopleColumns;
use Capell\Core\Support\Permissions\StoredPeopleTable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Earlier releases stored an application's people as "User" in the tables of Capell and its extensions. This writes
 * the name the application uses, so that what is stored about somebody is found again.
 *
 * Each group of rows is changed completely or not at all, and a changed row is not found a second time. If a run
 * stops half way, the next one goes on from there.
 *
 * @method static StoredPeopleReportData run(bool $dryRun = false)
 */
final class RenameStoredPeopleAction
{
    use AsFake;
    use AsObject;

    private const int ROWS_AT_A_TIME = 500;

    private const int TRIES = 3;

    public function handle(bool $dryRun = false): StoredPeopleReportData
    {
        $name = HostUserType::nameInUse();

        if ($name === null) {
            return new StoredPeopleReportData;
        }

        $rows = [];
        $doubles = [];

        foreach (StoredPeopleColumns::ofCapell() as ['connection' => $connection, 'table' => $table, 'type' => $column]) {
            if (! $this->earlier($connection, $table, $column)->exists()) {
                continue;
            }

            [$changed, $twice] = $dryRun ? $this->count($connection, $table, $column, $name) : $this->rename($connection, $table, $column, $name);
            $rows[$table . '.' . $column] = $changed;

            if ($twice > 0) {
                $doubles[$table . '.' . $column] = $twice;
            }
        }

        return new StoredPeopleReportData($name, $rows, $doubles);
    }

    /** @return array{int, int} rows, and how many of them were there twice */
    private function rename(Connection $connection, string $table, string $column, string $name): array
    {
        $stored = new StoredPeopleTable($connection, $table);
        $changed = 0;
        $twice = 0;

        do {
            [$rows, $doubles] = $connection->transaction(function () use ($connection, $stored, $table, $column, $name): array {
                $rows = $this->inOrder($this->earlier($connection, $table, $column), $stored)->limit(self::ROWS_AT_A_TIME)->lockForUpdate()->get();

                if (count($stored->key) === 1 && ! $stored->isUniqueBy($column)) {
                    $connection->table($table)->whereIn($stored->key[0], $rows->pluck($stored->key[0])->all())->update([$column => $name]);

                    return [$rows->count(), 0];
                }

                return [$rows->count(), $rows->filter(static fn (object $row): bool => $stored->change((array) $row, $column, $name))->count()];
            }, self::TRIES);

            $changed += $rows;
            $twice += $doubles;
        } while ($rows > 0);

        return [$changed, $twice];
    }

    /** @return array{int, int} */
    private function count(Connection $connection, string $table, string $column, string $name): array
    {
        $stored = new StoredPeopleTable($connection, $table);
        $rows = $this->earlier($connection, $table, $column)->count();

        return [$rows, $stored->isUniqueBy($column)
            ? $this->inOrder($this->earlier($connection, $table, $column), $stored)->lazy(self::ROWS_AT_A_TIME)
                ->filter(static fn (object $row): bool => $stored->double((array) $row, $column, $name) !== null)
                ->count()
            : 0];
    }

    private function earlier(Connection $connection, string $table, string $column): Builder
    {
        return HostUserType::whereEarlierName($connection->table($table), $column);
    }

    private function inOrder(Builder $query, StoredPeopleTable $stored): Builder
    {
        foreach ($stored->key as $key) {
            $query->orderBy($key);
        }

        return $query;
    }
}
