<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Frontend\Data\RenderedModelIdentitiesData;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Collects every record loaded while a public page is served, whatever its
 * class: a package needs to register nothing for a change to its own models to
 * be seen.
 *
 * Recordings nest, and a record belongs to every recording that is open.
 *
 * @internal
 */
final class RetrievedModelRecorder
{
    /** @var list<array{identities: array<string, true>, changesAt: int|null}> */
    private array $recordings = [];

    public function start(): void
    {
        $this->recordings[] = ['identities' => [], 'changesAt' => null];
    }

    /**
     * Everything loaded so far: a render also shows what its request loaded
     * before the render was built, which the outermost recording holds.
     *
     * @return array{identities: list<string>, changesAt: int|null}
     */
    public function stop(): array
    {
        $recording = array_pop($this->recordings) ?? ['identities' => [], 'changesAt' => null];
        $recording = $this->recordings[0] ?? $recording;

        return ['identities' => array_keys($recording['identities']), 'changesAt' => $recording['changesAt']];
    }

    /** How many recordings are open. */
    public function depth(): int
    {
        return count($this->recordings);
    }

    public function retrieved(Model $model): void
    {
        if ($this->recordings === []) {
            return;
        }

        $identity = RenderedModelChangeLog::identityOf($model);

        if ($identity !== null) {
            $this->add([$identity], $this->nextDate($model));
        }
    }

    /** Record models loaded before the recording started, with everything loaded on them. */
    public function include(?Model ...$models): void
    {
        $visited = [];

        foreach ($models as $model) {
            if ($model instanceof Model) {
                $this->includeWithRelations($model, $visited);
            }
        }
    }

    public function includeIdentities(RenderedModelIdentitiesData $identities): void
    {
        $known = [];

        foreach ($identities->keysByType as $modelType => $keys) {
            foreach ($keys as $key) {
                $known[] = RenderedModelChangeLog::identityOfMorph($modelType, $key);
            }
        }

        $this->add(array_values(array_filter($known, is_string(...))), null);
    }

    /** @param list<string> $identities */
    public function add(array $identities, ?int $changesAt): void
    {
        foreach (array_keys($this->recordings) as $index) {
            foreach ($identities as $identity) {
                $this->recordings[$index]['identities'][$identity] = true;
            }

            if ($changesAt !== null) {
                $this->recordings[$index]['changesAt'] = min($changesAt, $this->recordings[$index]['changesAt'] ?? $changesAt);
            }
        }
    }

    /** @param array<int, true> $visited */
    private function includeWithRelations(Model $model, array &$visited): void
    {
        if (isset($visited[spl_object_id($model)])) {
            return;
        }

        $visited[spl_object_id($model)] = true;
        $this->retrieved($model);

        foreach ($model->getRelations() as $relation) {
            foreach ($relation instanceof Collection ? $relation->all() : [$relation] as $related) {
                if ($related instanceof Model) {
                    $this->includeWithRelations($related, $visited);
                }
            }
        }
    }

    /** When the record next starts or stops showing, so a render holding it is not used past that moment. */
    private function nextDate(Model $model): ?int
    {
        $attributes = $model->getAttributes();
        $now = now()->getTimestamp();
        $next = null;

        foreach (['visible_from', 'visible_until'] as $column) {
            $timestamp = $this->timestamp($attributes[$column] ?? null);

            if ($timestamp !== null && $timestamp > $now) {
                $next = min($timestamp, $next ?? $timestamp);
            }
        }

        return $next;
    }

    private function timestamp(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        try {
            return is_string($value) ? Date::parse($value)->getTimestamp() : null;
        } catch (InvalidFormatException) {
            // Another package's column of the same name may hold anything; it must not stop the page.
            return null;
        }
    }
}
