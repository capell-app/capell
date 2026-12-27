<?php

declare(strict_types=1);

namespace Acme\HostPanel\Policies;

use Acme\HostPanel\Models\HostMember;
use Acme\HostPanel\Models\Shop\Voucher;

/** What an owner writes as App\Policies\VoucherPolicy: it names the model it is for. */
final class OwnersVoucherPolicy
{
    public function update(HostMember $member, Voucher $voucher): bool
    {
        return $voucher->exists && $member->hasRole('shop_manager');
    }
}
