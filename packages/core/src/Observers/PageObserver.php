<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Actions\AssertPageRestoreUrlsAvailableAction;
use Capell\Core\Actions\ContentGraph\PruneContentGraphEdgesAction;
use Capell\Core\Actions\ContentGraph\RebuildContentGraphForModelAction;
use Capell\Core\Actions\KeepPageBuiltFromBlocksAction;
use Capell\Core\Actions\Media\KeepPictureOnItsSiteAction;
use Capell\Core\Actions\Properties\AssertRestoredPagePropertyValuesAreUniqueAction;
use Capell\Core\Actions\Properties\ValidatePromotedPropertyValuesAction;
use Capell\Core\Actions\PrunePageDeletionMembershipAction;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Actions\SoftDeletePageUrlsAction;
use Capell\Core\Concerns\RestoresSoftDeletedRelations;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Url\RepeatedPageUrls;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PageObserver
{
    use RestoresSoftDeletedRelations;

    public function saving(Page $page): void
    {
        KeepPictureOnItsSiteAction::run($page);
    }

    public function creating(Page $page): void
    {
        if ($page->uuid === null || $page->uuid === '') {
            $page->uuid = Str::uuid()->toString();
        }

        if ($page->getAttribute('blueprint_id') === null) {
            $page->blueprint_id = Page::getDefaultType(null)?->getKey();
            throw_unless($page->blueprint_id !== null, InvalidArgumentException::class, 'Unable to create page without a type.');
        }

        if ($page->getAttribute('layout_id') === null) {
            $page->layout_id = Layout::query()->default()->value('id');
            throw_unless($page->layout_id !== null, InvalidArgumentException::class, 'Unable to create page without a layout.');
        }

        // A new page visitors would see is a publication; refuse it when this person's changes need review.
        PageReviewGuard::refuseUnreviewedChange($page, includingDescendants: false);

        ValidatePromotedPropertyValuesAction::run($page);
    }

    /**
     * Reject a changed promoted field that breaks its property's rules before
     * the row is written, rather than after, when the property is synced.
     */
    public function updating(Page $page): void
    {
        // A new parent rewrites the address of everything beneath the page; refuse before the row is written.
        if ($page->isDirty('parent_id')) {
            PageReviewGuard::refuseUnreviewedChange($page);
        }

        PageReviewGuard::refuseUnreviewedDates($page);

        ValidatePromotedPropertyValuesAction::run($page);
        KeepPageBuiltFromBlocksAction::run($page);
    }

    /**
     * Deleting a page deletes everything beneath it, so it is refused while a page visitors see needs review.
     */
    public function deleting(Page $page): void
    {
        PageReviewGuard::refuseUnreviewedChange($page);
    }

    public function updated(Page $page): void
    {
        if ($page->isDirty('parent_id')) {
            $this->updateUrl($page);
        }
    }

    public function deleted(Page $page): void
    {
        if ($page->isForceDeleting()) {
            PrunePageDeletionMembershipAction::run($page, [(int) $page->getKey()]);
            $page->pageUrls()->withTrashed()->forceDelete();
            // Translations are MorphMany — force-delete any soft-deleted rows too.
            $page->translations()->withTrashed()->forceDelete();
            // Otherwise Media counts its pictures as used for ever. In the trash it keeps them: it may come back.
            PruneContentGraphEdgesAction::run($page);
        } else {
            SoftDeletePageUrlsAction::run($page);
            // Cascade soft-delete to translations so PageObserver::restored()
            // can bring them back through the shared soft-delete relation
            // restore guard.
            $page->translations()->delete();
        }

        $page->loadMissing('site');
        $formData = $page->pullDeletionFormData();

        $page->getConnection()->afterCommit(function () use ($page, $formData): void {
            $this->clearCache();
            event(new PageDeleted($page, $formData));
        });
    }

    public function restoring(Page $page): void
    {
        PageReviewGuard::refuseUnreviewedChange($page, includingDescendants: false);

        if (! $page->isPageRestoreCascadePrepared()) {
            AssertRestoredPagePropertyValuesAreUniqueAction::run($page);
            $this->restoreTrashedAncestors($page);
            AssertPageRestoreUrlsAvailableAction::run(new Collection([$page]));
        }
    }

    public function restored(Page $page): void
    {
        if (! $page->isPageRestoreCascadePrepared()) {
            $page->getConnection()->transaction(function () use ($page): void {
                $pageUrls = RepeatedPageUrls::leaveOut($page->pageUrls()->onlyTrashed()->get());
                $page->pageUrls()->onlyTrashed()->whereKey($pageUrls->map(fn (PageUrl $pageUrl): int|string => $pageUrl->getKey())->all())->restore();
                $this->restoreSoftDeletedRelations($page, [
                    'translations',
                    'widgets',
                    'sections',
                    'assetAttachments',
                ]);
            });
        }

        $page->getConnection()->afterCommit(function () use ($page): void {
            $this->notifySaved($page, restored: true);
        });
    }

    public function saved(Page $page): void
    {
        // SoftDeletes saves each member before firing restored; notify once from restored.
        if ($page->isPageRestoreCascadePrepared()) {
            return;
        }

        $this->notifySaved($page);
    }

    private function notifySaved(Page $page, bool $restored = false): void
    {
        // Ordinary saves must record their state before another operation in the transaction uses it.
        $this->clearCache();
        event(new PageSaved($page, $restored ? ['_restored' => true] : []));

        defer(
            function () use ($page): void {
                $freshPage = Page::query()->find($page->getKey());

                if ($freshPage instanceof Page) {
                    RebuildContentGraphForModelAction::run($freshPage);
                }
            },
            'content-graph:' . $page::class . ':' . $page->getKey(),
            always: true,
        );
    }

    private function restoreTrashedAncestors(Page $page): void
    {
        $parentId = $page->parent_id;

        while ($parentId !== null) {
            $parent = Page::query()
                ->withTrashed()
                ->find($parentId);

            if (! $parent instanceof Page) {
                return;
            }

            if ($parent->trashed()) {
                $parent->restore();
            }

            $parentId = $parent->parent_id;
        }
    }

    private function clearCache(): void
    {
        CapellCoreHelper::flushCache([
            CacheEnum::FirstPageByTypeForSite,
            CacheEnum::RelationExists,
        ]);
    }

    private function updateUrl(Page $page): void
    {
        SetupPageUrlsAction::run($page);
    }
}
