<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Exceptions\ProtectedAccountException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Keeps the admin from locking itself out: nobody removes their own account
 * from the Users list, and the last super admin can be neither deleted nor
 * have the super admin role taken away. The super admin gate bypass skips the
 * user policy, so every path that deletes accounts or changes roles asks here.
 */
final class SuperAdminProtection
{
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

        if ($superAdminRoleId === null || in_array((string) $superAdminRoleId, array_map(strval(...), $roleIds), true)) {
            return null;
        }

        // With site roles on, the roles relation holds only the selected site's roles,
        // so a sync from there never touches the account-wide super admin role.
        if (! method_exists($user, 'roles') || ! $user->roles()->whereKey($superAdminRoleId)->exists()) {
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

    /** @return Collection<int, string> */
    private static function superAdminKeys(Model $model): Collection
    {
        $holders = AccountWideRoles::holdersQuery($model, [UserListState::superAdminRoleName()]);

        if (! $holders instanceof Builder) {
            return new Collection;
        }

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
