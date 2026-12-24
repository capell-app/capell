<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Adds roles for one person on one or more sites, from the Users screens.
 *
 * It only adds. It goes through the same checks as Manage site permissions on the
 * site, so it can never give anyone more than that form would, and every site is
 * checked before the first role is written, so a refused site changes nothing.
 *
 * @method static void run(User $actor, User $user, array<int, array{site_id: int|string, role_ids: array<int, int|string>}> $grants, bool $newAccount = false)
 */
final class GrantUserSiteAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, array{site_id: int|string, role_ids: array<int, int|string>}>  $grants
     * @param  bool  $newAccount  The actor has just created this account, so nobody could see it on any site yet.
     */
    public function handle(User $actor, User $user, array $grants, bool $newAccount = false): void
    {
        $sync = resolve(SyncSitePermissionsAction::class);

        DB::transaction(function () use ($sync, $actor, $user, $grants, $newAccount): void {
            foreach ($grants as $grant) {
                $site = Site::query()->find((int) $grant['site_id']);

                throw_unless($site instanceof Site, AuthorizationException::class);

                $roleIds = array_values(array_map(intval(...), $grant['role_ids']));

                if (! $newAccount) {
                    $sync->grant($actor, $site, $user, $roleIds);

                    continue;
                }

                // An invitation can name several of the actor's sites: each is checked under their roles there.
                PermissionTeamContext::run($site->getKey(), static fn () => $sync->grant($actor, $site, $user, $roleIds, newAccount: true), $actor);
            }
        });
    }
}
