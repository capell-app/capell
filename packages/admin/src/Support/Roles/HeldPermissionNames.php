<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Roles;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * The names of the permissions a role holds, read from its loaded permissions once. The role screen asks for
 * every tick box of every list, and each answer used to walk through all of the role's permissions again.
 */
final class HeldPermissionNames
{
    /** @var WeakMap<object, array<string, true>>|null Gone with the loaded permissions they were read from. */
    private static ?WeakMap $names = null;

    /** @return array<string, true> */
    public static function of(Model $role): array
    {
        $permissions = $role->getRelationValue('permissions');

        if (! $permissions instanceof Collection) {
            return [];
        }

        self::$names ??= new WeakMap;

        return self::$names[$permissions] ??= self::read($permissions, $role->getAttribute('guard_name'));
    }

    /**
     * @param  Collection<int, mixed>  $permissions
     * @return array<string, true>
     */
    private static function read(Collection $permissions, mixed $guard): array
    {
        $names = [];

        foreach ($permissions as $permission) {
            $name = $permission instanceof Model ? $permission->getAttribute('name') : null;

            // A role answers only for the permissions of its own guard.
            if (is_string($name) && $permission->getAttribute('guard_name') === $guard) {
                $names[$name] = true;
            }
        }

        return $names;
    }
}
