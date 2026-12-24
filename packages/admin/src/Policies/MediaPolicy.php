<?php

declare(strict_types=1);

namespace Capell\Admin\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Closure;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;

class MediaPolicy
{
    use ResolvesShieldPermission;

    private const string SUBJECT = 'Media';

    public function viewAny(User $user): bool
    {
        if (resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', self::SUBJECT))) {
            return true;
        }

        return resolve(UserAccess::class)->hasPermission($user, self::permission('view', self::SUBJECT));
    }

    public function view(User $user, Media $media): bool
    {
        if (
            ! resolve(UserAccess::class)->hasPermission($user, self::permission('view_any', self::SUBJECT))
            && ! resolve(UserAccess::class)->hasPermission($user, self::permission('view', self::SUBJECT))
        ) {
            return false;
        }

        return SiteAccess::forActor($user)->canUseMedia($media);
    }

    public function create(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('create', self::SUBJECT));
    }

    public function update(User $user, Media $media): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('update', self::SUBJECT))
            && SiteAccess::forActor($user)->canUseMedia($media)
            && $this->owningPageAllows($user, $media)
            && ! $this->needsReview($user, $media);
    }

    /**
     * Whether this person could change the file, were it not on something visitors see that they may not publish. The
     * screens then show it for reading and say who can change it.
     */
    public function awaitsPublisher(User $user, Media $media): bool
    {
        return $this->remember('media awaits publisher', $user, $media, fn (): bool => resolve(UserAccess::class)->hasPermission($user, self::permission('update', self::SUBJECT))
            && SiteAccess::forActor($user)->canUseMedia($media)
            && $this->owningPageAllows($user, $media)
            && $this->needsReview($user, $media));
    }

    public function delete(User $user, Media $media): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete', self::SUBJECT))
            && SiteAccess::forActor($user)->canUseMedia($media)
            && $this->owningPageAllows($user, $media)
            && ! $this->needsReview($user, $media);
    }

    public function deleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('delete_any', self::SUBJECT));
    }

    public function restore(User $user, Media $media): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore', self::SUBJECT))
            && SiteAccess::forActor($user)->canUseMedia($media)
            && $this->owningPageAllows($user, $media)
            && ! $this->needsReview($user, $media);
    }

    public function restoreAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('restore_any', self::SUBJECT));
    }

    public function forceDelete(User $user, Media $media): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete', self::SUBJECT))
            && SiteAccess::forActor($user)->canUseMedia($media)
            && $this->owningPageAllows($user, $media)
            && ! $this->needsReview($user, $media);
    }

    public function forceDeleteAny(User $user): bool
    {
        return resolve(UserAccess::class)->hasPermission($user, self::permission('force_delete_any', self::SUBJECT));
    }

    /**
     * Media attached to a page, or to one of its translations, changes what that
     * page shows, so changing or removing it needs the page policy's update
     * decision as well, which carries the page-type role restrictions. Whether
     * visitors see it, there or anywhere else on the site, is asked separately
     * (see {@see MediaReviewGuard}).
     */
    private function owningPageAllows(User $user, Media $media): bool
    {
        return $this->remember('media page', $user, $media, static function () use ($user, $media): bool {
            // A trashed page still carries its page-type restrictions.
            $media->loadMissing(['model' => fn (MorphTo $owner): MorphTo => $owner->withTrashed()]);
            $owner = $media->model;

            if ($owner instanceof Translation) {
                $owner->loadMissing(['translatable' => fn (MorphTo $page): MorphTo => $page->withTrashed()]);
                $owner = $owner->translatable;
            }

            return ! $owner instanceof Page || Gate::forUser($user)->allows('update', $owner->loadMissing(['blueprint', 'site']));
        });
    }

    private function needsReview(User $user, Media $media): bool
    {
        return $this->remember('media review', $user, $media, static fn (): bool => MediaReviewGuard::requiresReview($user, $media));
    }

    /**
     * Every button of a list asks the same of each file, so an answer is kept until something is written.
     *
     * @param  Closure(): bool  $resolve
     */
    private function remember(string $question, User $user, Media $media, Closure $resolve): bool
    {
        return $media->exists ? AccountQuestionMemo::remember($question, [$user], [(int) $media->getKey()], $resolve) : $resolve();
    }
}
