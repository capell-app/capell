<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;

/** The permissions that mean something in Capell, as opposed to those of the application it is installed in. */
final class CapellPermissionNames
{
    /** @return list<string> what Capell itself asks for, without its extensions */
    public static function own(): array
    {
        $templates = resolve(AdminRoleTemplatePermissions::class);

        return array_values(array_unique([
            ...CapellPermission::names(),
            ...resolve(AssignPermissionsToRole::class)->names([...ResourceEnum::cases(), RoleResource::class], PageEnum::cases(), FilamentWidgetEnum::cases()),
            ...array_merge(...array_map(static fn (RolePreset $role): array => $templates->ownPermissionsFor($role->template()), RolePreset::cases())),
            ...self::listedBy(static fn (PackageData $package): bool => $package->isCore()),
        ]));
    }

    /** @return list<string> the same with every extension on the site, switched off or not */
    public static function withExtensions(): array
    {
        $surfaces = CapellAdmin::getAdminSurfaceRegistry();
        $declared = [];

        foreach (ResolveDeclaredPermissionsAction::run(includeDisabled: true) as $set) {
            array_push($declared, ...$set->keys());
        }

        return array_values(array_unique([
            ...self::own(),
            ...self::listedBy(static fn (): bool => true),
            ...$declared,
            ...resolve(AssignPermissionsToRole::class)->names($surfaces->resources(), $surfaces->pages(), []),
        ]));
    }

    /**
     * @param  callable(PackageData): bool  $which
     * @return list<string>
     */
    private static function listedBy(callable $which): array
    {
        return array_values(CapellCore::getPackages(withoutCore: false)
            ->filter($which)
            ->flatMap(static fn (PackageData $package): array => $package->manifest->permissions ?? $package->permissions)
            ->filter(static fn (mixed $name): bool => is_string($name))
            ->all());
    }
}
