<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Permissions;

use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

final class CapellOwnedPermissions implements RegistersExtensionPermission
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return PermissionSetData::of(
            new PermissionData('Publish:Page', 'Publish pages', 'Pages', ['author']),
            new PermissionData('Update:User', 'Update people', 'People', ['author', 'administrator']),
            new PermissionData('*', 'Everything', 'Everything', ['author']),
            new PermissionData('fixture.own', 'Use the fixture', 'Fixtures', ['author']),
        );
    }
}
