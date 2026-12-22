<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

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

    /** Whether this person holds the sign-in role, for the whole account or on any site. */
    public static function heldAnywhereBy(Model $person): bool
    {
        return DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$person::class, $person->getMorphClass()])))
            ->where('model_id', $person->getKey())
            ->whereIn('role_id', Role::query()->whereIn('name', self::names())->pluck('id')->all())
            ->exists();
    }
}
