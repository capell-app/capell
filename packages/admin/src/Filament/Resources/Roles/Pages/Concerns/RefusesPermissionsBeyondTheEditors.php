<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Roles\Pages\Concerns;

use Capell\Admin\Support\Shield\RolePermissionCeiling;
use Capell\Admin\Support\Users\RoleLabel;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

trait RefusesPermissionsBeyondTheEditors
{
    /**
     * Refuse permissions the signed-in editor does not hold in the role's team.
     *
     * @param  iterable<mixed>  $requested
     */
    protected function refusePermissionsBeyondTheEditors(iterable $requested, int|string|null $teamId): void
    {
        $beyond = resolve(RolePermissionCeiling::class)->exceeding(auth()->user(), $requested, $teamId);

        if ($beyond === []) {
            return;
        }

        throw ValidationException::withMessages([
            'data.name' => (string) __('capell-admin::generic.role_permissions_beyond_your_own', ['permissions' => implode(', ', $beyond)]),
        ]);
    }

    /**
     * Refuse any change to a role that allows more than the signed-in editor may do. The message
     * names the role and who can change it, not the permission, which the form may not show.
     */
    protected function refuseRoleBeyondTheEditors(Role $role): void
    {
        if (resolve(RolePermissionCeiling::class)->covers(auth()->user(), $role)) {
            return;
        }

        throw ValidationException::withMessages([
            'data.name' => (string) __('capell-admin::generic.role_change_beyond_your_own', ['role' => RoleLabel::label($role->name)]),
        ]);
    }
}
