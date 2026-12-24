<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Embedded;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Users\CapellRoleRules;
use Capell\Core\Models\RoleAssignment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts another role in the place of one somebody holds, where they hold it, or takes it away.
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
            $held = RoleAssignment::query()->lockForUpdate()->find($assignment->getKey());

            throw_unless($held instanceof RoleAssignment && $this->rules->mayTakeAway($actor, $held), AuthorizationException::class);

            if ($role instanceof RolePreset) {
                $person = $actor->newQuery()->find($held->assignable_id);

                throw_unless($person instanceof User, AuthorizationException::class);
                GiveCapellRoleAction::run($actor, $person, $role, $held->site);
            }

            if ($role?->value !== $held->template->value) {
                $held->delete();
            }
        });
    }
}
