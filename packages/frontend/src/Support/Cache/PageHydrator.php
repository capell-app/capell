<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Loader\ListedPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class PageHydrator
{
    public function __construct(private readonly PageModelCache $modelCache) {}

    /**
     * Resolve an ordered int[] of page IDs to a Collection<Page>, preserving order
     * and silently dropping IDs that resolve to null (deleted, unpublished, etc.).
     *
     * @param  int[]  $ids
     * @param  class-string<Model&Pageable<Model>>  $morphType
     * @return Collection<int, Model&Pageable<Model>>
     */
    public function hydrate(
        array $ids,
        string $morphType,
        ?Site $site,
        Language $language,
        bool $withParent = false,
        bool $withChildren = false,
        bool $withChildrenCount = false,
        bool $withDate = false,
        bool $withEvents = true,
        bool $useCache = true,
    ): Collection {
        if ($ids === []) {
            return new Collection;
        }

        $models = $this->modelCache->getMany(
            type: $morphType,
            ids: array_values($ids),
            site: $site,
            language: $language,
            withEvents: $withEvents,
            useCache: $useCache,
        );

        if ($withParent) {
            $this->injectParents($models, $site, $language, $withEvents, $useCache);
        }

        if ($withChildrenCount) {
            $this->loadChildrenCount($models, $site);
        }

        if ($withChildren) {
            $this->loadChildren($models, $site);
        }

        if ($withParent || $withChildren || $withChildrenCount) {
            resolve(ListedPages::class)->amongRelatives($models, $language, $withParent, $withChildren, $withChildrenCount);
        }

        if ($withDate) {
            $this->loadCreators($models);
        }

        return $models;
    }

    /**
     * @param  Collection<int, Model&Pageable<Model>>  $models
     */
    private function injectParents(
        Collection $models,
        ?Site $site,
        Language $language,
        bool $withEvents,
        bool $useCache,
    ): void {
        $models->each(function (Model $model) use ($site, $language, $withEvents, $useCache): void {
            $parentId = $model->getAttribute('parent_id');

            if ($parentId === null) {
                return;
            }

            $parent = $this->modelCache->get(
                type: Page::class,
                id: $parentId,
                site: $site,
                language: $language,
                withEvents: $withEvents,
                useCache: $useCache,
            );
            $model->setRelation('parent', $parent);

            $model->setRelation('ancestors', new Collection($parent instanceof Page ? [$parent] : []));
        });
    }

    /**
     * @param  Collection<int, Model&Pageable<Model>>  $models
     */
    private function loadChildrenCount(Collection $models, ?Site $site): void
    {
        $models->loadCount([
            'children' => function (Builder $query) use ($site): void {
                $query->publishedDate();

                if ($site instanceof Site) {
                    $query->where('site_id', $site->id);
                }
            },
        ]);
    }

    /**
     * @param  Collection<int, Model&Pageable<Model>>  $models
     */
    private function loadChildren(Collection $models, ?Site $site): void
    {
        $models->load([
            'children' => function (Relation $query) use ($site): void {
                $query->getQuery()->publishedDate();

                if ($site instanceof Site) {
                    $query->where('site_id', $site->id);
                }
            },
        ]);
    }

    /**
     * @param  Collection<int, Model&Pageable<Model>>  $models
     */
    private function loadCreators(Collection $models): void
    {
        $models->load('creator');
    }
}
