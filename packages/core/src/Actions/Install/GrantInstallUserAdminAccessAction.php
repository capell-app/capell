<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Events\InstallUserCreated;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;
use Throwable;

final class GrantInstallUserAdminAccessAction
{
    use AsFake;
    use AsObject;

    public function handle(Authenticatable $user, ProgressReporter $reporter): void
    {
        if (InstallMode::isEmbedded()) {
            $this->grantAdministratorRole($user, $reporter);

            return;
        }

        if (! Schema::hasTable((string) config('permission.table_names.roles', 'roles')) || ! Schema::hasTable((string) config('permission.table_names.model_has_roles', 'model_has_roles'))) {
            return;
        }

        $roleName = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));
        $superAdminRoleName = is_string($roleName) && $roleName !== '' ? $roleName : 'super_admin';

        try {
            $role = PermissionTeamContext::run(null, fn (): \Spatie\Permission\Contracts\Role => Role::findOrCreate($superAdminRoleName, 'web'));

            $access = resolve(UserAccess::class);

            // The first person on a fresh install is the super admin, so they start with the developer tools on.
            $this->showDeveloperTools($user);

            if ($access->managesRoles($user)) {
                $access->assignGlobally($user, $role);
                // The admin may ask for a role of its own guard before it lets them in, which Core knows nothing about.
                Event::dispatch(new InstallUserCreated($user, $superAdminRoleName));
                $reporter->report('✓ Granted admin access to install user.');

                return;
            }

            if (! $role instanceof Role) {
                return;
            }

            $this->assignRoleDirectly($user, $role);
            $reporter->report('✓ Granted admin access to install user.');
        } catch (Throwable) {
            $reporter->report('→ Admin role could not be assigned automatically; assign panel access manually.');
        }
    }

    /**
     * An embedded install has no super admin role. The install user becomes Capell's owner there: Administrator
     * on every site, in Capell's own table, with the developer tools.
     */
    private function grantAdministratorRole(Authenticatable $user, ProgressReporter $reporter): void
    {
        try {
            resolve(UserAccess::class)->assignGlobally($user, RoleTemplate::Administrator->value);
            $this->showDeveloperTools($user);
            $reporter->report('✓ Gave the install user the Administrator role on every site.');
        } catch (Throwable) {
            $reporter->report('→ The Administrator role could not be given automatically; give it to the install user by hand.');
        }
    }

    private function showDeveloperTools(Authenticatable $user): void
    {
        if (! $user instanceof Model || ! Schema::hasColumn($user->getTable(), DeveloperTools::COLUMN)) {
            return;
        }

        // The account is the application's: only Capell's own column changes on it.
        $user::withoutTimestamps(static fn (): bool => $user->forceFill([DeveloperTools::COLUMN => true])->saveQuietly());
    }

    private function assignRoleDirectly(Authenticatable $user, Role $role): void
    {
        // Use the morph alias (e.g. "User"), not the FQCN. Spatie matches role
        // assignments against $user->getMorphClass() at runtime, so storing the
        // class name here produces rows that never match and silently denies admin
        // access on installs that register a User morph alias. Fall back to the
        // class name if no alias is mapped (getMorphClass() throws when the morph
        // map is required and the model is unmapped).
        $modelType = $this->resolveModelType($user);

        $attributes = [
            'role_id' => $role->getKey(),
            'model_type' => $modelType,
            'model_id' => $user->getAuthIdentifier(),
        ];

        $query = DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->where('role_id', $attributes['role_id'])
            ->where('model_type', $attributes['model_type'])
            ->where('model_id', $attributes['model_id']);

        if (Schema::hasColumn((string) config('permission.table_names.model_has_roles', 'model_has_roles'), 'team_id')) {
            $attributes['team_id'] = null;
            $query->whereNull('team_id');
        }

        if ($query->exists()) {
            return;
        }

        DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))->insert($attributes);
    }

    private function resolveModelType(Authenticatable $user): string
    {
        if (! $user instanceof Model) {
            return $user::class;
        }

        try {
            return $user->getMorphClass();
        } catch (Throwable) {
            return $user::class;
        }
    }
}
