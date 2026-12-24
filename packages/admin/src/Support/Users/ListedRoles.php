<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Core\Contracts\Permissions\ListsSiteRoles;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The roles the Users list shows, filters by and counts. Spatie's own relation reads only the
 * selected site's roles when roles are kept per site, so someone who holds a role on another
 * site looks as if they had none. This reads what is stored: every role for a super admin, and
 * for anyone else only the roles on the sites they work on.
 */
final class ListedRoles
{
    /**
     * Role names by person, read in one query for everyone on the page. Someone holding a role
     * on several sites has it once per site; it is named once.
     *
     * @param  iterable<Model>  $people
     * @return array<string, list<string>> person key => role names
     */
    public static function namesFor(iterable $people, ?Authenticatable $viewer): array
    {
        $names = [];
        $first = null;

        foreach ($people as $person) {
            $first ??= $person;
            $names[(string) $person->getKey()] = self::readsStoredRoles($person)
                ? []
                : self::shown(resolve(UserAccess::class)->roleNames($person instanceof Authenticatable ? $person : null));
        }

        if (! $first instanceof Model || ! self::readsStoredRoles($first)) {
            return $names;
        }

        $pivot = self::pivotTable();
        $roles = (string) config('permission.table_names.roles', 'roles');
        $rows = self::assignments($first, $viewer)
            ->join($roles, $roles . '.id', '=', $pivot . '.role_id')
            ->whereIn($pivot . '.model_id', array_keys($names))
            ->orderBy($roles . '.name')
            ->distinct()
            ->get([$pivot . '.model_id as person', $roles . '.name as role']);

        foreach ($rows as $row) {
            $names[(string) $row->person][] = (string) $row->role;
        }

        return array_map(self::shown(...), $names);
    }

    /**
     * Only the people holding this role, by the same rule as the names shown. The id comes from the
     * browser, so a hidden role matches nobody even when it is asked for by number.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereHolds(Builder $query, int|string $roleId, ?Authenticatable $viewer): Builder
    {
        $model = $query->getModel();

        if (! self::readsStoredRoles($model)) {
            $roles = (string) config('permission.table_names.roles', 'roles');

            return $query->whereHas('roles', fn (Builder $role): Builder => HiddenRoles::exclude($role)->where($roles . '.id', $roleId));
        }

        return $query->whereIn($model->getQualifiedKeyName(), self::assignments($model, $viewer)
            ->whereIn(self::pivotTable() . '.role_id', HiddenRoles::exclude(Role::query())->whereKey($roleId)->pluck('id'))
            ->select(self::pivotTable() . '.model_id'));
    }

    /**
     * The roles to choose from in the filter: those for every site, and those made for a site
     * the viewer works on.
     *
     * @return array<int|string, string> role id => name in words
     */
    public static function options(?Authenticatable $viewer): array
    {
        $role = new Role;
        $team = self::teamColumn();
        $siteIds = SiteAccess::forActor($viewer)->allowedSiteIds();
        $query = HiddenRoles::exclude(Role::query())->orderBy('name');

        if ($siteIds !== null && UserListState::tableHasColumn($role->getConnectionName(), $role->getTable(), $team)) {
            $query->where(fn (Builder $roles): Builder => $roles->whereNull($team)->orWhereIn($team, $siteIds));
        }

        return $query->pluck('name', 'id')->map(static fn (string $name): string => RoleLabel::label($name))->all();
    }

    private static function assignments(Model $person, ?Authenticatable $viewer): QueryBuilder
    {
        $pivot = self::pivotTable();
        $team = $pivot . '.' . self::teamColumn();
        $siteIds = SiteAccess::forActor($viewer)->allowedSiteIds();
        $query = DB::connection($person->getConnectionName())->table($pivot)
            ->whereIn($pivot . '.model_type', array_values(array_unique([$person::class, $person->getMorphClass()])));

        if ($siteIds === null) {
            return $query;
        }

        return $query->where(static function (QueryBuilder $rows) use ($team, $siteIds): void {
            $rows->whereIn($team, $siteIds);

            // Where every site shares its roles, one held for the whole account counts on the viewer's sites too.
            if (! resolve(PermissionRegistrar::class)->teams) {
                $rows->orWhereNull($team);
            }
        });
    }

    /** An embedded install, or an application with its own access rules, keeps roles somewhere else. */
    private static function readsStoredRoles(Model $person): bool
    {
        return ! InstallMode::isEmbedded()
            && method_exists($person, 'roles')
            && resolve(UserAccess::class) instanceof ListsSiteRoles
            && UserListState::tableHasColumn($person->getConnectionName(), self::pivotTable(), self::teamColumn());
    }

    /**
     * @param  array<string>  $names
     * @return list<string>
     */
    private static function shown(array $names): array
    {
        return array_values(array_unique(array_filter($names, static fn (string $name): bool => ! HiddenRoles::isHidden($name))));
    }

    private static function pivotTable(): string
    {
        return (string) config('permission.table_names.model_has_roles', 'model_has_roles');
    }

    private static function teamColumn(): string
    {
        return (string) config('permission.column_names.team_foreign_key', 'team_id');
    }
}
