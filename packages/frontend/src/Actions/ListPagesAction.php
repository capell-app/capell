<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use BackedEnum;
use Capell\Core\Actions\Translations\ConstrainToServedTranslationAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Scopes\LanguagesOrderScope;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Data\PageListingSpec;
use Capell\Frontend\Support\Cache\PageHydrator;
use Capell\Frontend\Support\Cache\PageListingCache;
use Capell\Frontend\Support\Loader\ListedPages;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @phpstan-type PageModel Model&Pageable<Model> */
final class ListPagesAction
{
    use AsFake;
    use AsObject;

    /** @return Collection<int, PageModel>|LengthAwarePaginator<int, PageModel> */
    public function handle(PageListingRequestData $request): Collection|LengthAwarePaginator
    {
        $limit = $request->limit;

        if ($request->withPagination && ($limit === null || $limit === 0)) {
            $limit = config('capell-frontend.pagination_limit', 10);
        }

        if ($request->withPagination && $limit === null) {
            $limit = 10;
        }

        $morphedModel = filled($request->morphModel)
            ? (Relation::getMorphedModel($request->morphModel) ?? $request->morphModel)
            : Page::class;

        if (! is_subclass_of($morphedModel, Model::class)
            || ! is_subclass_of($morphedModel, Pageable::class)
        ) {
            $model = Page::class;
        } else {
            /** @var class-string<PageModel> $model */
            $model = $morphedModel;
        }

        $ordering = $request->ordering;

        if (! $ordering instanceof PageOrderEnum && $model !== Page::class) {
            $ordering = $model::defaultOrdering();
        }

        $spec = PageListingSpec::fromRequest(
            request: $request,
            effectiveLimit: $limit,
            effectiveOrdering: $ordering,
        );

        $listedPages = resolve(ListedPages::class);
        // Closed pages leave before the list is cut, so it is still filled and its total is right.
        $idLoader = fn (): array => $listedPages->among($model, array_values($this->buildIdQuery(
            model: $model,
            language: $request->language,
            site: $request->site,
            page: $request->page,
            type: $request->type,
            ordering: $ordering,
            pageType: $request->pageType,
            pageGroup: $request->pageGroup instanceof BackedEnum
                ? (string) $request->pageGroup->value
                : $request->pageGroup,
            typeKey: $request->typeKey,
            optionalLanguage: $request->optionalLanguage,
            onlyListableTypes: $request->onlyListableTypes,
            modifyQuery: $request->modifyQuery,
        )->pluck('id')->map(fn ($id): int => (int) $id)->all()), $request->language, $request->withPagination ? null : $limit);

        $useCache = $request->canUseCache();
        $listingCache = resolve(PageListingCache::class);
        $variant = $useCache ? $listedPages->cacheVariant($request->site?->id) : null;

        // A list with page numbers stores every id and one without stores only its first few, so they never share an entry.
        if ($variant !== null && $request->withPagination) {
            $variant = ltrim($variant . '-paged', '-');
        }

        $allIds = $variant !== null ? $listingCache->getIds($spec, $idLoader, $variant) : $idLoader();

        if (! $request->withPagination && $limit !== null) {
            $allIds = array_slice($allIds, 0, $limit);
        }

        if ($request->withPagination) {
            return $this->paginate(
                ids: $allIds,
                model: $model,
                site: $request->site,
                language: $request->language,
                limit: (int) $limit,
                paginationPage: $request->paginationPage,
                paginationKey: $request->paginationKey,
                withParent: $request->withParent,
                withChildren: $request->withChildren,
                withChildrenCount: $request->withChildrenCount,
                withDate: $request->withDate,
                useCache: $useCache,
            );
        }

        $pages = resolve(PageHydrator::class)->hydrate(
            ids: $allIds,
            morphType: $model,
            site: $request->site,
            language: $request->language,
            withParent: $request->withParent,
            withChildren: $request->withChildren,
            withChildrenCount: $request->withChildrenCount,
            withDate: $request->withDate,
            useCache: $useCache,
        );
        $this->askWhetherTextIsHidden($pages);

        if ($useCache) {
            $this->trackModelOrCollection($pages);
        }

        return $pages;
    }

    /**
     * @param  class-string<PageModel>  $model
     * @param  array<int, int>  $ids
     * @return LengthAwarePaginator<int, PageModel>
     */
    private function paginate(
        array $ids,
        string $model,
        ?Site $site,
        Language $language,
        int $limit,
        ?int $paginationPage,
        string $paginationKey,
        bool $withParent,
        bool $withChildren,
        bool $withChildrenCount,
        bool $withDate,
        bool $useCache,
    ): LengthAwarePaginator {
        $totalCount = count($ids);
        $currentPage = max(1, $paginationPage ?? 1);
        $offset = ($currentPage - 1) * $limit;
        $pageIds = array_slice($ids, $offset, $limit);

        $items = resolve(PageHydrator::class)->hydrate(
            ids: $pageIds,
            morphType: $model,
            site: $site,
            language: $language,
            withParent: $withParent,
            withChildren: $withChildren,
            withChildrenCount: $withChildrenCount,
            withDate: $withDate,
            useCache: $useCache,
        );
        $this->askWhetherTextIsHidden($items);

        $paginator = new LengthAwarePaginator(
            items: $items,
            total: $totalCount,
            perPage: $limit,
            currentPage: $currentPage,
            options: ['pageName' => $paginationKey],
        );

        if ($useCache) {
            $this->trackModelOrCollection($paginator->getCollection());
        }

        return $paginator;
    }

    /**
     * @param  class-string<PageModel>  $model
     * @param  Pageable<Model>|null  $page
     * @param  Closure(Builder<Model>): void|null  $modifyQuery
     * @return Builder<Model>
     */
    private function buildIdQuery(
        string $model,
        Language $language,
        ?Site $site,
        ?Pageable $page,
        ?string $type,
        ?PageOrderEnum $ordering,
        ?string $pageType,
        ?string $pageGroup,
        ?string $typeKey,
        bool $optionalLanguage,
        bool $onlyListableTypes,
        ?Closure $modifyQuery,
    ): Builder {
        $languageIds = [$language->id];

        $relationOrQuery = match ($type) {
            'siblings' => $page?->siblings() ?? $model::query(),
            'children' => $page?->children() ?? $model::query(),
            default => $model::query(),
        };
        /** @var Builder<Model> $query */
        $query = $relationOrQuery instanceof Relation ? $relationOrQuery->getQuery() : $relationOrQuery;

        $query->publishedDate();

        $query->select($query->getModel()->getTable() . '.id');

        if ($optionalLanguage) {
            $query
                ->whereHas('translation', fn (BuilderContract $translationQuery): BuilderContract => LanguagesOrderScope::applyTo($translationQuery, $languageIds))
                ->whereHas(
                    'pageUrl',
                    fn (BuilderContract $urlQuery): BuilderContract => LanguagesOrderScope::applyTo($urlQuery->whereNull('type')->enabled(), $languageIds),
                );
        } else {
            // A language that falls back lists the pages it can serve from the fallback
            // chain; a page translated into the language is only listed through its own rows.
            ConstrainToServedTranslationAction::run(
                $query,
                $language,
                fn (BuilderContract $urlQuery, array $urlLanguageIds): BuilderContract => $urlQuery
                    ->whereNull('type')
                    ->enabled()
                    ->whereIn('language_id', $urlLanguageIds),
            );
        }

        $query
            ->whereHas(
                'blueprint',
                fn (BuilderContract $typeQuery) => $typeQuery
                    ->when($pageType, fn (BuilderContract $innerQuery) => $innerQuery->where('type', $pageType))
                    ->when($pageGroup !== null, fn (BuilderContract $innerQuery) => $innerQuery->where('group', $pageGroup))
                    ->when($typeKey, fn (BuilderContract $innerQuery) => $innerQuery->where('key', $typeKey))
                    ->enabled()
                    ->accessible()
                    ->when($onlyListableTypes, fn (BuilderContract $innerQuery) => $innerQuery->listable()),
            )
            ->tap(
                fn (BuilderContract $orderQuery) => match ($ordering) {
                    PageOrderEnum::Alphabetical => $this->callQueryScope($orderQuery, 'alphabetical', $language),
                    PageOrderEnum::Latest, null => $this->callQueryScope($orderQuery, 'publishedLatest'),
                    PageOrderEnum::Oldest => $this->callQueryScope($orderQuery, 'publishedOldest'),
                    PageOrderEnum::Default => $this->callQueryScope($orderQuery, 'ordered'),
                },
            );

        if ($site instanceof Site) {
            $query->where($query->getModel()->getTable() . '.site_id', $site->id);
        }

        if ($modifyQuery instanceof Closure) {
            $modifyQuery($query);
        }

        return $query;
    }

    private function callQueryScope(BuilderContract $query, string $scope, mixed ...$arguments): void
    {
        $callable = [$query, $scope];

        if (! is_callable($callable)) {
            return;
        }

        $callable(...$arguments);
    }

    /**
     * Asked while the list loads: a package may still query for its answer, which the
     * cards need again once the page renders and no query may run.
     *
     * @param  Collection<int, PageModel>  $pages
     */
    private function askWhetherTextIsHidden(Collection $pages): void
    {
        resolve(PublicPageTextRegistry::class)->areHidden(array_values($pages->all()));
    }

    /**
     * @param  Collection<int, PageModel>|SupportCollection<int, PageModel>|PageModel  $modelOrCollection
     */
    private function trackModelOrCollection(Collection|SupportCollection|Model $modelOrCollection): void
    {
        if ($modelOrCollection instanceof Collection) {
            $modelOrCollection->each(fn (Model $model) => resolve(RenderedModelTracker::class)->track($model));

            return;
        }

        resolve(RenderedModelTracker::class)->track($modelOrCollection);
    }
}
