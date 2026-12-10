<?php

declare(strict_types=1);

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Restoring a deleted page happens on the Recently deleted page, which has its own
 * view permission. The Client editor and admin roles could restore pages but were
 * never given that page, so they had no way to reach it. Every role that can
 * restore pages when this runs is given it. It runs once, so a role an
 * administrator later takes it from stays without it.
 */
return new class extends Migration
{
    use ResolvesShieldPermission;

    public function up(): void
    {
        // Permission names come from the Filament Shield configuration; without
        // Shield there are no admin roles to carry over.
        if (! app()->bound('filament-shield')) {
            return;
        }

        $tables = (array) config('permission.table_names', []);

        if (! Schema::hasTable((string) ($tables['permissions'] ?? 'permissions')) || ! Schema::hasTable((string) ($tables['role_has_permissions'] ?? 'role_has_permissions'))) {
            return;
        }

        $restoreName = ResourceEnum::Page->permission('restore');
        $viewName = self::permission('view', 'RecentlyDeletedPage');

        foreach (Permission::query()->where('name', $restoreName)->get() as $restore) {
            $view = Permission::findOrCreate($viewName, $restore->guard_name);

            foreach ($restore->roles()->get() as $role) {
                if ($role instanceof Role && ! $role->hasPermissionTo($view)) {
                    $role->givePermissionTo($view);
                }
            }
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Removing the grants would take the Recently deleted page away from roles that had it.
    }
};
