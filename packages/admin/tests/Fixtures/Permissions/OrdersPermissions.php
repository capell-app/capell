<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Permissions;

use Capell\Core\Contracts\Extensions\RegistersExtensionPermission;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;

/** Default permissions in every form a package gives them: an action on a resource, an action of its own, a plain name. */
final class OrdersPermissions implements RegistersExtensionPermission
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    public function permissions(): PermissionSetData
    {
        return PermissionSetData::of(
            new PermissionData('Update:Order', 'Update orders', 'Orders', ['author', 'editor']),
            new PermissionData('ViewAny:Order', 'View orders', 'Orders', ['editor', 'administrator']),
            new PermissionData('Approve:Order', 'Approve orders', 'Orders', ['editor', 'administrator']),
            new PermissionData('acme.orders.approve', 'Approve orders by name', 'Orders', ['editor', 'administrator']),
            new PermissionData('EditContent:Layout', 'Edit layout content', 'Layouts', ['editor']),
            new PermissionData('capell-html-cache.clear', 'Clear cached pages', 'HTML cache', ['editor', 'administrator']),
        );
    }
}
