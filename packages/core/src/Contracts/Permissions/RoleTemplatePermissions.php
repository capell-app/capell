<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Permissions;

use Capell\Core\Enums\Permissions\RoleTemplate;

/**
 * The permission names each role template holds, and every permission name
 * Capell answers for. The admin package supplies the real lists; without it no
 * template holds anything.
 */
interface RoleTemplatePermissions
{
    /** @return list<string> */
    public function permissionsFor(RoleTemplate $template): array;

    /**
     * Every permission name Capell decides in an embedded install. Abilities
     * outside this list are left to the host application.
     *
     * @return list<string>
     */
    public function declaredPermissions(): array;
}
