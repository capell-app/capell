<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Override;

/** Used until the admin package supplies the template lists: no template holds anything. */
final class NoRoleTemplatePermissions implements RoleTemplatePermissions
{
    #[Override]
    public function permissionsFor(RoleTemplate $template): array
    {
        return [];
    }

    #[Override]
    public function developerToolPermissions(): array
    {
        return [];
    }

    #[Override]
    public function declaredPermissions(): array
    {
        return [];
    }
}
