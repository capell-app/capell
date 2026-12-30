<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

use BackedEnum;
use Capell\Core\Data\Cache\CacheRuntimeDiagnosticsData;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Closure;
use DateInterval;
use DateTimeInterface;
use Error;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use LogicException;
use RuntimeException;
use Throwable;

final class CapellCacheManager
{
    private const int SAMPLED_KEY_LIMIT = 8;

    private const int TELEMETRY_TTL_SECONDS = 86400;

    /** How often a request that waits for a slow value looks whether it is ready. */
    private const int LATE_WAIT_MILLISECONDS = 250;

    /** Five years: `add` is atomic on every store only when it is given an expiry. */
    private const int SHARED_COUNTER_TTL_SECONDS = 157_680_000;

    /**
     * In-memory, per-request cache to avoid repeated backend calls for the
     * same cache key during a single request lifecycle.
     *
     * Stored values follow the same sentinel convention as the backend store
     * (i.e. the sentinel string represents a persisted null).
     *
     * @var array<string, mixed>
     */
    protected array $localCache = [];

    /** @var array<string, true> */
    private array $cacheInvalidationPatterns = [];

    /** @var array<string, int> */
    private array $cacheInvalidationPatternGenerations = [];

    /**
     * The namespace generation read for the current operation. It lives and dies with
     * the local cache: the Octane reset and the queue worker's per-job reset both
     * flush it, so a long-lived process re-reads the generation another process moved.
     * Keyed by the generation key, so a changed cache tag never reuses another's number.
     *
     * @var array<string, int>
     */
    private array $cacheNamespaceGenerations = [];

    /**
     * Whether a database cache table on its own connection exists, probed once per
     * operation. The runtime schema state only knows the default connection.
     *
     * @var array<string, bool>
     */
    private array $separateConnectionCacheTables = [];

    /**
     * Keys cleared in a save that is still open. The store keeps the old copy until the commit, so this
     * process must not read it.
     *
     * @var array<string, true>
     */
    private array $keysClearedInSave = [];

    private bool $clearsAtOnce = false;

    private bool $ignoresStoredCopies = false;

    private int $cacheHitCount = 0;

    private int $cacheMissCount = 0;

    private int $cacheFillCount = 0;

    private int $cacheBackendFailureCount = 0;

    /**
     * Counts increments that ran without the coordination lock they wanted,
     * because acquiring it failed. See withCacheIncrementLock().
     */
    private int $unlockedCacheIncrementCount = 0;

    /** @var list<string> */
    private array $sampledKeyHashes = [];

    public function __construct()
    {
        app()->terminating(fn () => $this->persistRuntimeDiagnostics());
    }

    /**
     * @param  (Closure(mixed): bool)|null  $accepts  Whether a stored value may still be used. A refused one is
     *                                                built again as a missing one is: once, while others wait.
     * @param  int|null  $waitSeconds  How long to wait for another request that is resolving the same value before
     *                                 one of those waiting may resolve it too. The others wait for whichever is
     *                                 ready first. Null keeps all of them waiting for that request.
     */
    public function rememberCache(
        string|BackedEnum $key,
        Closure $callback,
        Closure|DateTimeInterface|DateInterval|int|null $ttl = null,
        ?Closure $accepts = null,
        ?int $waitSeconds = null,
    ): mixed {
        if (config('capell.disable_cache') === true) {
            return $callback();
        }

        if ($key instanceof BackedEnum) {
            $key = (string) $key->value;
        }

        $normalizedKey = $this->normalizeCacheKey($key);

        $cache = $this->getCacheInstance();
        $sentinel = $this->getCacheSentinel();

        // Check per-request in-memory cache first to avoid repeated DB queries
        if (array_key_exists($normalizedKey, $this->localCache)
            && $this->accepted($this->localCache[$normalizedKey], $sentinel, $accepts)) {
            $cached = $this->localCache[$normalizedKey];

            $this->recordCacheRead($key, $cached !== null);

            return $cached === $sentinel ? null : $cached;
        }

        if ($this->mustNotRead($normalizedKey)) {
            $this->recordCacheRead($key, false);

            return $this->resolveUncached($normalizedKey, $callback, $sentinel);
        }

        try {
            $value = $this->storedCopy($cache, $normalizedKey);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            $this->cacheMissCount++;
            $this->sampleCacheKey($key);

            return $this->resolveUncached($normalizedKey, $callback, $sentinel);
        }

        if (! $this->accepted($value, $sentinel, $accepts)) {
            $value = null;
        }

        // Store raw backend value in local cache (use sentinel for persisted null)
        $this->localCache[$normalizedKey] = $value;

        if ($value === $sentinel) {
            $this->recordCacheRead($key, true);

            return null;
        }

        if ($value !== null) {
            $this->recordCacheRead($key, true);

            return $value;
        }

        $this->recordCacheRead($key, false);

        // What is read during a save may be undone, and storing it would lock the key until the save ends.
        if ($this->isSaving()) {
            return $this->resolveUncached($normalizedKey, $callback, $sentinel);
        }

        $ttl = $this->getCacheTtl($ttl);

        if ($this->isCacheSaveDisabledForKey($key)) {
            unset($this->localCache[$normalizedKey]);
            $resolved = $callback();
            $this->cacheFillCount++;

            return $resolved;
        }

        $value = $this->rememberCacheMiss($cache, $normalizedKey, $callback, $ttl, $sentinel, $accepts, $waitSeconds);

        // Keep local cache in sync with backend save (use sentinel for null)
        $this->localCache[$normalizedKey] = $value ?? $sentinel;

        return $value;
    }

    public function getFromCache(string $key): mixed
    {
        $normalizedKey = $this->normalizeCacheKey($key);
        $sentinel = $this->getCacheSentinel();

        if (array_key_exists($normalizedKey, $this->localCache)) {
            $cached = $this->localCache[$normalizedKey];

            $this->recordCacheRead($key, $cached !== null);

            return $cached === $sentinel ? null : $cached;
        }

        if ($this->mustNotRead($normalizedKey)) {
            $this->recordCacheRead($key, false);

            return null;
        }

        $cache = $this->getCacheInstance();
        try {
            $value = $this->storedCopy($cache, $normalizedKey);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            $this->recordCacheRead($key, false);

            return null;
        }

        if ($value !== null) {
            $this->localCache[$normalizedKey] = $value;
        }

        $this->recordCacheRead($key, $value !== null);

        return $value === $sentinel ? null : $value;
    }

    /** Read through the backend, bypassing this manager's per-process cache. */
    public function getFreshFromCache(string $key): mixed
    {
        unset($this->localCache[$this->normalizeCacheKey($key)]);

        return $this->getFromCache($key);
    }

    public function setToCache(string $key, mixed $value, Closure|DateTimeInterface|DateInterval|int|null $ttl = null): void
    {
        if ($this->isCacheSaveDisabledForKey($key)) {
            return;
        }

        $normalizedKey = $this->normalizeCacheKey($key);
        $sentinel = $this->getCacheSentinel();
        $ttl = $this->getCacheTtl($ttl);

        if ($this->isSaving()) {
            $this->keysClearedInSave[$normalizedKey] = true;
            $this->afterSave()->once('cache.key:' . $key, fn () => $this->writeToStore($key, $value, $ttl), AfterSaveStep::Forget);
        } elseif (! $this->ignoresStoredCopies) {
            $this->writeToStore($key, $value, $ttl);
        }

        // Sync local cache
        $this->localCache[$normalizedKey] = $value ?? $sentinel;
    }

    public function cacheExists(string $key): bool
    {
        $normalizedKey = $this->normalizeCacheKey($key);
        $sentinel = $this->getCacheSentinel();

        if (array_key_exists($normalizedKey, $this->localCache)) {
            $cached = $this->localCache[$normalizedKey];

            $this->recordCacheRead($key, $cached !== null);

            return $cached !== null && $cached !== $sentinel;
        }

        if ($this->mustNotRead($normalizedKey)) {
            $this->recordCacheRead($key, false);

            return false;
        }

        $cache = $this->getCacheInstance();
        try {
            $value = $this->storedCopy($cache, $normalizedKey);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            $this->recordCacheRead($key, false);

            return false;
        }

        if ($value !== null) {
            $this->localCache[$normalizedKey] = $value;
        }

        $this->recordCacheRead($key, $value !== null);

        return $value !== null && $value !== $sentinel;
    }

    public function removeCacheKey(string $key): void
    {
        $normalizedKey = $this->normalizeCacheKey($key);

        unset($this->localCache[$normalizedKey]);

        if ($this->isSaving()) {
            $this->keysClearedInSave[$normalizedKey] = true;
            $this->afterSave()->once('cache.key:' . $key, function () use ($key): void {
                $this->getCacheInstance()->forget($this->normalizeCacheKey($key));
            }, AfterSaveStep::Forget);

            return;
        }

        $this->getCacheInstance()->forget($normalizedKey);
    }

    /** @internal Lifecycle activation only; ordinary invalidation remains best-effort. */
    public function removeCacheKeyOrFail(string $key): void
    {
        $normalizedKey = $this->normalizeCacheKey($key);
        $cache = $this->getCacheInstance();
        $existed = $cache->has($normalizedKey);

        // A concurrent writer may repopulate the key after removal; a re-read cannot prove deletion failed.
        unset($this->localCache[$normalizedKey]);
        if ($existed && ! $cache->forget($normalizedKey)) {
            throw new RuntimeException(__('capell-core::runtime-refresh.cache_key_removal_failed', ['key' => $key]));
        }
    }

    /** Bulk invalidation is origin-wide: every port shares tags and generations. */
    public function flushCache(): void
    {
        if ($this->isSaving()) {
            $this->flushLocalCache();
            $this->cacheNamespaceGenerations[$this->cacheNamespaceGenerationKey()] = $this->generationOfThisSave();
            $this->afterSave()->once('cache.all', $this->flushStore(...), AfterSaveStep::Forget);

            return;
        }

        $this->flushStore();
    }

    /**
     * Clear at once although a save is open or its work is being done, for a clearing that must happen while
     * the caller holds a lock of its own.
     *
     * @internal
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $clear
     * @return TResult
     */
    public function clearingAtOnce(Closure $clear): mixed
    {
        $before = $this->clearsAtOnce;
        $this->clearsAtOnce = true;

        try {
            return $clear();
        } finally {
            $this->clearsAtOnce = $before;
        }
    }

    /**
     * Neither use nor store copies while this runs: a save is committed whose caches are not cleared yet.
     *
     * @internal
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $serve
     * @return TResult
     */
    public function withoutStoredCopies(Closure $serve): mixed
    {
        $before = $this->ignoresStoredCopies;
        $this->ignoresStoredCopies = true;
        $this->flushLocalCache();

        try {
            return $serve();
        } finally {
            $this->ignoresStoredCopies = $before;
            $this->flushLocalCache();
        }
    }

    /** @internal */
    public function ignoresStoredCopies(): bool
    {
        return $this->ignoresStoredCopies;
    }

    /** @internal The save is committed and cleared, or undone: nothing it read or cleared counts any more. */
    public function forgetSave(): void
    {
        $this->keysClearedInSave = [];
        $this->flushLocalCache();
    }

    /** Privacy repair must fence every old entry before recording completion. */
    public function flushCacheOrFail(): void
    {
        $key = $this->cacheNamespaceGenerationKey();
        $rotate = function () use ($key): int {
            $cache = Cache::store();
            $previous = (int) $cache->get($key, 0);
            throw_unless(
                $previous >= 0 && $previous < PHP_INT_MAX,
                RuntimeException::class,
                __('capell-core::runtime-refresh.cache_namespace_rotation_failed'),
            );
            $generation = $cache->increment($key);

            if (! is_int($generation)) {
                $generation = $previous + 1;
                throw_unless(
                    $cache->forever($key, $generation),
                    RuntimeException::class,
                    __('capell-core::runtime-refresh.cache_namespace_rotation_failed'),
                );
            }

            throw_unless(
                $generation > $previous && (int) $cache->get($key, 0) === $generation,
                RuntimeException::class,
                __('capell-core::runtime-refresh.cache_namespace_rotation_failed'),
            );

            return $generation;
        };

        // Unlike ordinary invalidation, lock failures must not fall back to an
        // unlocked write, nor retry a callback whose backend operation failed.
        $generation = $this->cacheStoreHasAtomicIncrement()
            ? $rotate()
            : Cache::lock('capell.cache.increment.' . hash('sha256', 'raw:' . $key), 10)->block(5, $rotate);

        $this->flushLocalCache();
        $this->cacheNamespaceGenerations[$key] = $generation;
    }

    /** @internal */
    public function flushLocalCache(): void
    {
        $this->localCache = [];
        $this->cacheInvalidationPatternGenerations = [];
        $this->cacheNamespaceGenerations = [];
        $this->separateConnectionCacheTables = [];
    }

    public function flushRuntimeState(): void
    {
        $this->persistRuntimeDiagnostics();
        $this->flushLocalCache();
        $this->cacheHitCount = 0;
        $this->cacheMissCount = 0;
        $this->cacheFillCount = 0;
        $this->cacheBackendFailureCount = 0;
        $this->unlockedCacheIncrementCount = 0;
        $this->sampledKeyHashes = [];
    }

    public function runtimeDiagnostics(): CacheRuntimeDiagnosticsData
    {
        $storeName = $this->configuredCacheStoreName();

        $driver = config(sprintf('cache.stores.%s.driver', $storeName));

        $persisted = $this->persistedRuntimeDiagnostics();

        return new CacheRuntimeDiagnosticsData(
            enabled: config('capell.disable_cache') !== true,
            backendReachable: $this->cacheBackendIsReachable(),
            store: $storeName,
            driver: is_string($driver) && $driver !== '' ? $driver : 'unknown',
            hitCount: $persisted['hits'] + $this->cacheHitCount,
            missCount: $persisted['misses'] + $this->cacheMissCount,
            fillCount: $persisted['fills'] + $this->cacheFillCount,
            backendFailureCount: $persisted['backend_failures'] + $this->cacheBackendFailureCount,
            unlockedIncrementCount: $persisted['unlocked_increments'] + $this->unlockedCacheIncrementCount,
            sampledKeyHashes: array_values(array_slice(array_unique([
                ...$persisted['sampled_key_hashes'],
                ...$this->sampledKeyHashes,
            ]), 0, self::SAMPLED_KEY_LIMIT)),
        );
    }

    public function registerCacheInvalidationPattern(string $pattern): void
    {
        if ($pattern !== '' && str_contains($pattern, '*')) {
            $this->cacheInvalidationPatterns[$pattern] = true;
        }
    }

    public function invalidateCachePattern(string $pattern): void
    {
        $this->registerCacheInvalidationPattern($pattern);

        if (! isset($this->cacheInvalidationPatterns[$pattern])) {
            return;
        }

        if ($this->isSaving()) {
            $this->localCache = [];
            $this->cacheInvalidationPatternGenerations[$pattern] = $this->generationOfThisSave();
            $this->afterSave()->once('cache.pattern:' . $pattern, fn () => $this->raisePatternGeneration($pattern), AfterSaveStep::Forget);

            return;
        }

        $this->raisePatternGeneration($pattern);
    }

    public function incrementCacheKey(string $key): int
    {
        $normalizedKey = $this->normalizeCacheKey($key);

        unset($this->localCache[$normalizedKey]);

        if ($this->isSaving()) {
            $this->afterSave()->once('cache.counter:' . $key, fn (): int => $this->raiseCounter($this->normalizeCacheKey($key)), AfterSaveStep::Forget);

            return $this->localCache[$normalizedKey] = $this->generationOfThisSave();
        }

        return $this->raiseCounter($normalizedKey);
    }

    /** @internal Whether the configured store can be used yet: its table may not be installed. */
    public function storeIsAvailable(): bool
    {
        return $this->configuredCacheStoreIsAvailable();
    }

    /**
     * Take the next number of a counter that every server, process, port and
     * command shares. A counter that was lost starts again from the clock, in
     * microseconds, so it never returns to a number it has already given out.
     *
     * @internal
     */
    public function incrementSharedCounter(string $key): int
    {
        return $this->withCacheIncrementLock('raw:' . $key, function () use ($key): int {
            $cache = Cache::store();
            $clock = (int) (microtime(true) * 1_000_000);
            $cache->add($key, $clock, self::SHARED_COUNTER_TTL_SECONDS);
            $incremented = $cache->increment($key);

            if (is_int($incremented)) {
                return $incremented;
            }

            // The counter was dropped in between: the clock is past every number given out.
            $cache->put($key, $clock, self::SHARED_COUNTER_TTL_SECONDS);

            return $clock;
        });
    }

    private function flushStore(): void
    {
        $this->flushLocalCache();
        $store = Cache::store();

        // Prefer to flush using tags when available on the concrete store
        // instance. We use method_exists to keep this check dynamic so static
        // analysis cannot resolve it to a constant and raise unreachable code
        // warnings.
        try {
            $store->tags(config('capell.cache_tag', 'capell-app'))->flush();

            return;
        } catch (Throwable $throwable) {
            ConcurrencyErrors::rethrow($throwable);
            // Fall back to clear below.
        }

        $this->bumpCacheNamespaceGeneration();
    }

    private function raiseCounter(string $normalizedKey): int
    {
        $cache = $this->getCacheInstance();

        return $this->withCacheIncrementLock(
            'normalized:' . $normalizedKey,
            fn (): int => $this->incrementRepositoryKey($cache, $normalizedKey),
        );
    }

    private function raisePatternGeneration(string $pattern): void
    {
        $generation = $this->incrementRawCacheKey($this->cacheInvalidationPatternGenerationKey($pattern));
        $this->localCache = [];
        $this->cacheInvalidationPatternGenerations[$pattern] = $generation;
    }

    private function writeToStore(string $key, mixed $value, DateTimeInterface|DateInterval|int $ttl): void
    {
        try {
            $this->saveToCache($this->getCacheInstance(), $this->normalizeCacheKey($key), $value, $ttl, $this->getCacheSentinel());
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
        }
    }

    private function afterSave(): AfterSave
    {
        return resolve(AfterSave::class);
    }

    private function isSaving(): bool
    {
        return ! $this->clearsAtOnce && $this->afterSave()->isWaiting();
    }

    private function mustNotRead(string $normalizedKey): bool
    {
        return $this->ignoresStoredCopies || isset($this->keysClearedInSave[$normalizedKey]);
    }

    /** A number no stored copy was ever made under, so that nothing old is found before the counter is raised. */
    private function generationOfThisSave(): int
    {
        return -random_int(1, PHP_INT_MAX);
    }

    /** @param (Closure(mixed): bool)|null $accepts */
    private function accepted(mixed $value, string $sentinel, ?Closure $accepts): bool
    {
        return ! $accepts instanceof Closure || $value === null || $value === $sentinel || $accepts($value);
    }

    private function rememberCacheMiss(
        CacheRepository $cache,
        string $normalizedKey,
        Closure $callback,
        DateTimeInterface|DateInterval|int $ttl,
        string $sentinel,
        ?Closure $accepts = null,
        ?int $waitSeconds = null,
    ): mixed {
        $callbackStarted = false;
        $lockSeconds = max(1, (int) config('capell.cache_lock_seconds', 30));
        $longestWaitSeconds = max(
            $lockSeconds + 1,
            (int) config('capell.cache_lock_wait_seconds', 10),
        );
        $waitsUntil = now()->addSeconds($longestWaitSeconds);
        $lockName = 'capell.cache.remember.' . $normalizedKey;

        $resolve = function () use ($cache, $normalizedKey, $callback, $ttl, $sentinel, $accepts, &$callbackStarted): mixed {
            $cached = $this->usableCopy($cache, $normalizedKey, $sentinel, $accepts);

            if ($cached !== null) {
                return $cached === $sentinel ? null : $cached;
            }

            $callbackStarted = true;

            return $this->resolveAndStore($cache, $normalizedKey, $callback, $ttl, $sentinel);
        };

        try {
            try {
                return Cache::lock($lockName, $lockSeconds)->block($waitSeconds ?? $longestWaitSeconds, $resolve);
            } catch (LockTimeoutException $lockTimeoutException) {
                throw_if($callbackStarted || $waitSeconds === null, $lockTimeoutException);
            }

            // Two requests at most resolve a slow value at a time, and the rest wait for either of them.
            while (now()->lessThan($waitsUntil)) {
                $cached = $this->usableCopy($cache, $normalizedKey, $sentinel, $accepts);

                if ($cached !== null) {
                    return $cached === $sentinel ? null : $cached;
                }

                foreach ([$lockName, $lockName . '.late'] as $name) {
                    $lock = Cache::lock($name, $lockSeconds);

                    if ($lock->get()) {
                        try {
                            return $resolve();
                        } finally {
                            $lock->release();
                        }
                    }
                }

                Sleep::for(self::LATE_WAIT_MILLISECONDS)->milliseconds();
            }
        } catch (Throwable $throwable) {
            throw_if($callbackStarted, $throwable);
            ConcurrencyErrors::rethrow($throwable);

            // A request that waited in vain says nothing about the store.
            if (! $throwable instanceof LockTimeoutException) {
                $this->cacheBackendFailureCount++;
            }
        }

        try {
            $cached = $this->usableCopy($cache, $normalizedKey, $sentinel, $accepts);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            $cached = null;
        }

        if ($cached !== null) {
            return $cached === $sentinel ? null : $cached;
        }

        return $this->resolveAndStore($cache, $normalizedKey, $callback, $ttl, $sentinel);
    }

    /**
     * The stored copy that may be used, or null when there is none. A stored null is the sentinel.
     *
     * @param  (Closure(mixed): bool)|null  $accepts
     */
    private function usableCopy(CacheRepository $cache, string $normalizedKey, string $sentinel, ?Closure $accepts): mixed
    {
        $cached = $this->storedCopy($cache, $normalizedKey);

        return $this->accepted($cached, $sentinel, $accepts) ? $cached : null;
    }

    /** What the store holds, or null when it holds nothing this process can use: that is cleared, to be built again. */
    private function storedCopy(CacheRepository $cache, string $normalizedKey): mixed
    {
        $stored = $cache->get($normalizedKey);
        $value = StoredRecords::unpack($stored);

        if ($value === null && $stored !== null) {
            $cache->forget($normalizedKey);
        }

        return $value;
    }

    private function resolveAndStore(CacheRepository $cache, string $normalizedKey, Closure $callback, DateTimeInterface|DateInterval|int $ttl, string $sentinel): mixed
    {
        $resolved = $callback();
        $this->cacheFillCount++;

        try {
            $this->saveToCache($cache, $normalizedKey, $resolved, $ttl, $sentinel);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
        }

        return $resolved;
    }

    private function getCacheInstance(): CacheRepository
    {
        if (! $this->configuredCacheStoreIsAvailable()) {
            return new Repository(new ArrayStore);
        }

        return Cache::supportsTags()
            ? Cache::tags(config('capell.cache_tag', 'capell-app'))
            : Cache::store();
    }

    private function configuredCacheStoreIsAvailable(): bool
    {
        $storeName = config('cache.default');

        if (! is_string($storeName) || $storeName === '') {
            return true;
        }

        $driver = config(sprintf('cache.stores.%s.driver', $storeName));

        if ($driver !== 'database') {
            return true;
        }

        $table = config(sprintf('cache.stores.%s.table', $storeName), 'cache');

        if (! is_string($table) || $table === '') {
            return true;
        }

        $connection = config(sprintf('cache.stores.%s.connection', $storeName));

        if (is_string($connection) && $connection !== '' && $connection !== config('database.default')) {
            return $this->separateConnectionCacheTables[$connection . '.' . $table] ??= $this->cacheTableExists($connection, $table);
        }

        return resolve(RuntimeSchemaState::class)->hasTable($table);
    }

    private function cacheTableExists(string $connection, string $table): bool
    {
        try {
            return Schema::connection($connection)->hasTable($table);
        } catch (Throwable) {
            // Unknown is treated as absent: the in-memory store holds no retained entries.
            return false;
        }
    }

    private function getCacheSentinel(): string
    {
        return '__capell_null__';
    }

    private function getCacheTtl(Closure|DateTimeInterface|DateInterval|int|null $ttl = null): DateTimeInterface|DateInterval|int
    {
        if ($ttl instanceof Closure) {
            $ttl = $ttl();
        }

        if ($ttl === null) {
            return config('capell.cache_ttl', 60);
        }

        return $ttl;
    }

    private function saveToCache(CacheRepository $cache, string $key, mixed $value, DateTimeInterface|DateInterval|int $ttl, string $sentinel): void
    {
        $value = StoredRecords::pack($value);

        if ($ttl === 0) { // 0 indicates forever storage when explicitly provided as int
            $cache->forever($key, $value ?? $sentinel);

            return;
        }

        $expiresAt = $ttl instanceof DateInterval
            ? now()->add($ttl)
            : $ttl; // int or DateTimeInterface

        $cache->put($key, $value ?? $sentinel, $expiresAt);
    }

    /**
     * Normalize cache key to fit storage constraints.
     * Always hash keys using sha256 for consistency and backend safety.
     */
    private function normalizeCacheKey(string $key): string
    {
        // Hash long/complex keys to ensure backend compatibility (indexes, length,
        // allowed characters) and keep a consistent fixed-length key.
        $patternGenerations = [];

        foreach (array_keys($this->cacheInvalidationPatterns) as $pattern) {
            if ($this->cacheKeyMatchesPattern($key, $pattern)) {
                $patternGenerations[$pattern] = $this->cacheInvalidationPatternGeneration($pattern);
            }
        }

        return hash('sha256', serialize([
            $this->hostFingerprint(),
            $this->cacheNamespaceGeneration(),
            $patternGenerations,
            $key,
        ]));
    }

    private function cacheKeyMatchesPattern(string $key, string $pattern): bool
    {
        return preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/', $key) === 1;
    }

    /**
     * Short, stable discriminator for the host this process believes it is
     * serving (from `app.url`), folded into every cache key so a shared
     * backend (e.g. Redis) cannot return one host's cached value for
     * another's request when several hosts/apps share the store. Mirrors
     * App\Support\AppHostInvariant::configuredHostFingerprint() in the
     * consuming app, without depending on it — Core has no dependency on
     * app-layer classes. Standard ports retain the existing fingerprint;
     * non-standard request origins need separate entries for origin-bound HTML.
     */
    private function hostFingerprint(): string
    {
        $url = (string) config('app.url');
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $host = $url;
        }

        $host = rtrim(strtolower(trim($host)), '.');

        $host .= CacheOrigin::discriminator();

        return substr(hash('xxh128', $host), 0, 8);
    }

    private function cacheInvalidationPatternGeneration(string $pattern): int
    {
        if (! $this->configuredCacheStoreIsAvailable()) {
            return 0;
        }

        if (array_key_exists($pattern, $this->cacheInvalidationPatternGenerations)) {
            return $this->cacheInvalidationPatternGenerations[$pattern];
        }

        try {
            $generation = (int) Cache::store()->get($this->cacheInvalidationPatternGenerationKey($pattern), 0);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            // Generation zero can still contain entries retained by invalidation.
            throw $throwable;
        }

        $this->cacheInvalidationPatternGenerations[$pattern] = $generation;

        return $generation;
    }

    // Generation keys intentionally omit the origin discriminator: safe
    // over-invalidation across ports prevents stale content after bulk purges.
    private function cacheInvalidationPatternGenerationKey(string $pattern): string
    {
        return 'capell.cache.pattern-generation.' . hash('sha256', $pattern);
    }

    private function cacheNamespaceGeneration(): int
    {
        if (! $this->configuredCacheStoreIsAvailable()) {
            return 0;
        }

        $key = $this->cacheNamespaceGenerationKey();

        if (array_key_exists($key, $this->cacheNamespaceGenerations)) {
            return $this->cacheNamespaceGenerations[$key];
        }

        try {
            $generation = (int) Cache::store()->get($key, 0);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;
            // Privacy repair retains old entries; an unknown namespace must fail closed.
            throw $throwable;
        }

        $this->cacheNamespaceGenerations[$key] = $generation;

        return $generation;
    }

    private function bumpCacheNamespaceGeneration(): void
    {
        $this->flushLocalCache();
        if (! $this->configuredCacheStoreIsAvailable()) {
            return;
        }

        $key = $this->cacheNamespaceGenerationKey();
        $this->cacheNamespaceGenerations[$key] = $this->incrementRawCacheKey($key);
    }

    private function cacheNamespaceGenerationKey(): string
    {
        return 'capell.cache.generation.' . config('capell.cache_tag', 'capell-app');
    }

    private function incrementRawCacheKey(string $key): int
    {
        return $this->withCacheIncrementLock(
            'raw:' . $key,
            fn (): int => $this->incrementStoreKey($key),
        );
    }

    /**
     * Determine whether saving to cache is disabled for a given key.
     * Uses config('capell.disable_cache_save_keys'), which may be:
     *  - array of exact strings
     *  - array of regex patterns (prefixed and suffixed with '/')
     *  - array of wildcards using '*' (e.g., 'page-*')
     */
    private function isCacheSaveDisabledForKey(string $key): bool
    {
        $rules = config('capell.disable_cache_save_keys', []);

        // A config file that a site published before holds the text of the environment as it stands there.
        if (is_string($rules)) {
            $rules = array_map(trim(...), explode(',', $rules));
        }

        if (! is_array($rules) || $rules === []) {
            return false;
        }

        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            if ($rule === '') {
                continue;
            }

            // Regex rule: '/pattern/'
            if ($rule[0] === '/' && str_ends_with($rule, '/')) {
                if (@preg_match($rule, $key) === 1) {
                    return true;
                }

                continue;
            }

            if (str_contains($rule, '*')) {
                $pattern = '/^' . str_replace('\*', '.*', preg_quote($rule, '/')) . '$/';
                if (preg_match($pattern, $key) === 1) {
                    return true;
                }

                continue;
            }

            // Exact match
            if ($key === $rule) {
                return true;
            }
        }

        return false;
    }

    private function incrementRepositoryKey(CacheRepository $cache, string $key): int
    {
        // Without an expiry two people counting for the first time could both start from nothing.
        $cache->add($key, 0, self::SHARED_COUNTER_TTL_SECONDS);
        $incremented = $cache->increment($key);

        if (is_int($incremented)) {
            return $incremented;
        }

        $fallback = ((int) $cache->get($key, 0)) + 1;
        $this->saveToCache($cache, $key, $fallback, 0, $this->getCacheSentinel());

        return $fallback;
    }

    private function incrementStoreKey(string $key): int
    {
        $cache = Cache::store();
        // Without an expiry two people counting for the first time could both start from nothing.
        $cache->add($key, 0, self::SHARED_COUNTER_TTL_SECONDS);

        $incremented = $cache->increment($key);

        if (is_int($incremented)) {
            return $incremented;
        }

        $fallback = ((int) $cache->get($key, 0)) + 1;
        $cache->forever($key, $fallback);

        return $fallback;
    }

    /**
     * Serialise a non-atomic increment behind a cache lock.
     *
     * Stores without an atomic increment (file) read, change and write
     * the counter, so two concurrent bumps can collapse into one. The lock closes
     * that window.
     *
     * When the lock cannot be taken the increment still runs, unlocked: a lost
     * generation bump degrades cache freshness, which is preferable to failing the
     * request that triggered it. That degradation is silent by nature, though, so
     * it is logged and counted here — a rising unlocked-increment rate means the
     * lock backend is unhealthy and cache invalidation can no longer be trusted.
     */
    private function withCacheIncrementLock(string $key, Closure $callback): int
    {
        // The database store locks the counter's own row while it raises it. A cache lock on top would stay
        // locked until the surrounding save is committed, so people saving at once would wait for each other,
        // and a deadlock found while waiting would be taken for a missing lock although the save was undone.
        if ($this->cacheStoreHasAtomicIncrement() || $this->cacheStoreLocksCounterRows()) {
            return $callback();
        }

        try {
            return Cache::lock('capell.cache.increment.' . hash('sha256', $key), 10)
                ->block(5, $callback);
        } catch (Throwable $throwable) {
            // The database has undone the save already: counting on would write the rest of it on its own.
            ConcurrencyErrors::rethrow($throwable);

            // Unlike the read and write paths, a LogicException is not rethrown
            // here: a store without lock support raises BadMethodCallException,
            // which is exactly the degraded case this fallback exists for.
            $this->unlockedCacheIncrementCount++;

            Log::warning('Capell cache increment ran unlocked after lock acquisition failed.', [
                'key_hash' => substr(hash('sha256', $key), 0, 16),
                'store' => $this->configuredCacheStoreName(),
                'exception' => $throwable::class,
                'reason' => $throwable->getMessage(),
            ]);

            return $callback();
        }
    }

    private function configuredCacheStoreName(): string
    {
        $storeName = config('cache.default');

        return is_string($storeName) && $storeName !== '' ? $storeName : 'default';
    }

    private function cacheStoreHasAtomicIncrement(): bool
    {
        return in_array($this->configuredCacheStoreDriver(), ['redis', 'memcached', 'dynamodb'], true);
    }

    /** SQLite has no row locks, so two people counting there still need the cache lock. */
    private function cacheStoreLocksCounterRows(): bool
    {
        if ($this->configuredCacheStoreDriver() !== 'database') {
            return false;
        }

        // A new application sets the connection to null, for the default one. A default passed to config() is not used for null.
        $named = config(sprintf('cache.stores.%s.connection', $this->configuredCacheStoreName()));
        $connection = is_string($named) ? $named : config('database.default');

        return is_string($connection) && config(sprintf('database.connections.%s.driver', $connection)) !== 'sqlite';
    }

    private function configuredCacheStoreDriver(): ?string
    {
        $storeName = config('cache.default');
        $driver = is_string($storeName) && $storeName !== '' ? config(sprintf('cache.stores.%s.driver', $storeName)) : null;

        return is_string($driver) ? $driver : null;
    }

    private function resolveUncached(string $normalizedKey, Closure $callback, string $sentinel): mixed
    {
        $resolved = $callback();
        $this->cacheFillCount++;
        $this->localCache[$normalizedKey] = $resolved ?? $sentinel;

        return $resolved;
    }

    private function recordCacheRead(string $key, bool $hit): void
    {
        if ($hit) {
            $this->cacheHitCount++;
        } else {
            $this->cacheMissCount++;
        }

        $this->sampleCacheKey($key);
    }

    private function sampleCacheKey(string $key): void
    {
        if (count($this->sampledKeyHashes) >= self::SAMPLED_KEY_LIMIT) {
            return;
        }

        $hash = substr(hash('sha256', $key), 0, 16);

        if (! in_array($hash, $this->sampledKeyHashes, true)) {
            $this->sampledKeyHashes[] = $hash;
        }
    }

    private function cacheBackendIsReachable(): bool
    {
        if (! $this->configuredCacheStoreIsAvailable()) {
            return false;
        }

        $key = 'capell.cache.health.' . bin2hex(random_bytes(8));
        try {
            $cache = Cache::store();

            if (! $cache->put($key, 'reachable', 10)) {
                return false;
            }

            if ($cache->get($key) !== 'reachable') {
                return false;
            }

            return $cache->forget($key);
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
            $this->cacheBackendFailureCount++;

            return false;
        }
    }

    private function rethrowUnlessCacheFailure(Throwable $throwable): void
    {
        ConcurrencyErrors::rethrow($throwable);
        throw_if($throwable instanceof Error || $throwable instanceof LogicException, $throwable);
    }

    private function persistRuntimeDiagnostics(): void
    {
        if ($this->cacheHitCount === 0
            && $this->cacheMissCount === 0
            && $this->cacheFillCount === 0
            && $this->cacheBackendFailureCount === 0
            && $this->unlockedCacheIncrementCount === 0
            && $this->sampledKeyHashes === []) {
            return;
        }

        try {
            $cache = Cache::store();

            foreach ($this->runtimeDiagnosticCounters() as $name => $value) {
                if ($value === 0) {
                    continue;
                }

                $key = $this->runtimeDiagnosticKey($name);
                $cache->add($key, 0, self::TELEMETRY_TTL_SECONDS);
                $cache->increment($key, $value);
            }

            $samplesKey = $this->runtimeDiagnosticKey('sampled_key_hashes');
            $samples = $cache->get($samplesKey, []);
            $samples = is_array($samples) ? $samples : [];
            $cache->put(
                $samplesKey,
                array_values(array_slice(array_unique([...$samples, ...$this->sampledKeyHashes]), 0, self::SAMPLED_KEY_LIMIT)),
                self::TELEMETRY_TTL_SECONDS,
            );
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);
        }
    }

    /** @return array{hits: int, misses: int, fills: int, backend_failures: int, unlocked_increments: int} */
    private function runtimeDiagnosticCounters(): array
    {
        return [
            'hits' => $this->cacheHitCount,
            'misses' => $this->cacheMissCount,
            'fills' => $this->cacheFillCount,
            'backend_failures' => $this->cacheBackendFailureCount,
            'unlocked_increments' => $this->unlockedCacheIncrementCount,
        ];
    }

    /** @return array{hits: int, misses: int, fills: int, backend_failures: int, unlocked_increments: int, sampled_key_hashes: list<string>} */
    private function persistedRuntimeDiagnostics(): array
    {
        try {
            $cache = Cache::store();
            $samples = $cache->get($this->runtimeDiagnosticKey('sampled_key_hashes'), []);

            return [
                'hits' => (int) $cache->get($this->runtimeDiagnosticKey('hits'), 0),
                'misses' => (int) $cache->get($this->runtimeDiagnosticKey('misses'), 0),
                'fills' => (int) $cache->get($this->runtimeDiagnosticKey('fills'), 0),
                'backend_failures' => (int) $cache->get($this->runtimeDiagnosticKey('backend_failures'), 0),
                'unlocked_increments' => (int) $cache->get($this->runtimeDiagnosticKey('unlocked_increments'), 0),
                'sampled_key_hashes' => is_array($samples)
                    ? array_values(array_filter($samples, is_string(...)))
                    : [],
            ];
        } catch (Throwable $throwable) {
            $this->rethrowUnlessCacheFailure($throwable);

            return [
                'hits' => 0,
                'misses' => 0,
                'fills' => 0,
                'backend_failures' => 0,
                'unlocked_increments' => 0,
                'sampled_key_hashes' => [],
            ];
        }
    }

    private function runtimeDiagnosticKey(string $metric): string
    {
        return 'capell.cache.runtime.' . $metric;
    }
}
