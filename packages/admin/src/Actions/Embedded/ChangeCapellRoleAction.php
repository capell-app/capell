<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Embedded;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Users\CapellRoleRules;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\HostUserType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts another role in the place of one somebody holds, where they hold it, or takes it away.
 * Somebody whose last role goes no longer uses Capell, so their developer tools are switched off with it.
 *
 * @method static void run(User $actor, RoleAssignment $assignment, ?RolePreset $role)
 */
final class ChangeCapellRoleAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly CapellRoleRules $rules) {}

    /** @param  RolePreset|null  $role  null to take the role away */
    public function handle(User $actor, RoleAssignment $assignment, ?RolePreset $role): void
    {
        DB::transaction(function () use ($actor, $assignment, $role): void {
            // The account first, so that two changes to one person's roles wait for each other. One the application
            // hides, such as a deleted account it may restore, counts here too.
            $person = $actor->newQueryWithoutScopes()->lockForUpdate()->find($assignment->assignable_id);
            $held = RoleAssignment::query()->lockForUpdate()->find($assignment->getKey());

            throw_unless($held instanceof RoleAssignment && $this->rules->mayTakeAway($actor, $held), AuthorizationException::class);

            if ($role instanceof RolePreset) {
                throw_unless($this->rules->mayChange($actor, $held), AuthorizationException::class);
                $person = $actor->newQuery()->find($held->assignable_id);
                throw_unless($person instanceof User, AuthorizationException::class);
                GiveCapellRoleAction::run($actor, $person, $role, $held->site);
            }

            if ($role?->value === $held->template->value) {
                return;
            }

            $held->delete();

            if ($person instanceof User) {
                $this->switchDeveloperToolsOffWithTheLastRole($person);
            }
        });
    }

    /** The switch opens screens by itself, and People lists only those who hold a role. */
    private function switchDeveloperToolsOffWithTheLastRole(User $person): void
    {
        if (! DeveloperTools::switchedOnFor($person)) {
            return;
        }

        $holdsAnother = RoleAssignment::query()
            ->whereIn('assignable_type', HostUserType::namesFor($person))
            ->where('assignable_id', (string) $person->getKey())
            ->lockForUpdate()
            ->first() instanceof RoleAssignment;

        if (! $holdsAnother) {
            // The application's own model events and logging are not Capell's to start.
            $person->newQueryWithoutScopes()->whereKey($person->getKey())->toBase()->update([DeveloperTools::COLUMN => false]);
        }
    }
}
