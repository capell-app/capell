<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Permissions;

use Capell\Core\Enums\Permissions\RoleTemplate;

/**
 * The permission names each default role holds, the developer tools a person
 * with "Show developer tools" switched on holds in an embedded install, and every
 * permission name Capell answers for. The admin package supplies the real lists;
 * without it nothing is held.
 */
interface RoleTemplatePermissions
{
    /** @return list<string> */
    public function permissionsFor(RoleTemplate $template): array;

    /**
     * Blueprints, layouts, themes, extensions and the other screens every site shares.
     *
     * @return list<string>
     */
    public function developerToolPermissions(): array;

    /**
     * Every permission name Capell decides in an embedded install. Abilities
     * outside this list are left to the host application.
     *
     * @return list<string>
     */
    public function declaredPermissions(): array;
}
