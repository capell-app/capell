<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Models\DeletionBatchRecord;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageFamily;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Collect the recorded restore cascade, independently of author visibility.
 * Untracked legacy trash restores only explicitly selected pages and ancestors:
 * a deletion timestamp cannot establish membership of a cascade.
 * Locking also covers live candidates and requires the caller's transaction.
 */
final class CollectPageRestoreCascadeIdsAction
{
    use AsFake;
    use AsObject;

    /** @return list<int> */
    public function handle(Page $page, bool $lockForUpdate = false): array
    {
        // The parents decide who belongs together, so a page of another site is never restored with this one.
        $aboveIds = $lockForUpdate ? PageFamily::ancestorIds($page, lock: true) : null;
        $ancestors = $this->trashedAncestors($page, $aboveIds);
        $restoreRoots = [];
        $restoredIds = [];

        // Ancestor restoration can also restore siblings of the selected page.
        foreach ([$page, ...$ancestors] as $root) {
            if (! $root->trashed()) {
                return [];
            }

            $restoredIds[(int) $root->getKey()] = true;
            $restoreRoots[] = $root;
        }

        // Live ancestors and descendants can enter the cascade through a concurrent deletion, so all are locked.
        $lockedBeneath = $lockForUpdate ? $this->lockBeneath($restoreRoots) : [];
        $descendantsQuery = $page->newQuery()->onlyTrashed()->where(function (Builder $query) use ($restoreRoots, $lockedBeneath, $lockForUpdate): void {
            foreach ($restoreRoots as $root) {
                $query->orWhere(function (Builder $range) use ($root, $lockedBeneath, $lockForUpdate): void {
                    $lockForUpdate ? $range->whereKey($lockedBeneath[(int) $root->getKey()]) : $range->whereDescendantOf($root);
                    $range->whereIn($root->getQualifiedKeyName(), $this->batchMemberIdsQuery($root));
                });
            }
        });
        // Locking reads see current rows even when an ability check established an older transaction snapshot.
        if ($lockForUpdate) {
            $descendantsQuery->lockForUpdate();
        }

        $descendantIds = $descendantsQuery->toBase()->pluck($page->getKeyName());
        foreach ($descendantIds as $descendantId) {
            $restoredIds[(int) $descendantId] = true;
        }

        return array_keys($restoredIds);
    }

    /**
     * Collect exclusions without author visibility; the caller must hold the restore transaction.
     *
     * @param  list<int>  $restoredIds
     * @return list<int>
     */
    public function collectExcludedDescendantIds(Page $root, array $restoredIds): array
    {
        $ids = $root->newQuery()->onlyTrashed()
            ->whereKey(PageFamily::descendantIds($root, lock: true))->whereNotIn($root->getQualifiedKeyName(), $restoredIds)
            ->lockForUpdate()->toBase()->pluck($root->getKeyName())->all();

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * @param  list<int>|null  $lockedIds  the pages above when they are already locked, nearest first
     * @return list<Page> nearest first when locked
     */
    private function trashedAncestors(Page $page, ?array $lockedIds): array
    {
        if ($lockedIds === []) {
            return [];
        }

        if ($lockedIds === null) {
            return array_values($page->newQuery()->onlyTrashed()->whereAncestorOf($page)->get()->whereInstanceOf(Page::class)->all());
        }

        $order = array_flip($lockedIds);

        return array_values($page->newQuery()->withTrashed()->whereKey($lockedIds)->lockForUpdate()->get()
            ->whereInstanceOf(Page::class)
            ->filter(static fn (Page $ancestor): bool => $ancestor->trashed())
            ->sortBy(static fn (Page $ancestor): int => $order[(int) $ancestor->getKey()])
            ->all());
    }

    /**
     * Lock and list the pages beneath each root. Each root is above the one before it, so what was found
     * beneath the last one is reused.
     *
     * @param  list<Page>  $roots
     * @return array<int, list<int>>
     */
    private function lockBeneath(array $roots): array
    {
        $beneath = [];
        $known = [];

        foreach ($roots as $root) {
            $known = [...$known, ...PageFamily::descendantIds($root, lock: true, known: $known)];
            $beneath[(int) $root->getKey()] = $known;
            $known[] = (int) $root->getKey();
        }

        return $beneath;
    }

    /** @return Builder<DeletionBatchRecord> */
    private function batchMemberIdsQuery(Page $root): Builder
    {
        $records = DeletionBatchRecord::on($root->getConnectionName())
            ->where('model_type', $root::class)
            ->whereHas('batch', fn (Builder $batch): Builder => $batch->where('root_type', $root::class)->whereNull('restored_at'));
        $rootBatch = (clone $records)->select('deletion_batch_id')
            ->where('model_id', $root->getKey())->latest('id')->limit(1);
        // A later independent deletion supersedes membership in an older parent cascade.
        $latestRecords = (clone $records)->selectRaw('MAX(id)')->groupBy('model_id');

        return (clone $records)->select('model_id')
            ->where('deletion_batch_id', $rootBatch)
            ->whereIn('id', $latestRecords)
            ->whereHas('batch', fn (Builder $batch): Builder => $batch->whereNull('restored_at'));
    }
}
