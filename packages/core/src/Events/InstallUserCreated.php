<?php

declare(strict_types=1);

namespace Capell\Core\Events;

use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Dispatched for each account the installer sets up, after its role has been
 * assigned, so packages that gate access separately from Capell roles (such as
 * the Admin panel) can finish setting the account up. The first administrator
 * can be an account the application already had, and running the installer
 * again tells of them again.
 */
final readonly class InstallUserCreated
{
    public function __construct(
        public Authenticatable $user,
        public ?string $roleName,
        public ?Site $site = null,
    ) {}
}
