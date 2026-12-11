<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Permissions;

use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

/** A package writing permission whose defaults name Author and Editor, as Blog and Layout Builder declare theirs. */
final class AuthorWritingPermissions implements RegistersExtensionPermission
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return PermissionSetData::of(
            new PermissionData('fixture.write-articles', 'Write articles', 'Articles', ['author', 'editor']),
        );
    }
}
