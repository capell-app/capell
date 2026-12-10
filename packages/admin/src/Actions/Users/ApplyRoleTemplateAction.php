<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Gives one person one of the three default roles on one site, in one step.
 *
 * In a standalone install the role is the seeded Author, Editor or Administrator role, given
 * through the same checks as Manage site permissions, so nobody can hand out more than they
 * hold, and the person is let into the admin. In an embedded install it is stored in Capell's own role assignments. It only adds:
 * roles the person already holds stay.
 *
 * @method static void run(User $actor, User $user, RolePreset $role, Site $site)
 */
final class ApplyRoleTemplateAction
{
    use AsFake;
    use AsObject;

    public function handle(User $actor, User $user, RolePreset $role, Site $site): void
    {
        if (InstallMode::isEmbedded()) {
            throw_unless($actor->can('managePermissions', $site), AuthorizationException::class);
            resolve(UserAccess::class)->assignOnSite($user, $site, $role->template()->value);

            return;
        }

        $seeded = InviteUserAction::roleFor($role);
        resolve(SyncSitePermissionsAction::class)->grant($actor, $site, $user, [(int) $seeded->getKey()]);

        // A default role is enough to sign in: nobody has to add the admin sign-in role as well.
        GrantPanelAccessAction::run($user);
    }
}
