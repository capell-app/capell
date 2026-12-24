<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Embedded;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Users\CapellRoleRules;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives somebody with an account in the application a Capell role, on one site or on every site. Roles they
 * already hold stay, and the application's own roles are neither read nor written.
 *
 * @method static void run(User $actor, User $person, RolePreset $role, ?Site $site)
 */
final class GiveCapellRoleAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CapellRoleRules $rules, private readonly UserAccess $access) {}

    public function handle(User $actor, User $person, RolePreset $role, ?Site $site): void
    {
        throw_unless($this->rules->mayGive($actor, $person, $role, $site), AuthorizationException::class);

        $site instanceof Site
            ? $this->access->assignOnSite($person, $site, $role->value)
            : $this->access->assignGlobally($person, $role->value);
    }
}
