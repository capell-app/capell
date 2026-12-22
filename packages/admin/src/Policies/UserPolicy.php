<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;

class UserPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'User';

    public function viewAny(User $user): bool
    {
        if ($this->hasPermission($user, 'view_any')) {
            return true;
        }

        return $this->hasPermission($user, 'view');
    }

    public function view(User $user, Model $record): bool
    {
        if ($this->isOwnRecord($user, $record)) {
            return true;
        }

        return ($this->hasPermission($user, 'view_any') || $this->hasPermission($user, 'view'))
            && $this->canAccessRecordSite($user, $record);
    }

    public function create(User $user): bool
    {
        return $this->hasPermission($user, 'create');
    }

    public function update(User $user, Model $record): bool
    {
        if ($this->isOwnRecord($user, $record)) {
            return true;
        }

        return $this->hasPermission($user, 'update') && $this->canAccessRecordSite($user, $record) && ! $this->outranks($record, $user, 'update');
    }

    public function delete(User $user, Model $record): bool
    {
        return ! $this->isOwnRecord($user, $record)
            && $this->hasPermission($user, 'delete')
            && $this->canAccessRecordSite($user, $record)
            && ! $this->outranks($record, $user, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'delete_any');
    }

    public function restore(User $user, Model $record): bool
    {
        return $this->hasPermission($user, 'restore') && $this->canAccessRecordSite($user, $record);
    }

    public function restoreAny(User $user): bool
    {
        return $this->hasPermission($user, 'restore_any');
    }

    public function forceDelete(User $user, Model $record): bool
    {
        return ! $this->isOwnRecord($user, $record)
            && $this->hasPermission($user, 'force_delete')
            && $this->canAccessRecordSite($user, $record)
            && ! $this->outranks($record, $user, 'force_delete');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->hasPermission($user, 'force_delete_any');
    }

    public function replicate(User $user, Model $record): bool
    {
        return $this->hasPermission($user, 'replicate') && $this->canAccessRecordSite($user, $record);
    }

    public function reorder(User $user): bool
    {
        return $this->hasPermission($user, 'reorder');
    }

    private function hasPermission(User $user, string $affix): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission($affix, self::SUBJECT));
    }

    /**
     * Someone may change or remove another person's account (and so their email and password)
     * only when that person reaches nowhere the actor does not already run. The person outranks
     * the actor when they are a super admin, hold a role account-wide, or hold any role on a site
     * where the actor does not work or may not do the same to people. A super admin outranks nobody.
     */
    private function outranks(Model $record, User $user, string $affix): bool
    {
        $access = resolve(UserAccess::class);

        if (! $record instanceof Authenticatable || $access->isGlobalAdministrator($user)) {
            return false;
        }

        if ($access->isGlobalAdministrator($record)) {
            return true;
        }

        // Account-wide roles live in the role tables only in a standalone install.
        if (! InstallMode::isEmbedded() && AccountWideRoles::namesForUser($record) !== []) {
            return true;
        }

        $siteIds = $access->assignedSiteIds($record, acrossAllSites: true);

        if (! SiteUserVisibility::worksOnEverySite($user, $siteIds)) {
            return true;
        }

        $permission = self::permission($affix, self::SUBJECT);

        foreach ($siteIds as $siteId) {
            if (! PermissionTeamContext::run($siteId, static fn (): bool => $access->hasPermission($user, $permission), $user)) {
                return true;
            }
        }

        return false;
    }

    private function isOwnRecord(User $user, Model $record): bool
    {
        return (string) $user->getKey() === (string) $record->getKey();
    }

    private function canAccessRecordSite(User $user, Model $record): bool
    {
        if (SiteAccess::forActor($user)->isGlobal()) {
            return true;
        }

        if (! $record instanceof Authenticatable) {
            return false;
        }

        $access = resolve(UserAccess::class);

        return $access->assignedSiteIds($user)->intersect($access->assignedSiteIds($record))->isNotEmpty();
    }
}
