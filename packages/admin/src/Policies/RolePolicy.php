<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Support\Permissions\HostAccountPolicies;
use Illuminate\Foundation\Auth\User;
use Override;

final class RolePolicy extends GlobalResourcePolicy
{
    protected const string SUBJECT = 'Role';

    #[Override]
    protected function holds(User $user, string $affix): bool
    {
        return HostAccountPolicies::allows($user, self::permission($affix, self::SUBJECT));
    }
}
