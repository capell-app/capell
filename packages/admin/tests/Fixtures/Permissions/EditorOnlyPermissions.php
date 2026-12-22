<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Permissions;

use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

/** A package that says which role gets each permission: one is for Editor, one is for nobody until an owner gives it. */
final class EditorOnlyPermissions implements RegistersExtensionPermission
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return PermissionSetData::of(
            new PermissionData('fixture.for-editor', 'Edit fixtures', 'Fixtures', ['editor']),
            new PermissionData('fixture.for-nobody', 'Delete fixtures', 'Fixtures'),
        );
    }
}
