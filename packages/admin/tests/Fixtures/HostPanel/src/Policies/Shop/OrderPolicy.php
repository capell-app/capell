<?php

declare(strict_types=1);

namespace Acme\HostPanel\Policies\Shop;

use Acme\HostPanel\Models\HostMember;

/** Found by its name alone, as Laravel finds a policy that lies where its model does. */
final class OrderPolicy
{
    public function viewAny(HostMember $member): bool
    {
        return $member->hasRole('admin');
    }
}
