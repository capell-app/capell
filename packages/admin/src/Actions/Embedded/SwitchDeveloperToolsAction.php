<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Embedded;

use Capell\Admin\Support\Users\CapellRoleRules;
use Capell\Core\Support\Permissions\DeveloperTools;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Switches "Show developer tools" on or off for somebody else. An Administrator of every site who has them on
 * can do everything in Capell, so only somebody who already can may change it.
 *
 * @method static void run(User $actor, User $person, bool $on)
 */
final class SwitchDeveloperToolsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CapellRoleRules $rules) {}

    public function handle(User $actor, User $person, bool $on): void
    {
        throw_if(! $this->rules->isOwner($actor) || $actor->is($person), AuthorizationException::class);

        // The application's own model events and logging are not Capell's to start.
        $person->newQuery()->whereKey($person->getKey())->toBase()->update([DeveloperTools::COLUMN => $on]);
    }
}
