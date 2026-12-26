<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Frontend\Data\CacheInvalidationRule;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Persists the exact public render cache destinations touched by a model.
 *
 * @experimental
 */
final class PublicRenderDataCacheDependencyRegistry
{
    private const string CACHE_PREFIX = 'capell.frontend.public-render-dependencies:';

    /** A command or a save can wait for its turn. */
    private const int WAIT_SECONDS = 10;

    /** A visitor cannot: past this the page is built for them alone. */
    private const int VISIT_WAIT_SECONDS = 1;

    public function __construct(private readonly CapellCacheManager $cache) {}

    /**
     * Note that a stored render depends on this record, so that a change to the record clears it.
     *
     * Most visits find it noted already and take no lock. False means that nothing was noted, because
     * the record stayed busy or the cache store failed: the render can be shown, but must not be stored.
     *
     * A clearing can take the note away again before the render is stored. The change numbers the render
     * carries then keep it from being used once it is old, and the next visit notes it again.
     */
    public function register(PublicRenderDataCacheDependencyData $dependency, string $cacheKey): bool
    {
        if (in_array($cacheKey, $this->destinations($this->indexKey($dependency)), true)) {
            return true;
        }

        try {
            $this->withLock($dependency, function () use ($dependency, $cacheKey): void {
                $this->registerDestinationUnlocked($this->indexKey($dependency), $cacheKey);
            }, self::VISIT_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            return false;
        } catch (Throwable $throwable) {
            ConcurrencyErrors::rethrow($throwable);
            $this->reportOnceAMinute($throwable);

            return false;
        }

        return true;
    }

    /**
     * Note a render against every record it depends on, and stop at the first one that is busy.
     *
     * @param  list<PublicRenderDataCacheDependencyData>  $dependencies
     */
    public function registerAll(array $dependencies, string $cacheKey): bool
    {
        return array_all($dependencies, fn (PublicRenderDataCacheDependencyData $dependency): bool => $this->register($dependency, $cacheKey));
    }

    /** @param list<string> $surrogateKeys */
    public function registerStaticArtifact(PublicRenderDataCacheDependencyData $dependency, string $file, array $surrogateKeys = []): void
    {
        $this->withLock($dependency, function () use ($dependency, $file, $surrogateKeys): void {
            $this->registerDestinationUnlocked($this->staticIndexKey($dependency), $file);
            $this->registerSurrogateKeysUnlocked($dependency, $surrogateKeys);
        });
    }

    /**
     * @param  list<PublicRenderDataCacheDependencyData>  $dependencies
     * @param  list<string>  $surrogateKeys
     */
    public function writeStaticArtifact(array $dependencies, string $file, array $surrogateKeys, Closure $write): void
    {
        $unique = [];
        foreach ($dependencies as $dependency) {
            $unique[$dependency->identity()] = $dependency;
        }

        ksort($unique);
        $dependencies = array_values($unique);

        $this->withDependencyLocks($dependencies, 0, function () use ($dependencies, $file, $surrogateKeys, $write): void {
            foreach ($dependencies as $dependency) {
                $this->registerDestinationUnlocked($this->staticIndexKey($dependency), $file);
                $this->registerSurrogateKeysUnlocked($dependency, $surrogateKeys);
            }

            // Hold the same locks as invalidation until the file is on disk.
            $write();
        });
    }

    /** @return list<CacheInvalidationRule> */
    public function rulesFor(Model $model): array
    {
        return $this->withLock(PublicRenderDataCacheDependencyData::forModel($model), fn (): array => $this->rulesForUnlocked(PublicRenderDataCacheDependencyData::forModel($model)));
    }

    public function forget(Model $model): void
    {
        $dependency = PublicRenderDataCacheDependencyData::forModel($model);
        $this->withLock($dependency, function () use ($dependency): void {
            $this->cache->removeCacheKey($this->indexKey($dependency));
            $this->cache->removeCacheKey($this->staticIndexKey($dependency));
            $this->cache->removeCacheKey($this->surrogateIndexKey($dependency));
        });
    }

    /** Keep registration, invalidation, and index cleanup atomic. */
    public function invalidate(Model $model, Closure $callback): void
    {
        $this->invalidateMany([$model], $callback);
    }

    /**
     * @param  list<Model>  $models
     * @param  Closure(list<CacheInvalidationRule>): void  $callback
     */
    public function invalidateMany(array $models, Closure $callback): void
    {
        $dependencies = [];

        foreach ($models as $model) {
            $dependency = PublicRenderDataCacheDependencyData::forModel($model);
            $dependencies[$dependency->identity()] = $dependency;
        }

        // In the order a static export takes the same locks, so neither waits for the other for ever.
        ksort($dependencies);
        $dependencies = array_values($dependencies);

        $this->withDependencyLocks($dependencies, 0, fn () => $this->cache->clearingAtOnce(function () use ($dependencies, $callback): void {
            $callback(array_merge(...array_map($this->rulesForUnlocked(...), $dependencies)));

            foreach ($dependencies as $dependency) {
                $this->cache->removeCacheKey($this->indexKey($dependency));
                $this->cache->removeCacheKey($this->staticIndexKey($dependency));
                $this->cache->removeCacheKey($this->surrogateIndexKey($dependency));
            }
        }));
    }

    /** A store that cannot lock fails on every visit, and would fill the log. */
    private function reportOnceAMinute(Throwable $throwable): void
    {
        try {
            $isFirst = Cache::add(self::CACHE_PREFIX . 'reported:' . hash('sha256', $throwable::class), true, 60);
        } catch (Throwable) {
            $isFirst = true;
        }

        report_if($isFirst, $throwable);
    }

    private function indexKey(PublicRenderDataCacheDependencyData $dependency): string
    {
        return self::CACHE_PREFIX . hash('sha256', $dependency->identity());
    }

    private function staticIndexKey(PublicRenderDataCacheDependencyData $dependency): string
    {
        return self::CACHE_PREFIX . 'static:' . hash('sha256', $dependency->identity());
    }

    private function surrogateIndexKey(PublicRenderDataCacheDependencyData $dependency): string
    {
        return self::CACHE_PREFIX . 'surrogates:' . hash('sha256', $dependency->identity());
    }

    /** @return list<CacheInvalidationRule> */
    private function rulesForUnlocked(PublicRenderDataCacheDependencyData $dependency): array
    {
        $rules = array_values(array_map(
            static fn (mixed $cacheKey): CacheInvalidationRule => CacheInvalidationRule::forgetKey((string) $cacheKey),
            array_filter($this->destinations($this->indexKey($dependency)), static fn (mixed $cacheKey): bool => is_string($cacheKey) && $cacheKey !== ''),
        ));

        $staticFiles = $this->cache->getFreshFromCache($this->staticIndexKey($dependency));
        if (is_array($staticFiles)) {
            foreach ($staticFiles as $file) {
                if (is_string($file) && $file !== '') {
                    $rules[] = CacheInvalidationRule::staticArtifact($file);
                }
            }
        }

        $surrogateKeys = $this->cache->getFreshFromCache($this->surrogateIndexKey($dependency));
        if (is_array($surrogateKeys) && $surrogateKeys !== []) {
            $rules[] = CacheInvalidationRule::surrogateKeys(array_values(array_filter($surrogateKeys, static fn (mixed $key): bool => is_string($key) && $key !== '')));
        }

        return $rules;
    }

    /** @return array<array-key, mixed> */
    private function destinations(string $indexKey): array
    {
        $destinations = $this->cache->getFreshFromCache($indexKey);

        return is_array($destinations) ? $destinations : [];
    }

    private function registerDestinationUnlocked(string $indexKey, string $destination): void
    {
        $cacheKeys = $this->destinations($indexKey);

        if (! in_array($destination, $cacheKeys, true)) {
            $cacheKeys[] = $destination;
            $this->cache->setToCache($indexKey, $cacheKeys, 0);
        }
    }

    /** @param list<string> $surrogateKeys */
    private function registerSurrogateKeysUnlocked(PublicRenderDataCacheDependencyData $dependency, array $surrogateKeys): void
    {
        foreach (array_values(array_unique($surrogateKeys)) as $surrogateKey) {
            $this->registerDestinationUnlocked($this->surrogateIndexKey($dependency), $surrogateKey);
        }
    }

    /** @param list<PublicRenderDataCacheDependencyData> $dependencies */
    private function withDependencyLocks(array $dependencies, int $index, Closure $callback): mixed
    {
        if (! isset($dependencies[$index])) {
            return $callback();
        }

        return $this->withLock($dependencies[$index], fn (): mixed => $this->withDependencyLocks($dependencies, $index + 1, $callback));
    }

    private function withLock(PublicRenderDataCacheDependencyData $dependency, Closure $callback, int $waitSeconds = self::WAIT_SECONDS): mixed
    {
        return Cache::lock(
            'capell.frontend.public-render-dependency.' . hash('sha256', $dependency->identity()),
            30,
        )->block($waitSeconds, $callback);
    }
}
