<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Changes what one person can do on sites they already work on, or takes them off those sites.
 *
 * Only a super admin may, and never on their own account. Each site goes through the same
 * checks as Manage site permissions, and either every site changes or none does.
 *
 * @method static void run(User $actor, User $user, list<int> $siteIds, ?int $roleId)
 */
final class ChangeUserSiteAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * Whether the signed-in person may change this person's sites at all, which also decides if the
     * buttons show. Nobody is a super admin on an embedded install, where roles belong to the host.
     */
    public static function allows(mixed $actor, mixed $user): bool
    {
        return $actor instanceof User
            && $user instanceof User
            && resolve(UserAccess::class)->isGlobalAdministrator($actor)
            && ! SuperAdminProtection::isOwnAccount($actor, $user);
    }

    /**
     * @param  list<int>  $siteIds
     * @param  int|null  $roleId  The one role to hold on each of these sites, or null to take the person off them.
     */
    public function handle(User $actor, User $user, array $siteIds, ?int $roleId): void
    {
        if (SuperAdminProtection::isOwnAccount($actor, $user)) {
            throw ValidationException::withMessages(['role_id' => __('capell-admin::site_permissions.person.own_access')]);
        }

        throw_unless(self::allows($actor, $user), AuthorizationException::class);

        $sync = resolve(SyncSitePermissionsAction::class);

        DB::transaction(function () use ($sync, $actor, $user, $siteIds, $roleId): void {
            foreach ($siteIds as $siteId) {
                $site = SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)->find($siteId);

                throw_unless($site instanceof Site, AuthorizationException::class);

                $sync->replace($actor, $site, $user, $roleId === null ? [] : [$roleId]);
            }
        });
    }
}
