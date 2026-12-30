<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Concerns\RestoresSoftDeletedRelations;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Url\RepeatedPageUrls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Restore the standard observer relations in two statements, regardless of subtree size. */
final class RestorePageCascadeRelationsAction
{
    use AsFake;
    use AsObject;
    use RestoresSoftDeletedRelations;

    /** @param list<int> $ids */
    public function handle(Page $page, array $ids): void
    {
        $pageUrls = RepeatedPageUrls::leaveOut(PageUrl::on($page->getConnectionName())->onlyTrashed()
            ->where('pageable_type', $page->getMorphClass())
            ->whereIn('pageable_id', $ids)
            ->get());
        PageUrl::on($page->getConnectionName())->onlyTrashed()
            ->whereKey($pageUrls->map(fn (PageUrl $pageUrl): int|string => $pageUrl->getKey())->all())
            ->restore();
        $this->restoreRelation(Relation::noConstraints(fn (): HasMany|MorphMany => $page->translations()), $ids, deletedWith: $page);
    }

    public function restoreAdditionalRelations(Page $page): void
    {
        $this->restoreSoftDeletedRelations($page, ['widgets', 'sections', 'assetAttachments']);
    }

    /**
     * @template TRelatedModel of Model
     *
     * @param  HasMany<TRelatedModel, Page>|MorphMany<TRelatedModel, Page>  $relation
     * @param  list<int>  $ids
     * @param  Page|null  $deletedWith  when given, only what went to the bin with its page comes back
     */
    private function restoreRelation(HasMany|MorphMany $relation, array $ids, ?Page $deletedWith = null): void
    {
        $query = $relation->getQuery()->whereIn($relation->getQualifiedForeignKeyName(), $ids);
        if ($relation instanceof MorphMany) {
            $query->where($relation->getMorphType(), $relation->getMorphClass());
        }

        if ($deletedWith instanceof Page) {
            // As with a file: what somebody removed before the page was deleted stays removed. The pages are
            // still in the bin here, so the time each was deleted is still stored.
            $query->whereExists($deletedWith->newQueryWithoutScopes()->toBase()
                ->selectRaw('1')
                ->whereColumn($deletedWith->getQualifiedKeyName(), $relation->getQualifiedForeignKeyName())
                ->whereColumn($deletedWith->qualifyColumn('deleted_at'), '<=', $relation->getRelated()->qualifyColumn('deleted_at')));
        }

        $this->restoreMediaOf((clone $query)->onlyTrashed());
        $query->onlyTrashed()->restore();
    }
}
