<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Shield;

use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Contracts\Role as RoleContract;

/**
 * The permissions packages ship that this role still holds. A package gives them once, so
 * setting a role back to Capell's own defaults, or installing again, must keep them.
 *
 * @method static list<string> run(RoleContract $role, string $guardName)
 */
final class ResolvePackagePermissionsHeldByRoleAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> */
    public function handle(RoleContract $role, string $guardName): array
    {
        $shipped = [];

        foreach (ResolveDeclaredPermissionsAction::run() as $set) {
            array_push($shipped, ...$set->keys());
        }

        // Given earlier by a package that is switched off now.
        foreach (['admin_permission_default_grants', 'admin_permission_default_role_grants'] as $name) {
            $table = TableName::resolve($name);

            if (Schema::hasTable($table)) {
                array_push($shipped, ...DB::table($table)->where('guard_name', $guardName)->pluck('permission')->all());
            }
        }

        return array_values(array_intersect($role->permissions()->pluck('name')->all(), $shipped));
    }
}
