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

    /**
     * The templates that hold a standalone role, named by its `capell.roles` key. Each template adds
     * to the one before it, so a role is held by its own template and by every one after it. Nobody is
     * a super admin in an embedded install, so `super_admin` is answered as `admin`.
     *
     * @return list<self>
     */
    public static function holdingStandaloneRole(string $roleKey): array
    {
        return match ($roleKey) {
            'editor' => [self::Editor, self::Publisher, self::SiteAdmin, self::Developer],
            'admin', 'super_admin' => [self::SiteAdmin, self::Developer],
            'developer' => [self::Developer],
            default => [],
        };
    }
}
