<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * The migration before this one lets every role that could update pages also publish them, so nobody loses
 * a right they had. A default Author role that was new on the site never had it: 2026_11_13_000002 marked
 * that role, and this takes the publish permission out again. No other role is changed.
 */
return new class extends Migration
{
    /** Set by 2026_11_13_000002. */
    private const string NEW_AUTHOR_MARK = '2000-01-01 00:00:00';

    public function up(): void
    {
        $tables = (array) config('permission.table_names', []);
        $roles = (string) ($tables['roles'] ?? 'roles');
        $permissions = (string) ($tables['permissions'] ?? 'permissions');
        $pivot = (string) ($tables['role_has_permissions'] ?? 'role_has_permissions');

        if (InstallMode::isEmbedded() || ! app()->bound('filament-shield') || ! Schema::hasTable($roles) || ! Schema::hasColumn($roles, 'updated_at')) {
            return;
        }

        $guard = (string) config('auth.defaults.guard', 'web');
        $marked = DB::table($roles)
            ->where('name', RolePreset::Author->roleName())
            ->where('guard_name', $guard)
            ->where('updated_at', self::NEW_AUTHOR_MARK)
            ->pluck('id')
            ->all();

        if ($marked === []) {
            return;
        }

        DB::transaction(function () use ($roles, $permissions, $pivot, $guard, $marked): void {
            $roleKey = (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';
            $permissionKey = (string) config('permission.column_names.permission_pivot_key', 'permission_id') ?: 'permission_id';
            $publish = DB::table($permissions)->where('name', CapellPermission::PublishPage->name())->where('guard_name', $guard)->pluck('id')->all();

            DB::table($pivot)->whereIn($roleKey, $marked)->whereIn($permissionKey, $publish)->delete();
            DB::table($roles)->whereIn('id', $marked)->update(['updated_at' => DB::raw('created_at')]);
        });

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The role never had the permission.
    }
};
