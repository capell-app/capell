<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\Properties\AssertRestoredPagePropertyValuesAreUniqueAction;
use Capell\Core\Exceptions\PageRestoreCancelledException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Closure;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class RestorePageCascadeRecordsAction
{
    use AsFake;
    use AsObject;

    /** @param Closure(Page): bool $restoreMember */
    public function handle(Page $page, Closure $restoreMember, bool $pageBatchesOnly = false): bool
    {
        try {
            // A page cannot be added, moved or deleted beneath these while they come back.
            return PageTreeLock::run($page->getConnection(), function () use ($page, $restoreMember, $pageBatchesOnly): bool {
                $current = $page->newQuery()->withTrashed()->whereKey($page->getKey())->lockForUpdate()->first();
                if (! $current instanceof Page || ! $current->trashed()) {
                    return false;
                }

                $page->setRawAttributes($current->getAttributes(), sync: true);
                $ids = CollectPageRestoreCascadeIdsAction::run($page, lockForUpdate: true);
                $members = $page->newQuery()->onlyTrashed()->whereKey($ids)->orderBy($page->getLftName())->lockForUpdate()->get();
                RestorePageTypesAction::run($members->pluck('blueprint_id'));
                if (! CanRestorePageMembersAction::run($members)) {
                    throw PageRestoreCancelledException::membersNotRestorable();
                }

                $recomputedIds = CollectPageRestoreCascadeIdsAction::run($page, lockForUpdate: true);
                if (array_diff($recomputedIds, $ids) !== [] || array_diff($ids, $recomputedIds) !== []) {
                    throw PageRestoreCancelledException::membersChanged();
                }

                AssertPageRestoreUrlsAvailableAction::run($members);
                $members->each(static fn (Page $member) => AssertRestoredPagePropertyValuesAreUniqueAction::run($member));
                RestorePageCascadeRelationsAction::run($page, $ids);

                // Keep model events, auditing and extension observers; standard relation work is batched above.
                foreach ($members as $member) {
                    RestorePageCascadeRelationsAction::make()->restoreAdditionalRelations($member);
                    if (! $restoreMember($member->is($page) ? $page : $member)) {
                        throw PageRestoreCancelledException::membersNotRestorable();
                    }
                }

                // Policies and listeners are normal application callbacks; re-read their persisted outcome.
                $currentMembers = $page->newQuery()->withTrashed()->whereKey($ids)->lockForUpdate()->get();
                if ($currentMembers->count() !== count($ids)
                    || $currentMembers->contains(fn (Page $member): bool => $member->trashed())
                    || ! CanRestorePageMembersAction::run($currentMembers)) {
                    throw PageRestoreCancelledException::membersNotRestorable();
                }

                PrunePageDeletionMembershipAction::run($page, $ids, pageBatchesOnly: $pageBatchesOnly);

                return true;
            });
        } catch (PageRestoreCancelledException) {
            return false;
        }
    }
}
