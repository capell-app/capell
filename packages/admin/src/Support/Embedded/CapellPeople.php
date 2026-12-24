<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Embedded;

use Capell\Admin\Enums\RolePreset;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\HostUserType;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Finds the application's accounts by the role they hold in Capell, for an embedded install. The application may have
 * any number of accounts, so only those with a role in Capell are ever read.
 */
final class CapellPeople
{
    /**
     * Accounts that hold one of these roles. With a site, a role on that site or on every site counts.
     *
     * @param  list<string>|null  $roles  role names such as "editor", null for any role; an unknown name matches nobody
     * @return Builder<Model>|null null when the application has no account model
     */
    public static function query(?array $roles = null, ?int $siteId = null): ?Builder
    {
        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return null;
        }

        $person = new $model;
        $holders = RoleAssignment::query()->whereIn('assignable_type', HostUserType::namesFor($person));

        if ($roles !== null) {
            $holders->whereIn('template', self::templates($roles));
        }

        if ($siteId !== null) {
            $holders->where(static fn (Builder $site): Builder => $site->whereNull('site_id')->orWhere('site_id', $siteId));
        }

        return $person->newQuery()
            ->whereKey($holders->distinct()->pluck('assignable_id')->all())
            ->orderBy($person->getQualifiedKeyName());
    }

    /**
     * @param  list<string>|null  $roles
     * @return Collection<int, Model>
     */
    public static function holding(?array $roles = null, ?int $siteId = null): Collection
    {
        return self::query($roles, $siteId)?->get() ?? new Collection;
    }

    /**
     * Accounts with the developer tools switched on and no role, such as after the only site they had one on was
     * deleted for good.
     *
     * @return Collection<int, Model>
     */
    public static function withDeveloperToolsOnly(): Collection
    {
        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return new Collection;
        }

        $person = new $model;

        if (! $person->getConnection()->getSchemaBuilder()->hasColumn($person->getTable(), DeveloperTools::COLUMN)) {
            return new Collection;
        }

        $people = $person->newQuery()->where(DeveloperTools::COLUMN, true)->orderBy($person->getQualifiedKeyName())->get();
        $holders = self::query()?->whereKey($people->modelKeys())->get()->modelKeys() ?? [];

        return $people->reject(static fn (Model $account): bool => in_array($account->getKey(), $holders, true))->values();
    }

    /** @return Collection<int, Model> Capell's owners */
    public static function owners(): Collection
    {
        return self::holding([RolePreset::Administrator->value])
            ->filter(static fn (Model $person): bool => resolve(UserAccess::class)->isGlobalAdministrator($person instanceof Authenticatable ? $person : null))
            ->values();
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    private static function templates(array $roles): array
    {
        return array_values(array_unique(array_map(
            static fn (RolePreset $role): string => $role->value,
            array_filter(array_map(RolePreset::forDeclaredName(...), $roles)),
        )));
    }
}
