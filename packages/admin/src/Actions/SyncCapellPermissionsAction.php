<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Filament\Facades\Filament;
use Filament\Widgets\WidgetConfiguration;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

class SyncCapellPermissionsAction
{
    use AsFake;
    use AsObject;

    public function handle(PermissionSyncMode $mode = PermissionSyncMode::Install): void
    {
        // An embedded install answers Capell permissions from role templates and never writes the host's roles or permissions.
        if (InstallMode::isEmbedded()) {
            return;
        }

        $declared = ResolveDeclaredPermissionsAction::run();
        $declaredKeys = array_values(array_unique(array_merge(...array_map(
            static fn (PermissionSetData $set): array => $set->keys(),
            array_values($declared),
        ))));

        AssignPermissionsToRole::run(
            // The Roles screen is named here because `capell:install` syncs in the process that installs the admin
            // package: its panel registered before the package counted as installed, so Filament::getResources()
            // holds none of Capell's resources yet, and without this the super admin could not open Roles.
            resources: array_merge(
                ResourceEnum::cases(),
                [RoleResource::class],
                CapellAdmin::getAdminSurfaceRegistry()->resources(),
                Filament::getResources(),
            ),
            pages: array_merge(PageEnum::cases(), CapellAdmin::getAdminSurfaceRegistry()->pages()),
            widgets: array_merge(FilamentWidgetEnum::cases(), array_map(
                static fn (string|WidgetConfiguration $widget): string => $widget instanceof WidgetConfiguration ? $widget->widget : $widget,
                array_values(Filament::getWidgets()),
            )),
            permissions: array_values(CapellCore::getPackages(withoutCore: false)
                ->filter(fn (PackageData $package): bool => CapellCore::isPackageEnabled($package->name))
                ->flatMap(fn (PackageData $package): array => $package->manifest->permissions ?? $package->permissions)
                ->merge($declaredKeys)
                ->unique()
                ->values()
                ->all()),
        );

        AssignPermissionsToRole::run(
            pages: Filament::getPages(),
        );

        EnsureCapellPermissionsAction::run();

        // An extension install creates records and the super admin grant above, and leaves every other role as it is.
        if ($mode === PermissionSyncMode::Extension) {
            resolve(PermissionRegistrar::class)->forgetCachedPermissions();

            return;
        }

        if ($mode === PermissionSyncMode::Install) {
            SeedDefaultRolesAction::run();
        }

        if ($mode === PermissionSyncMode::Upgrade) {
            GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Upgrade);
            SeedRolePresetRolesAction::run(syncExisting: false);
        }

        GrantDeclaredPermissionRolesAction::run($declared);

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
