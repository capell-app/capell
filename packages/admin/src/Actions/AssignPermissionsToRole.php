<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Shield\ResolveDefaultGlobalResourcePermissionsAction;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

/**
 * @method static void run(array<int, ResourceEnum|class-string> $resources = [], array<int, PageEnum|class-string> $pages = [], array<int, FilamentWidgetEnum|class-string> $widgets = [], ?string $guardName = null, list<string> $permissions = [])
 */
class AssignPermissionsToRole
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, ResourceEnum|class-string>  $resources
     * @param  array<int, PageEnum|class-string>  $pages
     * @param  array<int, FilamentWidgetEnum|class-string>  $widgets
     * @param  list<string>  $permissions
     */
    public function handle(array $resources = [], array $pages = [], array $widgets = [], ?string $guardName = null, array $permissions = []): void
    {
        $guardName ??= Utils::getFilamentAuthGuard();
        $permissions = $this->createPermissions([
            ...$permissions,
            ...$this->names($resources, $pages, $widgets),
        ], $guardName);

        if ($permissions !== []) {
            $this->grantSuperAdminPermissions(array_values(array_unique($permissions)), $guardName);
        }
    }

    /**
     * The permission names these screens and widgets are checked by.
     *
     * @param  array<int, ResourceEnum|class-string>  $resources
     * @param  array<int, PageEnum|class-string>  $pages
     * @param  array<int, FilamentWidgetEnum|class-string>  $widgets
     * @return list<string>
     */
    public function names(array $resources = [], array $pages = [], array $widgets = []): array
    {
        return [
            ...$this->resourcePermissions($resources),
            ...$this->pageOrWidgetPermissions($pages),
            ...$this->pageOrWidgetPermissions($widgets),
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function createPermissions(array $permissions, string $guardName): array
    {
        return array_values(array_map(
            static fn (string $permission): string => Utils::getPermissionModel()::firstOrCreate([
                'name' => $permission,
                'guard_name' => $guardName,
            ])->name,
            array_unique($permissions),
        ));
    }

    /**
     * Attach the already-created permissions directly. Spatie's public
     * givePermissionTo() resolves and reloads the complete permission cache for
     * every permission, which exhausts the default CLI memory limit on a full
     * Capell installation.
     *
     * @param  list<string>  $permissions
     */
    private function grantSuperAdminPermissions(array $permissions, string $guardName): void
    {
        if (Utils::isSuperAdminDefinedViaGate() || ! Utils::isSuperAdminEnabled()) {
            return;
        }

        $permissionModel = Utils::getPermissionModel();
        $permissionIds = $permissionModel::query()
            ->where('guard_name', $guardName)
            ->whereIn('name', $permissions)
            ->pluck($this->modelKeyName($permissionModel))
            ->all();

        if (Utils::isTenancyEnabled() && ($tenantModel = Utils::getTenantModel()) !== null) {
            foreach ($tenantModel::query()->pluck($this->modelKeyName($tenantModel)) as $tenantId) {
                Utils::getRoleModel()::firstOrCreate([
                    'name' => Utils::getSuperAdminName(),
                    'guard_name' => $guardName,
                    Utils::getTenantModelForeignKey() => $tenantId,
                ])->permissions()->syncWithoutDetaching($permissionIds);
            }
        } else {
            $attributes = ['name' => Utils::getSuperAdminName(), 'guard_name' => $guardName];
            if (Utils::isTenancyEnabled()) {
                $attributes[Utils::getTenantModelForeignKey()] = null;
            }

            Utils::getRoleModel()::firstOrCreate($attributes)->permissions()->syncWithoutDetaching($permissionIds);
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> */
    private function shieldList(string $key): array
    {
        $values = data_get(Utils::getConfig(), $key);

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    private function modelKeyName(string $modelClass): string
    {
        if (! is_subclass_of($modelClass, Model::class)) {
            throw new LogicException(sprintf('%s must be an Eloquent model.', $modelClass));
        }

        return (new $modelClass)->getKeyName();
    }

    /**
     * @param  array<int, FilamentWidgetEnum|PageEnum|class-string>  $cases
     * @return list<string>
     */
    private function pageOrWidgetPermissions(array $cases): array
    {
        return array_values(array_map(
            static function (FilamentWidgetEnum|PageEnum|string $case): string {
                $class = is_string($case) ? $case : $case->value;

                return 'View:' . class_basename($class);
            },
            $cases,
        ));
    }

    /**
     * @param  array<int, ResourceEnum|class-string>  $resources
     * @return list<string>
     */
    private function resourcePermissions(array $resources): array
    {
        $permissions = [];

        foreach ($resources as $resource) {
            $resourceClass = is_string($resource) ? $resource : $resource->value;

            $resourcePermissions = array_values(FilamentShield::getResourcePermissions($resourceClass) ?? []);

            if ($resourcePermissions === [] && ! in_array($resourceClass, $this->shieldList('resources.exclude'), true)) {
                // Shield lists only the resources its panel had registered when it first looked. During
                // `capell:install` the Roles screen and package resources join the panel only after the admin
                // package counts as installed, so build their keys from the configured policy methods instead.
                $resourcePermissions = array_values(array_map(
                    static fn (array $permission): string => (string) $permission['key'],
                    FilamentShield::getDefaultPermissionKeys($resourceClass, $this->shieldList('policies.methods')),
                ));
            }

            $globalResource = ResourceEnum::tryFrom($resourceClass);
            if (in_array($globalResource, [ResourceEnum::Theme, ResourceEnum::Blueprint, ResourceEnum::Language, ResourceEnum::Activity, ResourceEnum::BlockTemplate], true)) {
                // Explicit policies also need DeleteAny, omitted by Shield's default methods.
                $resourcePermissions = [...$resourcePermissions, ...ResolveDefaultGlobalResourcePermissionsAction::run($globalResource)];
            }

            $permissions = [...$permissions, ...$resourcePermissions];
        }

        return $permissions;
    }
}
