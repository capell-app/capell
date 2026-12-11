<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Shield;

use Capell\Admin\Enums\RolePreset;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Permission;

class ResolveDefaultRolePermissionsAction
{
    use AsFake;
    use AsObject;

    /**
     * The three default roles hold exactly their RoleTemplatePermissions list; the super admin holds everything.
     *
     * @return list<string>
     */
    public function handle(string $roleName, string $guardName): array
    {
        $preset = RolePreset::forRoleName($roleName);

        if ($preset instanceof RolePreset) {
            return $this->existing(resolve(RoleTemplatePermissions::class)->permissionsFor($preset->template()), $guardName);
        }

        return match ($roleName) {
            'super_admin' => $this->permissionNamesForGuard($guardName),
            default => throw new InvalidArgumentException(sprintf('Role [%s] does not have Capell defaults.', $roleName)),
        };
    }

    /**
     * @param  list<string>  $permissionNames
     * @return list<string>
     */
    private function existing(array $permissionNames, string $guardName): array
    {
        return array_values(Permission::query()
            ->where('guard_name', $guardName)
            ->whereIn('name', $permissionNames)
            ->pluck('name')
            ->sort()
            ->values()
            ->all());
    }

    /**
     * @return list<string>
     */
    private function permissionNamesForGuard(string $guardName): array
    {
        return array_values(Permission::query()
            ->where('guard_name', $guardName)
            ->pluck('name')
            ->sort()
            ->values()
            ->all());
    }
}
