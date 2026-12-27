<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands\Concerns;

use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Models\Site;
use Spatie\Permission\Models\Role;

/** What people changed since the first setup is theirs: running setup again adds what is missing and leaves the rest. */
trait KeepsExistingSetup
{
    private function siteIsSetUp(): bool
    {
        return Site::query()->withTrashed()->exists();
    }

    /** The first sync writes the default roles whole. After that only an upgrade's grants are safe: they give nothing back that was taken away. */
    private function permissionSyncMode(): PermissionSyncMode
    {
        $rolesWereMade = Role::query()->where('name', RolePreset::Administrator->roleName())->exists();

        return $this->siteIsSetUp() && $rolesWereMade ? PermissionSyncMode::Upgrade : PermissionSyncMode::Install;
    }
}
