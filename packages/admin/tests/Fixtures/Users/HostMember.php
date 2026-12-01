<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Users;

use Capell\Tests\Fixtures\Models\User;

/** A host's own members table, without Laravel's email_verified_at column. */
final class HostMember extends User
{
    protected $table = 'host_members';
}
