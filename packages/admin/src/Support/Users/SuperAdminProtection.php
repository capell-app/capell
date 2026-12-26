<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Exceptions\ProtectedAccountException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the admin from locking itself out: nobody removes their own account
 * from the Users list, and the last super admin can be neither deleted nor
 * have the super admin role taken away. The super admin gate bypass skips the
 * user policy, so every path that deletes accounts or changes roles asks here.
 */
final class SuperAdminProtection
{
    /** Whether this is the signed-in person's own account: nobody changes what they can do themselves. */
    public static function isOwnAccount(?Authenticatable $actor, Model $user): bool
    {
        return $actor instanceof Model
            && $user->exists
            && $user->getTable() === $actor->getTable()
            && (string) $user->getKey() === (string) $actor->getKey();
    }

    /** How many people look after every site. An account in the bin is not one of them: it cannot sign in. */
    public static function superAdminCount(Model $model): int
    {
        return self::superAdminKeys($model)->count();
    }

    /**
     * Why deleting these accounts is refused, or null when it may go ahead.
     *
     * @param  iterable<Model>  $users
     */
    public static function deletionRefusal(?Authenticatable $actor, iterable $users): ?string
    {
        $users = Collection::make($users)->filter(fn (mixed $user): bool => $user instanceof Model);

        if ($actor instanceof Model && $users->contains(fn (Model $user): bool => self::sameAccount($user, $actor))) {
            return (string) __('capell-admin::users_list.protection.own_account');
        }

        $first = $users->first();

        if (! $first instanceof Model) {
            return null;
        }

        $superAdminKeys = self::superAdminKeys($first);
        $removing = $users->map(fn (Model $user): string => (string) $user->getKey())
            ->intersect($superAdminKeys);

        if ($removing->isNotEmpty() && $superAdminKeys->diff($removing)->isEmpty()) {
            return (string) __('capell-admin::users_list.protection.last_super_admin');
        }

        return null;
    }

    /**
     * Why giving this account only these account-wide roles is refused, or null
     * when it may go ahead.
     *
     * @param  array<int|string>  $roleIds
     */
    public static function roleChangeRefusal(Model $user, array $roleIds): ?string
    {
        $superAdminRoleId = UserListState::globalRoleId(UserListState::superAdminRoleName());

        // superAdminKeys() reads the account-wide role alone, whatever site is selected.
        if ($superAdminRoleId === null || in_array((string) $superAdminRoleId, array_map(strval(...), $roleIds), true)) {
            return null;
        }

        $superAdminKeys = self::superAdminKeys($user);

        if ($superAdminKeys->all() === [(string) $user->getKey()]) {
            return (string) __('capell-admin::users_list.protection.last_super_admin_role');
        }

        return null;
    }

    /**
     * Model-level backstop for any delete an admin starts, whichever screen or
     * action it came from. Console commands and queued jobs run without a
     * signed-in actor and are left to the operator.
     */
    public static function guardDeleting(Model $user): void
    {
        if (! auth()->user() instanceof Authenticatable) {
            return;
        }

        $refusal = self::deletionRefusal(null, [$user]);

        throw_if($refusal !== null, ProtectedAccountException::class, $refusal);
    }

    /**
     * Why renaming the account-wide Super admin role, or moving it to another
     * guard, is refused: either would take super admin away from everyone at once.
     */
    public static function roleRenameRefusal(Model $role, mixed $name, mixed $guardName): ?string
    {
        if (! self::isSuperAdminRole($role)) {
            return null;
        }

        $renamed = $name !== null && (string) $name !== (string) $role->getOriginal('name');
        $moved = $guardName !== null && (string) $guardName !== (string) $role->getOriginal('guard_name');

        return $renamed || $moved
            ? (string) __('capell-admin::users_list.protection.super_admin_role_rename')
            : null;
    }

    /** Model-level backstop for a signed-in rename of the Super admin role. */
    public static function guardRoleUpdating(Model $role): void
    {
        if (! auth()->user() instanceof Authenticatable) {
            return;
        }

        $refusal = self::roleRenameRefusal($role, $role->getAttribute('name'), $role->getAttribute('guard_name'));

        throw_if($refusal !== null, ProtectedAccountException::class, $refusal);
    }

    private static function isSuperAdminRole(Model $role): bool
    {
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return $role->exists
            && $role->getOriginal('name') === UserListState::superAdminRoleName()
            && $role->getOriginal($team) === null;
    }

    /** @return Collection<int, string> */
    private static function superAdminKeys(Model $model): Collection
    {
        $holders = AccountWideRoles::holdersQuery($model, [UserListState::superAdminRoleName()]);

        if (! $holders instanceof Builder) {
            return new Collection;
        }

        // Count the role the way core's hasGlobalRole() reads it: web guard, no site.
        $roles = (string) config('permission.table_names.roles', 'roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $holders->where($roles . '.guard_name', 'web')
            ->when(Schema::connection($model->getConnectionName())->hasColumn($roles, $team), fn (Builder $query): Builder => $query->whereNull($roles . '.' . $team));

        // The model query drops soft-deleted accounts: they cannot sign in.
        return $model->newQuery()
            ->whereIn($model->getQualifiedKeyName(), $holders)
            ->pluck($model->getKeyName())
            ->map(fn (mixed $key): string => (string) $key)
            ->values();
    }

    private static function sameAccount(Model $user, Model $actor): bool
    {
        return $user::class === $actor::class && (string) $user->getKey() === (string) $actor->getKey();
    }
}
