<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Contracts\CapturesRenderedModelIdentities;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Says which records changed after a stored render was started, so a stored
 * render that shows one of them is not used again.
 *
 * Each committed change takes the next number of one shared counter and writes
 * it against the changed record. A stored render keeps the number its request
 * opened with and the records it shows, and is current only while none of them
 * carries a higher number. A change therefore costs the same however many pages
 * show the record, and a render that read the old state before the change can
 * never pass for a current one, whenever it is stored.
 *
 * The numbers are read and written on the plain cache store: every server,
 * queue worker, port and command must see the same ones, with or without tags.
 *
 * @internal
 */
final class RenderedModelChangeLog
{
    /** Changed whenever a record that was out of public view may have come back. */
    private const string RETURNED = '*';

    private const string KEY_PREFIX = 'capell.cache.rendered-model-change.';

    /** Longer than any render takes, so a change outlives every entry built before it. */
    private const int RENDER_ALLOWANCE_SECONDS = 3600;

    private ?int $openedAt = null;

    private bool $serving = false;

    private ?CapturesRenderedModelIdentities $tracker = null;

    public function __construct(
        private readonly CapellCacheManager $cache,
        private readonly RetrievedModelRecorder $recorder,
    ) {}

    /**
     * A record is known by its table and key, so a class and the subclass that
     * replaces it, or its morph alias, are the same record.
     */
    public static function identity(string $table, int|string $key): string
    {
        return $table . ':' . $key;
    }

    public static function identityOf(Model $model): ?string
    {
        // A query that selects a few columns can leave the key out, and strict models throw when it is read.
        $key = $model->getAttributes()[$model->getKeyName()] ?? null;

        return is_int($key) || is_string($key) ? self::identity($model->getTable(), $key) : null;
    }

    public static function identityOfMorph(string $morphType, int|string $key): ?string
    {
        $modelClass = Relation::getMorphedModel($morphType) ?? $morphType;

        return is_a($modelClass, Model::class, true) ? self::identity((new $modelClass)->getTable(), $key) : null;
    }

    /**
     * Serve one public request, noting its opening number and every record it
     * loads. This starts before any content loads: a layout's widgets and their
     * records are read while the page is resolved, before its render is built,
     * and a change made in between must count as newer than what was read.
     *
     * A page rendered inside another request belongs to that request.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $serve
     * @return TResult
     */
    public function whileServing(Closure $serve): mixed
    {
        if ($this->serving) {
            return $serve();
        }

        $this->serving = true;
        $this->openedAt = $this->current();
        $this->recorder->start();
        $tracker = resolve(RenderedModelTracker::class);
        $this->tracker = $tracker instanceof CapturesRenderedModelIdentities ? $tracker : null;
        $this->tracker?->startCapturingIdentities();

        try {
            return $serve();
        } finally {
            $this->tracker?->stopCapturingIdentities();
            $this->tracker = null;
            $this->recorder->stop();
            $this->openedAt = null;
            $this->serving = false;
        }
    }

    /**
     * The number the request being served opened with, or null when it cannot
     * be read and nothing may be stored.
     */
    public function openedAt(): ?int
    {
        return $this->serving ? $this->openedAt : $this->current();
    }

    /**
     * Note the records a package took from its own cache, and declared, before
     * the render being built: they fired no `retrieved` event. A render inside
     * another adds nothing, as the outer one has noted them.
     */
    public function noteDeclaredRecords(): void
    {
        if ($this->tracker instanceof CapturesRenderedModelIdentities && $this->recorder->depth() === 1) {
            $this->recorder->includeIdentities($this->tracker->stopCapturingIdentities());
            $this->tracker->startCapturingIdentities();
        }
    }

    /**
     * Record a committed change. A translation or media file is part of the
     * record that owns it, including when it is new and no render names it yet.
     */
    public function record(Model $model, bool $mayHaveReturned = false): void
    {
        $identities = [self::identityOf($model), $this->ownerIdentity($model)];

        if ($mayHaveReturned) {
            $identities[] = self::RETURNED;
        }

        $this->write(array_values(array_unique(array_filter($identities, is_string(...)))));
    }

    /** @param list<string> $identities */
    public function changedSince(array $identities, int $openedAt): bool
    {
        $current = $this->current();

        if ($current === null) {
            return true;
        }

        if ($current === $openedAt) {
            return false;
        }

        $keys = array_map($this->key(...), [self::RETURNED, ...$identities]);

        try {
            foreach (Cache::store()->many($keys) as $changedAt) {
                if (is_numeric($changedAt) && (int) $changedAt > $openedAt) {
                    return true;
                }
            }
        } catch (Throwable $throwable) {
            report($throwable);

            return true;
        }

        return false;
    }

    private function current(): ?int
    {
        if (! $this->cache->storeIsAvailable()) {
            return null;
        }

        try {
            $current = Cache::store()->get($this->counterKey());

            return is_numeric($current) ? (int) $current : $this->cache->incrementSharedCounter($this->counterKey());
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }

    /** @param list<string> $identities */
    private function write(array $identities): void
    {
        if ($identities === [] || ! $this->cache->storeIsAvailable()) {
            return;
        }

        try {
            $changedAt = $this->cache->incrementSharedCounter($this->counterKey());
            Cache::store()->putMany(array_fill_keys(array_map($this->key(...), $identities), $changedAt), $this->lifetime());
        } catch (Throwable $throwable) {
            // The change itself is already committed; a cache that is down must not fail it.
            report($throwable);
        }
    }

    private function ownerIdentity(Model $model): ?string
    {
        [$type, $key] = match (true) {
            $model instanceof Translation => [$model->getAttributes()['translatable_type'] ?? null, $model->getAttributes()['translatable_id'] ?? null],
            $model instanceof Media => [$model->getAttributes()['model_type'] ?? null, $model->getAttributes()['model_id'] ?? null],
            default => [null, null],
        };

        return is_string($type) && (is_int($key) || is_string($key)) ? self::identityOfMorph($type, $key) : null;
    }

    /** Null keeps the number for good, as an entry stored without an expiry is. */
    private function lifetime(): ?int
    {
        $ttl = config('capell.cache_ttl', 60);

        return is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl + self::RENDER_ALLOWANCE_SECONDS : null;
    }

    private function counterKey(): string
    {
        return self::KEY_PREFIX . 'counter.' . $this->scope();
    }

    private function key(string $identity): string
    {
        return self::KEY_PREFIX . $this->scope() . '.' . hash('xxh128', $identity);
    }

    private function scope(): string
    {
        $tag = config('capell.cache_tag', 'capell-app');

        return is_string($tag) ? $tag : 'capell-app';
    }
}
