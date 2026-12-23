<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles held account-wide (no site) that stop applying on a site once the person
 * holds any role on that site. Capell scopes content permissions to the active
 * site on purpose, so a site role replaces the account-wide content roles there.
 * The sign-in role and super admin are exempt: both are global by design.
 */
final class AccountWideRoles
{
    /**
     * @return list<string> stored role names
     */
    public static function namesForUser(Model $user): array
    {
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = (string) config('permission.table_names.roles', 'roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');

        /** @var list<string> $names */
        $names = DB::table($pivot)
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_type', array_values(array_unique([$user::class, $user->getMorphClass()])))
            ->where($pivot . '.model_id', $user->getKey())
            ->whereNull($pivot . '.' . $team)
            ->pluck($roles . '.name')
            ->all();

        return self::contentRoles($names);
    }

    /**
     * The roles this person holds for the whole account. Roles held on a site are never among
     * them, whether or not roles are kept per site and whichever site is selected.
     *
     * @return list<int>
     */
    public static function idsForUser(Model $user): array
    {
        return array_values(self::rows($user)->pluck('role_id')->map(static fn (mixed $id): int => (int) $id)->unique()->all());
    }

    /**
     * Sets the roles this person holds for the whole account and leaves every role held on a site alone.
     *
     * @param  list<int>  $roleIds
     */
    public static function sync(Model $user, array $roleIds): void
    {
        DB::connection($user->getConnectionName())->transaction(function () use ($user, $roleIds): void {
            $held = self::idsForUser($user);

            self::rows($user)->whereIn('role_id', array_diff($held, $roleIds))->delete();

            foreach (array_diff(array_unique($roleIds), $held) as $roleId) {
                self::rows($user)->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->getKey()]);
            }
        });

        $user->unsetRelation('roles')->unsetRelation('permissions');
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Keys of the accounts of this model's type holding any of these roles
     * account-wide (no site), as a subquery selecting `model_id`. Read from the
     * pivot directly: Spatie's roles relation shows only the selected site's
     * roles when site roles are on.
     *
     * @param  list<string>  $roleNames
     */
    public static function holdersQuery(Model $model, array $roleNames): ?Builder
    {
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $roles = (string) config('permission.table_names.roles', 'roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $schema = Schema::connection($model->getConnectionName());

        if (! $schema->hasTable($pivot)) {
            return null;
        }

        $query = DB::connection($model->getConnectionName())->table($pivot)
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_type', array_values(array_unique([$model::class, $model->getMorphClass()])))
            ->whereIn($roles . '.name', $roleNames)
            ->select($pivot . '.model_id');

        return $schema->hasColumn($pivot, $team) ? $query->whereNull($pivot . '.' . $team) : $query;
    }

    /**
     * @param  array<int|string>  $roleIds
     * @return list<string> stored role names
     */
    public static function namesForRoleIds(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        /** @var list<string> $names */
        $names = Role::query()->whereKey($roleIds)->pluck('name')->all();

        return self::contentRoles($names);
    }

    /**
     * @param  list<string>  $roleNames
     */
    public static function notice(array $roleNames): ?string
    {
        if ($roleNames === []) {
            return null;
        }

        return (string) __('capell-admin::site_permissions.account_wide_notice', [
            'roles' => implode(', ', array_map(RoleLabel::label(...), $roleNames)),
        ]);
    }

    private static function rows(Model $user): Builder
    {
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $connection = $user->getConnectionName();

        return DB::connection($connection)->table($pivot)
            ->whereIn('model_type', array_values(array_unique([$user::class, $user->getMorphClass()])))
            ->where('model_id', $user->getKey())
            ->when(Schema::connection($connection)->hasColumn($pivot, $team), static fn (Builder $query): Builder => $query->whereNull($team));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function contentRoles(array $names): array
    {
        $exempt = [
            Utils::getPanelUserRoleName(),
            (string) config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin')),
        ];

        return array_values(array_diff(array_unique($names), $exempt));
    }
}
