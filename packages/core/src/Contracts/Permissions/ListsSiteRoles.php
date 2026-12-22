<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Permissions;

use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Role;

/**
 * Optional for a UserAccess implementation: lets Capell name a person's roles, such as the one
 * that stops an edit. It never decides what anyone may do, so without it Capell names no role.
 */
interface ListsSiteRoles
{
    /**
     * The stored roles given on this one site, whatever site is active. Empty when the
     * install keeps no role records, as an embedded one does not.
     *
     * @return Collection<int, Role>
     */
    public function rolesOnSite(?Authenticatable $user, Site $site): Collection;
}
