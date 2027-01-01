<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Shield\ResolveDefaultRolePermissionsAction;
use Capell\Admin\Actions\Shield\ResolvePackagePermissionsHeldByRoleAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates a role for every shipped preset, or for the one that is asked for.
 *
 * On install the preset's permissions are synced, and what the role holds from packages stays.
 * On upgrade only a missing role is created, so an owner's own changes to an existing
 * preset survive.
 */
final class SeedRolePresetRolesAction
{
    use AsFake;
    use AsObject;

    /** @param  list<string>  $without  permissions a role made now is not given */
    public function handle(bool $syncExisting = true, ?RolePreset $only = null, array $without = []): void
    {
        // A default role belongs to every site, whichever site is selected while it is made.
        PermissionTeamContext::run(null, fn () => $this->seed($syncExisting, $only instanceof RolePreset ? [$only] : RolePreset::cases(), $without));
    }

    /**
     * @param  array<array-key, RolePreset>  $presets
     * @param  list<string>  $without
     */
    private function seed(bool $syncExisting, array $presets, array $without): void
    {
        $guardName = (string) config('auth.defaults.guard', 'web');
        $registrar = resolve(PermissionRegistrar::class);

        foreach ($presets as $preset) {
            $exists = Role::query()
                ->where('name', $preset->roleName())
                ->where('guard_name', $guardName)
                // With roles kept per site, one site's own role of this name is not the default role.
                ->when($registrar->teams, fn (Builder $query): Builder => $query->whereNull($registrar->teamsKey))
                ->exists();

            if ($exists && ! $syncExisting) {
                continue;
            }

            $role = Role::findOrCreate($preset->roleName(), $guardName);

            throw_unless($role instanceof Role, RuntimeException::class, 'A default role must be stored as a role record.');

            $role->syncPermissions(Permission::query()
                ->where('guard_name', $guardName)
                ->whereIn('name', array_diff([
                    ...ResolveDefaultRolePermissionsAction::run($preset->roleName(), $guardName),
                    ...ResolvePackagePermissionsHeldByRoleAction::run($role),
                ], $without))
                ->get());
        }
    }
}
