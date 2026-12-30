<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lists, clean-ups and links look rows up by these columns, or show the first rows in their order. Without an index the
 * database reads the whole table for each of them. A table that already has an index beginning with the same columns
 * keeps the one it has: MySQL and MariaDB make one for every foreign key, PostgreSQL and SQLite do not.
 */
return new class extends Migration
{
    /** PostgreSQL holds up every write to a table until the transaction ends, so each index is a step of its own. */
    public $withinTransaction = false;

    public function up(): void
    {
        foreach ($this->indexes() as [$table, $columns]) {
            if (! Schema::hasColumns($table, $columns) || $this->isIndexed($table, $columns)) {
                continue;
            }

            // capell-security-scan: dynamic-table adds indexes to the tables listed in indexes()
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $this->name($table, $columns)));
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as [$table, $columns]) {
            $name = $this->name($table, $columns);

            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                // capell-security-scan: dynamic-table drops the indexes this migration added
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }

    /** @return list<array{string, list<string>}> table, columns */
    private function indexes(): array
    {
        return [
            [TableName::resolve('marketplace_install_attempts'), ['created_at']],
            [TableName::resolve('marketplace_install_attempts'), ['retry_of_id']],
            [TableName::resolve('marketplace_install_intents'), ['created_at']],
        ];
    }

    /** @param list<string> $columns */
    private function name(string $table, array $columns): string
    {
        $name = strtolower(Schema::getConnection()->getTablePrefix() . $table . '_' . implode('_', $columns) . '_lookup');

        return strlen($name) <= TableName::MAX_IDENTIFIER_LENGTH ? $name : substr($name, 0, 54) . '_' . substr(hash('sha256', $name), 0, 8);
    }

    /** @param list<string> $columns */
    private function isIndexed(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (array_slice($index['columns'], 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }
};
