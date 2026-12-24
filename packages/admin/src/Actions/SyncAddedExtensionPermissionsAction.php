<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Enums\Install\InstallMode;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permission sync after an extension install. It creates the permission records of every enabled extension for the
 * super admin, then gives Author, Editor and Administrator what the added extensions declare for them, once.
 *
 * @method static array<string, list<string>> run(AddedExtensionsData $added)
 */
final class SyncAddedExtensionPermissionsAction
{
    use AsFake;
    use AsObject;

    /** @return array<string, list<string>> added package name => default roles that gained a permission of it */
    public function handle(AddedExtensionsData $added): array
    {
        if (InstallMode::isEmbedded()) {
            return [];
        }

        SyncCapellPermissionsAction::run(PermissionSyncMode::Extension);

        $declared = ResolveRoleDefaultPermissionsAction::run(ResolveDeclaredPermissionsAction::run());
        $access = GrantDeclaredPermissionRolesAction::run($declared, added: $added);
        $administratorGained = GrantAdministratorPackageDefaultsAction::run($declared, added: $added);

        foreach ($declared as $package => $set) {
            if ($added->has($package) && array_intersect($set->keys(), $administratorGained) !== []) {
                $access[$package][] = RolePreset::Administrator->value;
            }
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();

        return array_map(
            static fn (array $roles): array => array_values(array_intersect(array_column(RolePreset::cases(), 'value'), $roles)),
            $access,
        );
    }
}
