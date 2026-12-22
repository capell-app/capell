<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * Early releases recorded the team id permission migration before it also replaced the legacy
 * (pivot, model_id, model_type) primary key on the permission pivots. Laravel never runs a recorded
 * migration again, so those installs kept the old key next to the per-site unique key, and it
 * refuses the same role or permission on one model both account-wide and on a site. This drops it
 * wherever it survived; a fresh install never has it, so there this does nothing.
 *
 * The key goes only while the per-site unique key is present, so the table is never left without a
 * uniqueness rule. On MySQL and MariaDB the legacy key can be the only index behind the pivot
 * foreign key, and dropping it would then fail, so the foreign key gets its own index first.
 *
 * There is no ownership check: only Capell adds the capell_team_scope_key unique key, so a table that
 * has it is one Capell already changed. A check against the published create_permission_tables file
 * would stop the upgrade of a site that edited, reformatted or pruned that file.
 */
return new class extends Migration
{
    private const string SCOPE_COLUMN = 'capell_team_scope_key';

    public function up(): void
    {
        $tableNames = Config::get('permission.table_names');
        $morphKey = $this->columnName('model_morph_key', 'model_id');

        foreach ([
            ['model_has_roles', $this->columnName('role_pivot_key', 'role_id')],
            ['model_has_permissions', $this->columnName('permission_pivot_key', 'permission_id')],
        ] as [$key, $pivot]) {
            $table = is_array($tableNames) && is_string($tableNames[$key] ?? null) ? $tableNames[$key] : $key;

            if (! Schema::hasTable($table)
                || ! Schema::hasIndex($table, [$pivot, $morphKey, 'model_type'], 'primary')
                // A unique key on the nullable team column alone would let account-wide duplicates through.
                || ! Schema::hasIndex($table, [self::SCOPE_COLUMN, $pivot, $morphKey, 'model_type'], 'unique')
            ) {
                continue;
            }

            if (! $this->hasNonPrimaryIndexLeadingWith($table, $pivot)) {
                Schema::table($table, static function (Blueprint $blueprint) use ($table, $pivot): void {
                    $blueprint->index($pivot, $table . '_' . $pivot . '_foreign');
                });
            }

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropPrimary();
            });
        }
    }

    public function down(): void
    {
        // Forward-only: restoring the legacy key would refuse assignments Capell now makes.
    }

    private function columnName(string $key, string $default): string
    {
        $configured = Config::get('permission.column_names.' . $key);

        return is_string($configured) && $configured !== '' ? $configured : $default;
    }

    private function hasNonPrimaryIndexLeadingWith(string $table, string $column): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (! $index['primary'] && ($index['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }
};
