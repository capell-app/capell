<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Permissions\CapellPermissionNames;
use Capell\Core\Models\PageRoleRestriction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Roles the application keeps for itself on the same accounts, such as one for its wholesale customers. They hold no
 * permission Capell or an extension asks for and no page type is kept for them, so a change to what somebody can do on
 * their sites leaves them alone.
 */
final class RolesOutsideCapell
{
    /**
     * @param  array<int, string>  $roles  role id => name
     * @return array<int, string> those of them that are the application's own
     */
    public static function among(array $roles): array
    {
        $ofCapell = [...array_map(static fn (RolePreset $role): string => $role->roleName(), RolePreset::cases()), UserListState::superAdminRoleName(), ...HiddenRoles::names()];
        $candidates = array_diff($roles, $ofCapell);

        if ($candidates === []) {
            return [];
        }

        $keptForPageTypes = self::keptForPageTypes(array_keys($candidates));
        $known = CapellPermissionNames::withExtensions();
        $outside = Role::query()->with('permissions')->whereKey(array_keys($candidates))->whereKeyNot($keptForPageTypes)->get()
            // A permission such as "page.*" can stand for one of Capell's, so it is read as a pattern.
            ->reject(static fn (Role $role): bool => $role->permissions->contains(
                static fn (Model $permission): bool => array_any($known, static fn (string $name): bool => Str::is((string) $permission->getAttribute('name'), $name, ignoreCase: true)),
            ))
            ->modelKeys();

        return array_intersect_key($candidates, array_flip($outside));
    }

    /**
     * A page type can be kept for a role, which then counts there without holding any permission.
     *
     * @param  list<int>  $roleIds
     * @return list<int> those of them that a page type is kept for
     */
    public static function keptForPageTypes(array $roleIds): array
    {
        return array_values(PageRoleRestriction::query()
            ->whereIn('role_id', $roleIds)
            ->pluck('role_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->all());
    }

    /** @return array<int, string> role id => name, held by this person for the whole account or on any site */
    public static function heldBy(Model $person): array
    {
        /** @var array<int, string> $held */
        $held = Role::query()
            ->whereIn('id', static fn (Builder $query): Builder => $query
                ->select('role_id')
                ->from((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
                ->whereIn('model_type', array_values(array_unique([$person::class, $person->getMorphClass()])))
                ->where('model_id', $person->getKey()))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return self::among($held);
    }
}
