<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * The list of people is filtered by role, and deleting a role or permission looks for everybody who has it. Every index
 * these tables come with begins with another column, so PostgreSQL and SQLite read the whole table for it. MySQL and
 * MariaDB already have an index for each link, and this leaves them as they are.
 *
 * An embedded install does not run this, because there the tables belong to the application.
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
            [$this->configured('table_names.model_has_permissions', 'model_has_permissions'), [$this->configured('column_names.permission_pivot_key', 'permission_id')]],
            [$this->configured('table_names.model_has_roles', 'model_has_roles'), [$this->configured('column_names.role_pivot_key', 'role_id')]],
            [$this->configured('table_names.role_has_permissions', 'role_has_permissions'), [$this->configured('column_names.role_pivot_key', 'role_id')]],
        ];
    }

    private function configured(string $key, string $default): string
    {
        $name = Config::get('permission.' . $key);

        return is_string($name) && $name !== '' ? $name : $default;
    }

    /** @param list<string> $columns */
    private function name(string $table, array $columns): string
    {
        // A site can name these tables with their schema, and the name of an index cannot have one.
        $name = str_replace(['-', '.'], '_', strtolower(Schema::getConnection()->getTablePrefix() . $table . '_' . implode('_', $columns) . '_lookup'));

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
