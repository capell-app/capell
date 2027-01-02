<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Frontend\Data\CacheInvalidationPlanData;
use Capell\Frontend\Data\CacheInvalidationRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Works out what a changed record shows on. It takes no lock, so it can be asked while the record's own lock
 * is held.
 *
 * @internal
 */
final readonly class ChangedModelPlanner
{
    public function __construct(
        private TranslationCacheDependencyRegistry $translationDependencies,
    ) {}

    /** Throws when the content graph is larger than the configured bounds. */
    public function plan(Model $model, CacheInvalidationRegistry $registry): CacheInvalidationPlanData
    {
        if ($model instanceof Page) {
            return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats($this->pageRulesWithDependents($model)));
        }

        if ($model instanceof Translation) {
            return $this->planForTranslation($model, $registry);
        }

        if ($model instanceof Media && $this->isSiteLogoMedia($model)) {
            return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats([
                ...$registry->planForModel(Site::class)->rules,
                ...$registry->planForModel(Page::class)->rules,
            ]));
        }

        $classRules = $registry->planForModel($model::class)->rules;
        $pageRules = $this->dependentPages($model::class, (int) $model->getKey())
            ->flatMap(fn (Page $page): array => resolve(PageCacheInvalidator::class)->planForPage($page)->rules)
            ->values()
            ->all();

        return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats([
            ...$classRules,
            ...$pageRules,
        ]));
    }

    /**
     * The changed translation's language now, and the languages it was in before the
     * change, recorded before it was written.
     *
     * @return list<int>
     */
    private function translationLanguageIds(Translation $translation): array
    {
        return array_values(array_unique([
            (int) $translation->getAttribute('language_id'),
            ...resolve(PreChangeInvalidationSnapshots::class)->languages($translation),
        ]));
    }

    /** Whether every page of a site can show the file: its logo, or a picture that the site names from its Media. */
    private function isSiteLogoMedia(Media $media): bool
    {
        if ($media->model_type === resolve(Site::class)->getMorphClass()
            && in_array($media->collection_name, [
                MediaCollectionEnum::Logo->value,
                MediaCollectionEnum::LogoInverted->value,
            ], true)) {
            return true;
        }

        return PictureInMedia::isNamedByItsSite($media);
    }

    private function planForTranslation(Translation $translation, CacheInvalidationRegistry $registry): CacheInvalidationPlanData
    {
        $roots = $this->translationDependencies->roots($translation);

        if ($roots !== []) {
            $rules = [];

            // The changed row may no longer be among its owner's translations (deleted, or
            // moved to another language), so its languages reach the owner's plan directly.
            $changedLanguageIds = $this->translationLanguageIds($translation);

            foreach ($roots as $root) {
                $rules = [...$rules, ...$this->rulesForRoot($root, $registry, $changedLanguageIds)];
            }

            return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats($rules));
        }

        $classRules = $registry->planForModel($translation::class)->rules;
        $pageRules = $this->dependentPages($translation::class, (int) $translation->getKey())
            ->flatMap(fn (Page $page): array => resolve(PageCacheInvalidator::class)->planForPage($page)->rules)
            ->values()
            ->all();

        return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats([
            ...$classRules,
            ...$pageRules,
        ]));
    }

    /**
     * @param  list<int>  $changedLanguageIds
     * @return list<CacheInvalidationRule>
     */
    private function rulesForRoot(Model $root, CacheInvalidationRegistry $registry, array $changedLanguageIds = []): array
    {
        if ($root instanceof Pageable) {
            return $this->pageRulesWithDependents($root, $changedLanguageIds);
        }

        if ($root instanceof Site) {
            return [CacheInvalidationRule::flushFrontendTag()];
        }

        if ($root instanceof Media && $this->isSiteLogoMedia($root)) {
            return ChangedModelsClearing::withoutRepeats([
                ...$registry->planForModel(Site::class)->rules,
                ...$registry->planForModel(Page::class)->rules,
            ]);
        }

        $classRules = $registry->planForModel($root::class)->rules;
        $pageRules = $this->dependentPages($root::class, (int) $root->getKey())
            ->flatMap(fn (Page $page): array => resolve(PageCacheInvalidator::class)->planForPage($page)->rules)
            ->values()
            ->all();

        return [...$classRules, ...$pageRules];
    }

    /**
     * @param  list<int>  $changedLanguageIds
     * @return list<CacheInvalidationRule>
     */
    private function pageRulesWithDependents(Model&Pageable $page, array $changedLanguageIds = []): array
    {
        $ownRules = resolve(PageCacheInvalidator::class)->planForPage($page, $changedLanguageIds)->rules;
        $dependentRules = $this->dependentPages($page::class, (int) $page->getKey())
            ->reject(fn (Page $dependentPage): bool => $dependentPage::class === $page::class
                && (int) $dependentPage->getKey() === (int) $page->getKey())
            ->flatMap(fn (Page $dependentPage): array => resolve(PageCacheInvalidator::class)->planForPage($dependentPage)->rules)
            ->values()
            ->all();

        return [
            ...$ownRules,
            ...$dependentRules,
        ];
    }

    /**
     * @return EloquentCollection<int, Page>
     */
    private function dependentPages(string $targetType, int $targetId): EloquentCollection
    {
        $pageIds = [];
        $frontier = [[$targetType, $targetId]];
        $visited = [];
        $visitedCount = 0;
        $edgeCount = 0;
        $maxDepth = max(1, (int) config('capell-frontend.cache_invalidation.graph_max_depth', 20));
        $maxNodes = max(1, (int) config('capell-frontend.cache_invalidation.graph_max_nodes', 5000));
        $maxEdges = max(1, (int) config('capell-frontend.cache_invalidation.graph_max_edges', 10000));

        for ($depth = 0; $frontier !== []; $depth++) {
            throw_if($depth >= $maxDepth, RuntimeException::class, 'Content graph invalidation exceeded its maximum traversal depth.');

            $targetsByType = [];

            foreach ($frontier as [$type, $id]) {
                $node = sprintf('%s:%d', $type, $id);

                if (isset($visited[$node])) {
                    continue;
                }

                $visited[$node] = true;
                $visitedCount++;

                throw_if($visitedCount > $maxNodes, RuntimeException::class, 'Content graph invalidation exceeded its maximum node count.');

                $targetsByType[$type][] = $id;
            }

            $nextFrontier = [];

            foreach ($targetsByType as $type => $ids) {
                ContentGraphEdge::query()
                    ->where('target_type', $type)
                    ->whereIn('target_id', array_values(array_unique($ids)))
                    ->get(['source_type', 'source_id'])
                    ->each(function (ContentGraphEdge $edge) use (&$pageIds, &$nextFrontier, &$edgeCount, $maxEdges): void {
                        $edgeCount++;

                        throw_if($edgeCount > $maxEdges, RuntimeException::class, 'Content graph invalidation exceeded its maximum edge count.');

                        if ($edge->source_type === Page::class) {
                            $pageIds[] = $edge->source_id;

                            return;
                        }

                        $nextFrontier[] = [$edge->source_type, $edge->source_id];
                    });
            }

            $frontier = $nextFrontier;
        }

        return Page::query()
            ->with('translations')
            ->whereIn('id', array_values(array_unique($pageIds)))
            ->get();
    }
}
