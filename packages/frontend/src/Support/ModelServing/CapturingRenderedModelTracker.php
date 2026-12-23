<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\ModelServing;

use Capell\Frontend\Contracts\CapturesRenderedModelIdentities;
use Capell\Frontend\Data\RenderedModelIdentitiesData;
use Capell\Frontend\Support\Cache\RetrievedModelRecorder;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Override;

/**
 * The default tracker: it keeps nothing for the request, and only collects what
 * loaders declare while a render is being captured. A model served from a cache
 * fires no `retrieved` event, so this is how a stored render learns it shows one.
 */
final class CapturingRenderedModelTracker implements CapturesRenderedModelIdentities
{
    /** @var list<array<string, array<string, string>>> */
    private array $captures = [];

    #[Override]
    public function track(Model $model): void
    {
        if ($this->captures === []) {
            return;
        }

        $visited = [];
        $this->collect($model, $visited);
    }

    #[Override]
    public function trackByClass(Model $model, string $modelClass): void
    {
        $key = $model->getAttributes()[$model->getKeyName()] ?? null;

        if (is_a($modelClass, Model::class, true) && (is_int($key) || is_string($key))) {
            $this->add($this->typeOf(new $modelClass), (string) $key);
        }
    }

    #[Override]
    public function tracked(string $modelType): int
    {
        return 0;
    }

    #[Override]
    public function startCapturingIdentities(): void
    {
        $this->captures[] = [];
    }

    #[Override]
    public function stopCapturingIdentities(): RenderedModelIdentitiesData
    {
        return new RenderedModelIdentitiesData(array_map(array_values(...), array_pop($this->captures) ?? []));
    }

    #[Override]
    public function trackIdentities(RenderedModelIdentitiesData $identities): void
    {
        foreach ($identities->keysByType as $modelType => $keys) {
            foreach ($keys as $key) {
                $this->add($modelType, $key);
            }
        }
    }

    /** @param array<int, true> $visited */
    private function collect(Model $model, array &$visited): void
    {
        if (isset($visited[spl_object_id($model)])) {
            return;
        }

        $visited[spl_object_id($model)] = true;
        // With its dates, which an identity does not carry.
        resolve(RetrievedModelRecorder::class)->retrieved($model);
        $key = $model->getAttributes()[$model->getKeyName()] ?? null;

        if (is_int($key) || is_string($key)) {
            $this->add($this->typeOf($model), (string) $key);
        }

        foreach ($model->getRelations() as $relation) {
            foreach ($relation instanceof Collection ? $relation->all() : [$relation] as $related) {
                if ($related instanceof Model) {
                    $this->collect($related, $visited);
                }
            }
        }
    }

    /** A package may show a model it never gave a morph alias. */
    private function typeOf(Model $model): string
    {
        try {
            return $model->getMorphClass();
        } catch (ClassMorphViolationException) {
            return $model::class;
        }
    }

    private function add(string $modelType, string $key): void
    {
        foreach (array_keys($this->captures) as $index) {
            $this->captures[$index][$modelType][$key] = $key;
        }
    }
}
