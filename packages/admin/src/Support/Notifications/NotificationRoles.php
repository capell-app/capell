<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Roles as notifications see them. A message is sent from the queue, where no site is selected, so a role counts
 * whichever site it is held on. A role is known by its id, so renaming it keeps its settings; an embedded install has
 * no role records and uses the names of the role templates.
 */
final class NotificationRoles
{
    /** @return array<string, string> role key => name in words */
    public static function all(): array
    {
        if (InstallMode::isEmbedded()) {
            return collect(RolePreset::cases())->mapWithKeys(static fn (RolePreset $role): array => [$role->value => $role->label()])->all();
        }

        return HiddenRoles::exclude(Role::query())
            ->orderBy('name')
            ->get()
            ->mapWithKeys(static fn (Role $role): array => [(string) $role->getKey() => RoleLabel::label($role->name)])
            ->all();
    }

    /** @return list<string> the keys of every role this person holds, on any site */
    public static function heldBy(Model $person): array
    {
        if (InstallMode::isEmbedded()) {
            return array_values(RoleAssignment::query()
                ->whereIn('assignable_type', HostUserType::namesFor($person))
                ->where('assignable_id', (string) $person->getKey())
                // Read the raw values: an unknown value left in the table is no role, not a failure.
                ->toBase()
                ->distinct()
                ->pluck('template')
                ->map(static fn (mixed $template): string => (string) $template)
                ->all());
        }

        if (! method_exists($person, 'roles')) {
            return [];
        }

        return array_values(self::assignments($person)
            ->where('model_id', $person->getKey())
            ->distinct()
            ->pluck('role_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $roleKeys
     * @return Collection<int, Model> everybody who holds one of these roles, on any site
     */
    public static function holders(array $roleKeys): Collection
    {
        $model = config('auth.providers.users.model');

        if ($roleKeys === [] || ! is_string($model) || ! is_a($model, Model::class, true)) {
            return new Collection;
        }

        $person = new $model;

        $ids = match (true) {
            InstallMode::isEmbedded() => RoleAssignment::query()
                ->whereIn('assignable_type', HostUserType::namesFor($person))
                ->whereIn('template', $roleKeys)
                ->distinct()
                ->pluck('assignable_id'),
            method_exists($person, 'roles') => self::assignments($person)->whereIn('role_id', $roleKeys)->distinct()->pluck('model_id'),
            default => collect(),
        };

        return $person->newQuery()->whereKey($ids->all())->orderBy($person->getQualifiedKeyName())->get();
    }

    /** Whether the role gives this permission. The super admin role gives them all. */
    public static function gives(string $roleKey, string $permission): bool
    {
        if (InstallMode::isEmbedded()) {
            $preset = RolePreset::tryFrom($roleKey);

            return $preset instanceof RolePreset && in_array($permission, resolve(RoleTemplatePermissions::class)->permissionsFor($preset->template()), true);
        }

        if (self::isSuperAdmin($roleKey)) {
            return true;
        }

        return Role::query()->whereKey($roleKey)->whereHas('permissions', static fn ($query) => $query->where('name', $permission))->exists();
    }

    public static function isSuperAdmin(string $roleKey): bool
    {
        $name = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));

        return ! InstallMode::isEmbedded() && Role::query()->whereKey($roleKey)->where('name', $name)->exists();
    }

    /** Whether this person has the permission on any site they work on. */
    public static function mayAnywhere(Model $person, string $permission): bool
    {
        if (! $person instanceof Authenticatable) {
            return false;
        }

        $access = resolve(UserAccess::class);

        if ($access->isGlobalAdministrator($person)) {
            return true;
        }

        return array_any(
            [null, ...$access->assignedSiteIds($person, acrossAllSites: true)->all()],
            static fn (?int $siteId): bool => PermissionTeamContext::run($siteId, static fn (): bool => CapellAbility::allowsFor($person, $permission), $person),
        );
    }

    private static function assignments(Model $person): QueryBuilder
    {
        return DB::connection($person->getConnectionName())
            ->table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$person::class, $person->getMorphClass()])));
    }
}
