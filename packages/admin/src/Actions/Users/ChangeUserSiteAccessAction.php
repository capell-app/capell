<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Sites\SyncSitePermissionsAction;
use Capell\Admin\Support\Users\HiddenRoles;
use Capell\Admin\Support\Users\PersonSiteRoles;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

/**
 * Changes what one person can do on sites they already work on, or takes them off those sites.
 *
 * Only a super admin may, and never on their own account. Each site goes through the same
 * checks as Manage site permissions, and either every site changes or none does.
 *
 * Someone who could sign in still can afterwards: a sign-in role held on a site moves to the account where it let them
 * in. Taking a role away lets nobody in. Giving one that works in the admin does, and the box says so.
 *
 * @method static void run(User $actor, User $user, list<int> $siteIds, ?int $roleId)
 */
final class ChangeUserSiteAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * Whether the signed-in person may change this person's sites at all, which also decides if the
     * buttons show. Nobody may on an embedded install, where these roles belong to the host: see PeoplePage.
     */
    public static function allows(mixed $actor, mixed $user): bool
    {
        return ! InstallMode::isEmbedded()
            && $actor instanceof User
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
        $this->refuseUnlessAllowed($actor, $user);

        DB::transaction(function () use ($actor, $user, $siteIds, $roleId): void {
            $this->keepingSignIn($user, function () use ($actor, $user, $siteIds, $roleId): void {
                $this->replaceOn($actor, $user, $siteIds, $roleId);
            });
        });
    }

    /**
     * The same on every site the person works on. It also takes away roles they hold for the whole
     * account or on sites that are gone, where those would let them do more than the role chosen.
     * Roles of the application's own allow nothing here, so the person keeps them.
     *
     * @param  string  $confirmed  PersonSiteRoles::fingerprint() of what the actor was shown and agreed to
     */
    public function onAllSites(User $actor, User $user, ?int $roleId, string $confirmed): void
    {
        $this->refuseUnlessAllowed($actor, $user);

        DB::transaction(function () use ($actor, $user, $roleId, $confirmed): void {
            $roles = PersonSiteRoles::seenBy($actor, $user);

            // Their role on a site adds nothing while they look after every site, and would count again later.
            if ($roles->superAdmin) {
                throw ValidationException::withMessages(['role_id' => __('capell-admin::site_permissions.person.looks_after_every_site')]);
            }

            if (! hash_equals($roles->fingerprint(), $confirmed) || ($roles->sites === [] && $roles->elsewhere->none())) {
                throw ValidationException::withMessages(['role_id' => __('capell-admin::site_permissions.stale')]);
            }

            $this->keepingSignIn($user, function () use ($actor, $user, $roles, $roleId): void {
                $this->replaceOn($actor, $user, $roles->siteIds(), $roleId);
                $roles->elsewhere->takeAway();
                $roles->elsewhere->keepRolesOutsideCapell();
            });
        });
    }

    private function refuseUnlessAllowed(User $actor, User $user): void
    {
        if (SuperAdminProtection::isOwnAccount($actor, $user)) {
            throw ValidationException::withMessages(['role_id' => __('capell-admin::site_permissions.person.own_access')]);
        }

        throw_unless(self::allows($actor, $user), AuthorizationException::class);
    }

    /** @param  list<int>  $siteIds */
    private function replaceOn(User $actor, User $user, array $siteIds, ?int $roleId): void
    {
        foreach ($siteIds as $siteId) {
            $site = SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)->find($siteId);

            throw_unless($site instanceof Site, AuthorizationException::class);

            resolve(SyncSitePermissionsAction::class)->replace($actor, $site, $user, $roleId === null ? [] : [$roleId]);
        }
    }

    /** @param  Closure(): void  $change */
    private function keepingSignIn(User $user, Closure $change): void
    {
        $couldSignIn = HiddenRoles::letIn($user);

        $change();

        $user->unsetRelation('roles')->unsetRelation('permissions');
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($couldSignIn) {
            GrantPanelAccessAction::run($user);
        }
    }
}
