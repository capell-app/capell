<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Users;

use Capell\Tests\Fixtures\Models\User;

/** A host's own members table; each test creates it with only the columns that host has. */
final class HostMember extends User
{
    protected $table = 'host_members';
}
