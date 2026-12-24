<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Frontend\Data\CacheInvalidationPlanData;
use Capell\Frontend\Data\CacheInvalidationRule;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Clears what shows any of several changed records, and clears each stored copy once although several of
 * them point to it.
 *
 * @internal
 */
final readonly class ChangedModelsClearing
{
    private const int MODELS_PER_CLEARING = 25;

    public function __construct(
        private CacheInvalidationExecutor $executor,
        private ChangedModelPlanner $planner,
        private PublicRenderDataCacheDependencyRegistry $publicRenderDataDependencies,
        private RenderedModelChangeLog $changes,
    ) {}

    /**
     * @param  list<CacheInvalidationRule>  $rules
     * @return list<CacheInvalidationRule>
     */
    public static function withoutRepeats(array $rules): array
    {
        $unique = [];

        foreach ($rules as $rule) {
            $uniqueKey = implode('|', [
                $rule->kind,
                $rule->cacheKey ?? '',
                $rule->modelType ?? '',
                (string) ($rule->modelId ?? ''),
                (string) ($rule->siteId ?? ''),
                (string) ($rule->languageId ?? ''),
            ]);

            $unique[$uniqueKey] = $rule;
        }

        return array_values($unique);
    }

    /** @param  list<Model>  $models */
    public function clear(array $models, CacheInvalidationRegistry $registry): void
    {
        // Each lock is held until its whole group is cleared, so a group stays small.
        foreach (array_chunk($models, self::MODELS_PER_CLEARING) as $group) {
            $this->publicRenderDataDependencies->invalidateMany($group, function (array $publicRules) use ($group, $registry): void {
                $this->executor->execute(new CacheInvalidationPlanData($this->rules($group, $publicRules, $registry)));
            });
        }

        $reachedDates = $this->changes->reportsDates()
            ? array_values(array_filter($models, RenderedModelChangeObserver::reachedDate(...)))
            : [];

        // Recorded again now that the caches a render reads from are cleared: one built in
        // between may hold the old copy they still had.
        $this->changes->recordMany($models, $reachedDates !== []);
        array_walk($reachedDates, static fn (Model $model) => RenderedModelChangeObserver::announceReachedDate($model));

        // The pre-change state has now been invalidated; a later change records its own.
        array_walk($models, static fn (Model $model) => resolve(PreChangeInvalidationSnapshots::class)->forget($model));
    }

    /**
     * The locks of these records are held here, so nothing in it may ask for one of them again.
     *
     * @param  list<Model>  $models
     * @param  list<CacheInvalidationRule>  $publicRules
     * @return list<CacheInvalidationRule>
     */
    private function rules(array $models, array $publicRules, CacheInvalidationRegistry $registry): array
    {
        $rules = $publicRules;

        try {
            foreach ($models as $model) {
                $rules = [...$rules, ...$this->planner->plan($model, $registry)->rules];
            }
        } catch (RuntimeException $runtimeException) {
            // A query that failed is a RuntimeException too, and work that is tried again must not carry on.
            ConcurrencyErrors::rethrow($runtimeException);

            return [CacheInvalidationRule::flushFrontendTag()];
        }

        return self::withoutRepeats($rules);
    }
}
