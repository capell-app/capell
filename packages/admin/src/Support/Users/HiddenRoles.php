<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Roles kept out of sight in the admin. The panel-user role only lets someone into the
 * admin; it says nothing about what they do there, so it is never offered, listed or
 * shown, and a save that does not mention it keeps it on the people who hold it.
 */
final class HiddenRoles
{
    /** @return list<string> */
    public static function names(): array
    {
        return [Utils::getPanelUserRoleName()];
    }

    public static function isHidden(string $roleName): bool
    {
        return in_array($roleName, self::names(), true);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function exclude(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('name'), self::names());
    }

    /**
     * The hidden roles this person already holds, so a form that never showed them does not take them away.
     *
     * @return list<int|string>
     */
    public static function heldRoleIds(Model $user): array
    {
        if (! method_exists($user, 'roles')) {
            return [];
        }

        /** @var list<int|string> $ids */
        $ids = $user->roles()->whereIn('name', self::names())->pluck($user->roles()->getRelated()->getQualifiedKeyName())->all();

        return $ids;
    }
}
