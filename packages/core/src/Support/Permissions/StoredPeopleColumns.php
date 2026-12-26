<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Data\Install\TableCollisionData;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use ReflectionClass;

/**
 * Where a row can say whom it is about: a "…_type" column with the "…_id" beside it.
 *
 * Capell's own tables are found from what Core's migrations and each installed extension declare, so a new table is
 * covered as soon as it is declared. The application's tables are kept apart: Capell names them and never writes to them.
 */
final class StoredPeopleColumns
{
    private const array KEYS = ['_id', '_uuid', '_key'];

    /** @return list<array{connection: Connection, table: string, type: string, key: string}> in Capell's own tables */
    public static function ofCapell(): array
    {
        $columns = [];

        foreach (self::capellTables() as [$connection, $table]) {
            foreach (self::in($connection, $table) as $type => $key) {
                $columns[] = ['connection' => $connection, 'table' => $table, 'type' => $type, 'key' => $key];
            }
        }

        return $columns;
    }

    /** @return array<string, int> "table.column" => rows of Capell's own that an upgrade still has to change */
    public static function leftUnderEarlierName(): array
    {
        if (HostUserType::nameInUse() === null) {
            return [];
        }

        $left = [];

        foreach (self::ofCapell() as ['connection' => $connection, 'table' => $table, 'type' => $column]) {
            $left[$table . '.' . $column] = HostUserType::whereEarlierName($connection->table($table), $column)->count();
        }

        return array_filter($left);
    }

    /** @return array<string, list<string>> table => type columns, in tables that belong to the application */
    public static function ofTheApplication(): array
    {
        $activity = config('activitylog.table_name');
        $taggables = config('tags.taggable.table_name');

        return [
            (string) config('permission.table_names.model_has_roles', 'model_has_roles') => ['model_type'],
            (string) config('permission.table_names.model_has_permissions', 'model_has_permissions') => ['model_type'],
            'notifications' => ['notifiable_type'],
            'personal_access_tokens' => ['tokenable_type'],
            TableName::external('media') => ['model_type'],
            is_string($activity) && $activity !== '' ? $activity : 'activity_log' => ['causer_type', 'subject_type'],
            is_string($taggables) && $taggables !== '' ? $taggables : 'taggables' => ['taggable_type'],
        ];
    }

    /** @return list<array{Connection, string}> */
    public static function capellTables(): array
    {
        $packages = CapellCore::getInstalledPackages();
        $default = DB::connection();
        $applications = array_keys(self::ofTheApplication());
        $people = config('auth.providers.users.model');

        if (is_string($people) && is_a($people, Model::class, true)) {
            $applications[] = new $people()->getTable();
        }

        $found = [];

        $planned = FindTableCollisionsAction::make()->planned(['capell-app/admin', 'capell-app/marketplace', ...array_values($packages->pluck('name')->all())]);

        foreach ($planned as $table) {
            if ($table instanceof TableCollisionData && ! self::isExternal($table->name)) {
                $found[] = [$default, $table->table];
            }
        }

        foreach ($packages as $package) {
            foreach (array_filter((array) ($package->manifest?->database['requiredTables'] ?? []), is_string(...)) as $name) {
                if (! self::isExternal($name)) {
                    $found[] = [$default, TableName::resolve($name)];
                }
            }

            // A table can be given another name in the package's own settings, which its model knows.
            foreach (self::models($package) as $model) {
                if (! self::isExternal(TableName::base($model->getTable()))) {
                    $found[] = [$model->getConnection(), $model->getTable()];
                }
            }
        }

        $tables = [];

        foreach ($found as [$connection, $table]) {
            if (! in_array($table, $applications, true) && $connection->getSchemaBuilder()->hasTable($table)) {
                $tables[$connection->getName() . '.' . $table] = [$connection, $table];
            }
        }

        return array_values($tables);
    }

    /** @return array<string, string> type column => key column */
    public static function in(Connection $connection, string $table): array
    {
        $columns = [];

        foreach ($connection->getSchemaBuilder()->getColumns($table) as $column) {
            $columns[$column['name']] = $column['type_name'];
        }

        $pairs = [];

        foreach ($columns as $name => $kind) {
            if (! str_ends_with($name, '_type')) {
                continue;
            }

            if (preg_match('/char|text/i', $kind) !== 1) {
                continue;
            }

            foreach (self::KEYS as $ending) {
                $key = substr($name, 0, -strlen('_type')) . $ending;

                if (array_key_exists($key, $columns)) {
                    $pairs[$name] = $key;

                    break;
                }
            }
        }

        return $pairs;
    }

    /** Tables another library makes, which the application may use for itself. */
    private static function isExternal(string $name): bool
    {
        return array_key_exists($name, (array) config('capell.database.external_tables', []))
            || in_array($name, ['settings', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'activity_log', 'taggables'], true);
    }

    /** @return list<Model> */
    private static function models(PackageData $package): array
    {
        $namespace = $package->manifest?->resolvedNamespace();

        if ($package->path === null || $namespace === null) {
            return [];
        }

        $models = [];

        foreach (glob($package->path . '/src/Models/*.php') ?: [] as $file) {
            $class = trim($namespace, '\\') . '\\Models\\' . basename($file, '.php');

            if (is_a($class, Model::class, true) && new ReflectionClass($class)->isInstantiable()) {
                $models[] = new $class;
            }
        }

        return $models;
    }
}
