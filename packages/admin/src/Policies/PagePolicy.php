<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Filament-compatible policy for Page / page-variation resources.
 *
 * Site ownership is checked independently of the active permission team. The
 * SetSitePermissionScope middleware sets the active team ID before any
 * request reaches a policy, so checkPermissionTo() calls are already scoped.
 *
 * Page-level role restrictions (page_role_restrictions table) add a second
 * layer: even if a user can edit pages on a site, they must also hold a
 * matching role to access a restricted page.
 *
 * Super-admins (global role with team_id = NULL) bypass all checks.
 *
 * Permission names are built via Filament Shield so they match the host
 * app's `config/filament-shield.php` (case + separator). See the
 * ResolvesShieldPermission trait.
 */
class PagePolicy
{
    use ResolvesShieldPermission;

    public function viewAny(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()));
    }

    public function view(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (
            ! resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))
            && ! resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()))
        ) {
            return false;
        }

        return $page->isAccessibleByUser($user);
    }

    public function create(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('create', $this->subject()));
    }

    public function export(User $user, ?Page $page = null): bool
    {
        if ($page instanceof Page && ! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (! resolve(UserAccess::class)->hasPermission($user, CapellPermission::ExportPage->name())) {
            return false;
        }

        return ! $page instanceof Page || $page->isAccessibleByUser($user);
    }

    public function update(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (! resolve(UserAccess::class)->hasPermission($user, self::permission('update', $this->subject()))) {
            return false;
        }

        return $page->isAccessibleByUser($user);
    }

    /**
     * Putting the page live, taking it down, or signing off its review. Until the
     * permission has been synced on this install it does not exist, and anyone who
     * can update the page may publish it, as before.
     */
    public function publish(User $user, Page $page): bool
    {
        if (! $this->update($user, $page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, CapellPermission::PublishPage->name());
        } catch (PermissionDoesNotExist) {
            return true;
        }
    }

    public function editContent(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (
            ! $this->hasPermission($user, self::permission('edit_content', $this->subject()))
            && ! resolve(UserAccess::class)->hasPermission($user, self::permission('update', $this->subject()))
        ) {
            return false;
        }

        return $page->isAccessibleByUser($user);
    }

    public function editLayout(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (
            ! $this->hasPermission($user, self::permission('edit_layout', $this->subject()))
            && ! resolve(UserAccess::class)->hasPermission($user, self::permission('update', $this->subject()))
        ) {
            return false;
        }

        return $page->isAccessibleByUser($user);
    }

    public function delete(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if (! resolve(UserAccess::class)->hasPermission($user, self::permission('delete', $this->subject()))) {
            return false;
        }

        // Taking down a page visitors see, or one with a live page beneath it, needs review; see PageReviewGuard.
        if (PageReviewGuard::requiresReviewIncludingDescendants($user, $page)) {
            return false;
        }

        return $page->isAccessibleByUser($user);
    }

    public function deleteAny(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete_any', $this->subject()));
    }

    public function restore(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore', $this->subject()))
            && ! PageReviewGuard::requiresReview($user, $page)
            && $page->isAccessibleByUser($user);
    }

    public function restoreAny(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore_any', $this->subject()));
    }

    public function forceDelete(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete', $this->subject()))
            && ! PageReviewGuard::requiresReview($user, $page)
            && $page->isAccessibleByUser($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete_any', $this->subject()));
    }

    public function replicate(User $user, Page $page): bool
    {
        if (! SiteAccess::forActor($user)->canUseRecord($page)) {
            return false;
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('replicate', $this->subject()))
            && $page->isAccessibleByUser($user);
    }

    public function reorder(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('reorder', $this->subject()));
    }

    /**
     * Manage page-level role restrictions — super-admin / site-admin only.
     * Register the resolved permission name (e.g. "ManageRestrictions:Page") in
     * the host app's `filament-shield.php` custom_permissions list.
     */
    public function manageRestrictions(User $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, CapellPermission::ManagePageRestrictions->name());
    }

    private function subject(): string
    {
        return 'Page';
    }

    private function isSuperAdmin(User $user): bool
    {
        return resolve(UserAccess::class)->isGlobalAdministrator($user);
    }

    private function hasPermission(User $user, string $permission): bool
    {
        try {
            return resolve(UserAccess::class)->hasPermission($user, $permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
