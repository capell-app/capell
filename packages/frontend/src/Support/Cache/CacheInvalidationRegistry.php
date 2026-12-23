<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Frontend\Data\CacheInvalidationPlanData;
use Capell\Frontend\Data\CacheInvalidationRule;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @api
 */
final class CacheInvalidationRegistry
{
    public function __construct(
        private readonly CacheInvalidationDependencyRegistry $dependencies,
        private readonly CacheInvalidationExecutor $executor,
        private readonly ChangedModelPlanner $planner,
        private readonly PublicRenderDataCacheDependencyRegistry $publicRenderDataDependencies,
    ) {
        foreach ($this->dependencies->allPatterns() as $pattern) {
            $this->executor->registerCacheInvalidationPattern($pattern);
        }
    }

    public function invalidateForModel(string $modelClass): void
    {
        $this->executor->execute($this->planForModel($modelClass));
    }

    /**
     * Clears what shows the record. A publishable record with nothing changed on
     * it is taken to have reached a date, as a scheduled clear passes it on.
     */
    public function invalidateChangedModel(Model $model): void
    {
        resolve(ChangedModelsClearing::class)->clear([$model], $this);
    }

    public function planForModel(string $modelClass): CacheInvalidationPlanData
    {
        $patterns = $this->dependencies->patternsFor($modelClass);
        $rules = [];

        foreach ($patterns as $pattern) {
            if (str_contains((string) $pattern, '*')) {
                $rules[] = CacheInvalidationRule::invalidatePattern((string) $pattern);

                continue;
            }

            if (is_string($pattern)) {
                $rules[] = CacheInvalidationRule::forgetKey($pattern);
            }
        }

        return new CacheInvalidationPlanData($rules);
    }

    public function planForChangedModel(Model $model): CacheInvalidationPlanData
    {
        try {
            $plan = $this->planner->plan($model, $this);

            return new CacheInvalidationPlanData(ChangedModelsClearing::withoutRepeats([
                ...$this->publicRenderDataDependencies->rulesFor($model),
                ...$plan->rules,
            ]));
        } catch (RuntimeException $runtimeException) {
            ConcurrencyErrors::rethrow($runtimeException);

            return new CacheInvalidationPlanData([CacheInvalidationRule::flushFrontendTag()]);
        }
    }

    /**
     * Declares through Core's cache dependency registry, which packages can also
     * call directly without depending on Frontend.
     *
     * @param  string|array<string>  $cachePatterns
     */
    public function registerDependency(string $modelClass, string|array $cachePatterns): void
    {
        $this->dependencies->register($modelClass, $cachePatterns);
    }
}
