<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SharedLayoutUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Policy for the Layout resource.
 *
 * Layouts are site-scoped: a user may only interact with layouts that belong
 * to a site on which they hold a role. The active team ID set by
 * SetSitePermissionScope ensures checkPermissionTo() checks are already scoped.
 *
 * A layout without a site is open to everybody to see and to use, and its content to edit. Changing, deleting or restoring
 * it takes the same right on every site whose pages use it.
 *
 * Permission names are built via Shield so they match the host app's
 * `config/filament-shield.php` (case + separator).
 */
class LayoutPolicy
{
    use ResolvesShieldPermission;

    public function viewAny(User $user): bool
    {
        if (resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()));
    }

    public function view(User $user, Layout $layout): bool
    {
        if (
            ! resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))
            && ! resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()))
        ) {
            return false;
        }

        return $this->canUseLayoutSite($user, $layout);
    }

    public function create(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('create', $this->subject()));
    }

    public function update(User $user, Layout $layout): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('update', $this->subject()))
            && $this->canChangeLayout($user, $layout, 'update');
    }

    public function editContent(User $user, Layout $layout): bool
    {
        return ($this->hasPermission($user, self::permission('edit_content', $this->subject()))
            || $this->hasPermission($user, self::permission('update', $this->subject())))
            && $this->canUseLayoutSite($user, $layout);
    }

    public function editLayout(User $user, Layout $layout): bool
    {
        if ($this->hasPermission($user, self::permission('edit_layout', $this->subject())) && $this->canChangeLayout($user, $layout, 'edit_layout')) {
            return true;
        }

        return $this->update($user, $layout);
    }

    public function delete(User $user, Layout $layout): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete', $this->subject()))
            && $this->canChangeLayout($user, $layout, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete_any', $this->subject()));
    }

    public function restore(User $user, Layout $layout): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore', $this->subject()))
            && $this->canChangeLayout($user, $layout, 'restore');
    }

    public function restoreAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore_any', $this->subject()));
    }

    public function forceDelete(User $user, Layout $layout): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete', $this->subject()))
            && $this->canChangeLayout($user, $layout, 'force_delete');
    }

    public function forceDeleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete_any', $this->subject()));
    }

    public function replicate(User $user, Layout $layout): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('replicate', $this->subject()))
            && $this->canUseLayoutSite($user, $layout);
    }

    public function reorder(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('reorder', $this->subject()));
    }

    private function subject(): string
    {
        return 'Layout';
    }

    private function hasPermission(User $user, string $permission): bool
    {
        try {
            return resolve(UserAccess::class)->hasPermission($user, $permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    private function canUseLayoutSite(User $user, Layout $layout): bool
    {
        if ($layout->site_id === null) {
            return true;
        }

        // The sites of a person are the same for every row of a list. Null is somebody with all sites.
        $siteIds = AccountQuestionMemo::remember(
            'sites for layouts',
            [$user],
            [PermissionTeamContext::activeTeamId()],
            static fn (): ?array => SiteAccess::forActor($user)->allowedSiteIds(),
        );

        return $siteIds === null || in_array($layout->site_id, $siteIds, true);
    }

    private function canChangeLayout(User $user, Layout $layout, string $affix): bool
    {
        return $this->canUseLayoutSite($user, $layout)
            && ! SharedLayoutUse::byAnotherSite($user, $layout, self::permission($affix, $this->subject()));
    }
}
