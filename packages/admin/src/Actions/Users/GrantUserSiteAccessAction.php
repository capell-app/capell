<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Core\Models\Site;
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
 * @method static void run(User $actor, User $user, array<int, array{site_id: int|string, role_ids: array<int, int|string>}> $grants)
 */
final class GrantUserSiteAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, array{site_id: int|string, role_ids: array<int, int|string>}>  $grants
     */
    public function handle(User $actor, User $user, array $grants): void
    {
        $sync = resolve(SyncSitePermissionsAction::class);

        DB::transaction(function () use ($sync, $actor, $user, $grants): void {
            foreach ($grants as $grant) {
                $site = Site::query()->find((int) $grant['site_id']);

                throw_unless($site instanceof Site, AuthorizationException::class);

                $sync->grant($actor, $site, $user, array_values(array_map(intval(...), $grant['role_ids'])));
            }
        });
    }
}
