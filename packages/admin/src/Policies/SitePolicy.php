<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Actions\Sites\FindRetainedSiteRecordsAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Foundation\Auth\User;

/**
 * Policy for the Site resource.
 *
 * Site management (create / delete) is a global-admin operation.
 * Viewing a site record is allowed to any user who holds a role on that site.
 *
 * Permission names are built via Shield so they match the host app's
 * `config/filament-shield.php` (case + separator). `update_own_site` and
 * `manage_site_permissions` are custom permissions — register them in the
 * host app's `filament-shield.php` custom_permissions list.
 */
class SitePolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Site';

    public function viewAny(User $user): bool
    {
        $access = resolve(UserAccess::class);

        if ($access->isGlobalAdministrator($user)) {
            return true;
        }

        // People who run a site see the Sites screen, filtered to their own sites in
        // SiteResource::getEloquentQuery. Authors and Editors only write pages, so being given
        // a role on a site does not show it to them.
        $runsASite = [
            self::permission('view_any', self::SUBJECT),
            self::permission('update', self::SUBJECT),
            CapellPermission::UpdateOwnSite->name(),
            CapellPermission::ManageSitePermissions->name(),
        ];

        return array_any($runsASite, fn (string $permission) => $access->hasPermission($user, $permission));
    }

    public function view(User $user, Site $site): bool
    {
        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        $isGlobal = resolve(UserAccess::class)->isGlobalAdministrator($user);

        if ($isGlobal || $this->hasPermissionOnSite($user, $site, self::permission('view_any', self::SUBJECT))) {
            return true;
        }

        return resolve(UserAccess::class)->assignedSiteIds($user)->contains($site->getKey());
    }

    public function create(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('create', self::SUBJECT));
    }

    public function export(User $user, ?Site $site = null): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (! resolve(UserAccess::class)->hasPermission($user, CapellPermission::ExportSite->name())) {
            return false;
        }

        if (! $site instanceof Site) {
            return true;
        }

        return resolve(UserAccess::class)->assignedSiteIds($user)->contains($site->getKey());
    }

    public function update(User $user, Site $site): bool
    {
        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        if ($this->hasPermissionOnSite($user, $site, self::permission('update', self::SUBJECT))) {
            return true;
        }

        // Site-admins can update their own site's settings (custom permission)
        return $this->hasPermissionOnSite($user, $site, CapellPermission::UpdateOwnSite->name())
            && resolve(UserAccess::class)->assignedSiteIds($user)->contains($site->getKey());
    }

    public function delete(User $user, Site $site): bool
    {
        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        return $this->hasPermissionOnSite($user, $site, self::permission('delete', self::SUBJECT));
    }

    public function deleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete_any', self::SUBJECT));
    }

    public function restore(User $user, Site $site): bool
    {
        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        return $this->hasPermissionOnSite($user, $site, self::permission('restore', self::SUBJECT));
    }

    public function restoreAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore_any', self::SUBJECT));
    }

    public function forceDelete(User $user, Site $site): bool
    {
        if (FindRetainedSiteRecordsAction::run($site) !== []) {
            return false;
        }

        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        return $this->hasPermissionOnSite($user, $site, self::permission('force_delete', self::SUBJECT));
    }

    public function forceDeleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete_any', self::SUBJECT));
    }

    public function replicate(User $user, Site $site): bool
    {
        return SiteAccess::forActor($user)->can($site)
            && $this->create($user)
            && $this->hasPermissionOnSite($user, $site, self::permission('replicate', self::SUBJECT));
    }

    /** Manage which users/roles are assigned to this site (custom permission). */
    public function managePermissions(User $user, Site $site): bool
    {
        if (! $this->worksOnSite($user, $site)) {
            return false;
        }

        return $this->hasPermissionOnSite($user, $site, CapellPermission::ManageSitePermissions->name());
    }

    /**
     * Someone given roles on certain sites works only on those, whatever their permissions say.
     * With one set of roles for every site, a person with no site of their own is held to their
     * permissions alone.
     */
    private function worksOnSite(User $user, Site $site): bool
    {
        $access = SiteAccess::forActor($user);

        if ($access->can($site)) {
            return true;
        }

        return ! $this->sitesAreScoped() && $access->allowedSiteIds() === [];
    }

    /** Roles are per site with Spatie teams on, and always in an embedded install. */
    private function sitesAreScoped(): bool
    {
        return config('permission.teams') || InstallMode::isEmbedded();
    }

    private function hasPermissionOnSite(User $user, Site $site, string $permission): bool
    {
        if (! $this->sitesAreScoped()) {
            return resolve(UserAccess::class)->hasPermission($user, $permission);
        }

        return PermissionTeamContext::run(
            SiteAccess::forActor($user)->isGlobal() ? null : $site->getKey(),
            fn (): bool => resolve(UserAccess::class)->hasPermission($user, $permission),
            $user,
        );
    }

    private function isSuperAdmin(User $user): bool
    {
        if (resolve(UserAccess::class)->isGlobalAdministrator($user)) {
            return true;
        }

        return SiteAccess::forActor($user)->isGlobal();
    }
}
