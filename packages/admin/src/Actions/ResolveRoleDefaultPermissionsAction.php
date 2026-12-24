<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Support\Permissions\AdminRoleTemplatePermissions;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * What each enabled package may give the default roles: everything it declares, except a permission Capell itself owns.
 * Capell decides who holds its own permissions. Capell's own packages, such as Layout Builder, may name them.
 *
 * @method static array<string, PermissionSetData> run(array<string, PermissionSetData> $declared, bool $logRefused = true)
 */
final class ResolveRoleDefaultPermissionsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     * @param  bool  $logRefused  false where this is asked on every request and would fill the log
     * @return array<string, PermissionSetData>
     */
    public function handle(array $declared, bool $logRefused = true): array
    {
        $owned = null;

        foreach ($declared as $package => $set) {
            if (TrustedCorePackages::isFoundationVendorPackage($package)) {
                continue;
            }

            $owned ??= $this->ownedByCapell();
            $refused = array_filter(
                $set->permissions,
                static fn (PermissionData $permission): bool => array_any($owned, static fn (string $name): bool => Str::is($permission->key, $name, ignoreCase: true)),
            );
            $named = array_filter($refused, static fn (PermissionData $permission): bool => $permission->defaultRoles !== []);

            if ($logRefused && $named !== []) {
                Log::warning('Capell decides who holds its own permissions, so an extension did not give them to a role.', [
                    'package' => $package,
                    'permissions' => array_values(array_map(static fn (PermissionData $permission): string => $permission->key, $named)),
                ]);
            }

            $declared[$package] = new PermissionSetData(array_values(array_diff_key($set->permissions, $refused)));
        }

        return $declared;
    }

    /** @return list<string> */
    private function ownedByCapell(): array
    {
        $templates = resolve(AdminRoleTemplatePermissions::class);

        return array_values(array_unique([
            ...CapellPermission::names(),
            ...resolve(AssignPermissionsToRole::class)->names([...ResourceEnum::cases(), RoleResource::class], PageEnum::cases(), FilamentWidgetEnum::cases()),
            ...array_merge(...array_map(static fn (RolePreset $role): array => $templates->ownPermissionsFor($role->template()), RolePreset::cases())),
            ...CapellCore::getPackages(withoutCore: false)
                ->filter(static fn (PackageData $package): bool => $package->isCore())
                ->flatMap(static fn (PackageData $package): array => $package->manifest->permissions ?? $package->permissions)
                ->filter(static fn (mixed $name): bool => is_string($name))
                ->all(),
        ]));
    }
}
