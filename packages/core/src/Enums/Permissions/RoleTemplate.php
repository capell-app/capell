<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Permissions;

/**
 * Ready-made sets of Capell permissions that can be given to a person per site.
 * The permissions each one holds are answered by RoleTemplatePermissions.
 */
enum RoleTemplate: string
{
    case Editor = 'editor';
    case Publisher = 'publisher';
    case SiteAdmin = 'site_admin';
    case Developer = 'developer';
}
