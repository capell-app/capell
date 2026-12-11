<?php

declare(strict_types=1);

use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Every site now has three default roles: Author, Editor and Administrator, and developer
 * tools are a switch on the person's account rather than a role.
 *
 * This moves a standalone install's Spatie roles. It never runs in an embedded install,
 * where those tables belong to the host (InstallMode::HOST_PERMISSION_MIGRATIONS). The role
 * named by the install's capell.roles.admin (default admin) becomes the configured
 * administrator role, merged with what it held if both exist; editor stays editor; and each
 * person holding the configured developer role gets the switch. The developer role itself
 * stays as a custom role with everything it held, so nobody loses a permission. Custom roles
 * are left alone. down() renames the administrator role back.
 */
return new class extends Migration
{
    private const string SWITCH_COLUMN = 'show_developer_tools';

    public function up(): void
    {
        if (InstallMode::isEmbedded()) {
            return;
        }

        DB::transaction(function (): void {
            $this->switchOnForStandaloneDevelopers();
            $this->renameStandaloneRole($this->configuredName('admin', 'admin'), $this->configuredName('administrator', 'administrator'));
        });

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (InstallMode::isEmbedded()) {
            return;
        }

        DB::transaction(fn () => $this->renameStandaloneRole($this->configuredName('administrator', 'administrator'), $this->configuredName('admin', 'admin')));

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The role name an install configured for a `capell.roles` key. A published config/capell.php from
     * before this change still names `admin` and `developer`, with any CAPELL_ADMIN_ROLE or
     * CAPELL_DEVELOPER_ROLE value it reads.
     */
    private function configuredName(string $key, string $default): string
    {
        $configured = config('capell.roles.' . $key);

        return is_string($configured) && $configured !== '' ? $configured : $default;
    }

    private function switchOnForStandaloneDevelopers(): void
    {
        [$roles, $modelHasRoles, $roleKey] = $this->roleTables();

        if ($roles === null) {
            return;
        }

        $developerIds = DB::table($roles)->where('name', $this->configuredName('developer', 'developer'))->pluck('id');

        $holders = DB::table($modelHasRoles)->whereIn($roleKey, $developerIds)->get(['model_type', 'model_id']);

        foreach ($holders->groupBy('model_type') as $modelType => $rows) {
            $this->switchOnDeveloperTools((string) $modelType, $rows->pluck('model_id')->all());
        }
    }

    private function renameStandaloneRole(string $from, string $to): void
    {
        [$roles, $modelHasRoles, $roleKey] = $this->roleTables();

        if ($roles === null || $from === $to) {
            return;
        }

        foreach (DB::table($roles)->where('name', $from)->get() as $old) {
            $existing = DB::table($roles)
                ->where('name', $to)
                ->where('guard_name', $old->guard_name)
                ->when($this->teamColumn($roles) !== null, function ($query) use ($old, $roles) {
                    $column = (string) $this->teamColumn($roles);

                    return $old->{$column} === null ? $query->whereNull($column) : $query->where($column, $old->{$column});
                })
                ->first();

            if ($existing === null) {
                DB::table($roles)->where('id', $old->id)->update(['name' => $to]);

                continue;
            }

            // Both exist: move everyone holding the old role, and what it held, onto the new one, then drop the old one.
            // Copy only the key columns: an install may add a generated column to this table.
            $team = $this->teamColumn($modelHasRoles);

            foreach (DB::table($modelHasRoles)->where($roleKey, $old->id)->get() as $assignment) {
                $row = [$roleKey => $existing->id, 'model_type' => $assignment->model_type, 'model_id' => $assignment->model_id];

                if ($team !== null) {
                    $row[$team] = $assignment->{$team};
                }

                DB::table($modelHasRoles)->insertOrIgnore($row);
            }

            // Nobody loses a permission: the new role also takes what the old one held.
            $roleHasPermissions = (string) config('permission.table_names.role_has_permissions', 'role_has_permissions');
            $permissionKey = (string) config('permission.column_names.permission_pivot_key', 'permission_id') ?: 'permission_id';

            if (Schema::hasTable($roleHasPermissions)) {
                foreach (DB::table($roleHasPermissions)->where($roleKey, $old->id)->pluck($permissionKey) as $permissionId) {
                    DB::table($roleHasPermissions)->insertOrIgnore([$roleKey => $existing->id, $permissionKey => $permissionId]);
                }
            }

            DB::table($modelHasRoles)->where($roleKey, $old->id)->delete();
            $this->deleteRole($roles, (int) $old->id);
        }
    }

    /** @param  array<mixed>  $ids */
    private function switchOnDeveloperTools(string $modelType, array $ids): void
    {
        $class = Relation::getMorphedModel($modelType) ?? $modelType;

        if ($ids === [] || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return;
        }

        $model = new $class;
        $table = $model->getTable();

        if (! Schema::hasColumn($table, self::SWITCH_COLUMN)) {
            return;
        }

        DB::connection($model->getConnectionName())
            ->table($table)
            ->whereIn($model->getKeyName(), $ids)
            ->update([self::SWITCH_COLUMN => true]);
    }

    /** @return array{0: ?string, 1: string, 2: string} */
    private function roleTables(): array
    {
        $roles = (string) config('permission.table_names.roles', 'roles');
        $modelHasRoles = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $roleKey = (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';

        if (! Schema::hasTable($roles) || ! Schema::hasTable($modelHasRoles)) {
            return [null, $modelHasRoles, $roleKey];
        }

        return [$roles, $modelHasRoles, $roleKey];
    }

    private function deleteRole(string $roles, int $id): void
    {
        $roleHasPermissions = (string) config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $roleKey = (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';

        if (Schema::hasTable($roleHasPermissions)) {
            DB::table($roleHasPermissions)->where($roleKey, $id)->delete();
        }

        DB::table($roles)->where('id', $id)->delete();
    }

    private function teamColumn(string $table): ?string
    {
        $column = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return $column !== '' && Schema::hasColumn($table, $column) ? $column : null;
    }
};
