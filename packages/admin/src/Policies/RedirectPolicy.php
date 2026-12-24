<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;

/**
 * Authorises page URL records by type. A redirect sends visitors on at once, so adding, changing or
 * importing one also needs the delete permission, which of the default roles only Administrators hold: everybody
 * who writes pages holds the create and update ones, for page addresses. A page's own (non-redirect) URLs follow the policy of the record that owns them,
 * so redirect editors cannot change, delete or restore canonical page URLs.
 */
class RedirectPolicy
{
    use ResolvesShieldPermission;

    public function viewAny(User $user): bool
    {
        if (resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()));
    }

    public function view(User $user, PageUrl $record): bool
    {
        $ownerDecision = $this->ownerAllows($user, $record, 'view');

        if ($ownerDecision !== null) {
            return $ownerDecision;
        }

        if (resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', $this->subject()))) {
            return $this->canAccessRecord($user, $record);
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('view', $this->subject()))
            && $this->canAccessRecord($user, $record);
    }

    /**
     * @param  Model|null  $target  The page the new URL will point at, when the caller knows it.
     */
    public function create(User $user, ?Model $target = null): bool
    {
        if ($target instanceof Model && ! $this->canPointAt($user, $target)) {
            return false;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('create', $this->subject()));
    }

    /** Adding a redirect to any address, as the Redirects screen does. */
    public function createRedirect(User $user): bool
    {
        return $this->create($user) && $this->managesRedirects($user);
    }

    /**
     * @param  Model|null  $target  The page the URL is being re-pointed at, when the caller knows it.
     */
    public function update(User $user, PageUrl $record, ?Model $target = null): bool
    {
        if ($target instanceof Model && ! $this->canPointAt($user, $target)) {
            return false;
        }

        $ownerDecision = $this->ownerAllows($user, $record, 'update');

        if ($ownerDecision !== null) {
            return $ownerDecision;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('update', $this->subject()))
            && $this->managesRedirects($user)
            && $this->canAccessRecord($user, $record);
    }

    public function delete(User $user, PageUrl $record): bool
    {
        $ownerDecision = $this->ownerAllows($user, $record, 'update');

        if ($ownerDecision !== null) {
            return $ownerDecision;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete', $this->subject()))
            && $this->canAccessRecord($user, $record);
    }

    public function replicate(User $user, PageUrl $record): bool
    {
        $canReplicate = resolve(UserAccess::class)->hasPermission($user, self::permission('replicate', $this->subject()))
            && $this->canAccessRecord($user, $record);
        $ownerDecision = $this->ownerAllows($user, $record, 'update');

        // A copy of a page's own URL becomes another URL for that page, so it needs both
        // the replicate permission and the right to edit the page.
        if ($ownerDecision !== null) {
            return $canReplicate && $ownerDecision;
        }

        return $canReplicate;
    }

    public function deleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete_any', $this->subject()));
    }

    public function restore(User $user, PageUrl $record): bool
    {
        $ownerDecision = $this->ownerAllows($user, $record, 'update');

        if ($ownerDecision !== null) {
            return $ownerDecision;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore', $this->subject()))
            && $this->canAccessRecord($user, $record);
    }

    public function restoreAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore_any', $this->subject()));
    }

    public function forceDelete(User $user, PageUrl $record): bool
    {
        $ownerDecision = $this->ownerAllows($user, $record, 'update');

        if ($ownerDecision !== null) {
            return $ownerDecision;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete', $this->subject()))
            && $this->canAccessRecord($user, $record);
    }

    public function forceDeleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete_any', $this->subject()));
    }

    public function import(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('import', $this->subject()))
            && $this->managesRedirects($user);
    }

    public function export(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('export', $this->subject()));
    }

    private function managesRedirects(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete', $this->subject()));
    }

    private function subject(): string
    {
        return 'PageUrl';
    }

    /**
     * Decides a page's own (non-redirect) URL through the policy of the record that owns it.
     * Returns null for redirects and for URLs with no owner reference, which stay under the
     * redirect permissions. An owner that is referenced but cannot be loaded (for example a
     * deleted page) is refused rather than falling back to the redirect permissions.
     */
    private function ownerAllows(User $user, PageUrl $record, string $ability): ?bool
    {
        if ($record->pageable_type === null || $record->pageable_id === null) {
            return null;
        }

        $record->loadMissing('pageable');
        $owner = $record->pageable;

        if ($record->isRedirect()) {
            // An automatic redirect of a live page can be turned into one of its addresses by changing its
            // type or url, so it is guarded like the page's own addresses; otherwise it stays under the
            // redirect permissions.
            return $ability !== 'view' && $owner instanceof Model && PageReviewGuard::requiresReview($user, $owner) ? false : null;
        }

        if (! $owner instanceof Model) {
            return false;
        }

        // Changing a live page's own web address changes what visitors reach, which needs review for
        // someone who cannot publish it (see PageReviewGuard). Reading it stays open.
        if ($ability !== 'view' && PageReviewGuard::requiresReview($user, $owner)) {
            return false;
        }

        return Gate::forUser($user)->check($ability, $owner);
    }

    /**
     * Pointing a URL at a page makes it another address for that page, so the actor needs
     * the same site access and edit right on the page that they would need to edit it.
     */
    private function canPointAt(User $user, Model $target): bool
    {
        return SiteAccess::forActor($user)->canUseRecord($target)
            && ! PageReviewGuard::requiresReview($user, $target)
            && Gate::forUser($user)->check('update', $target);
    }

    private function canAccessRecord(User $user, PageUrl $record): bool
    {
        $record->loadMissing('site');

        return SiteAccess::forActor($user)->can($record->site);
    }
}
