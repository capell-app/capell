<?php

declare(strict_types=1);

namespace Acme\HostPanel\Policies\Shop;

use Acme\HostPanel\Models\HostMember;

final class ProductPolicy
{
    public function viewAny(HostMember $member): bool
    {
        return $member->hasRole('shop_manager');
    }
}
