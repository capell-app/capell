<?php

declare(strict_types=1);

use Capell\Core\Enums\AssetComponentEnum;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\CapellCoreManager;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;

afterEach(function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
        'capell.disable_cache_save_keys' => [],
        'capell.cache_tag' => 'capell-app',
        'capell.cache_lock_wait_seconds' => 10,
        'capell.cache_path' => base_path('bootstrap/cache/capell'),
    ]);

    Cache::flush();
});

it('enables the core cache by default', function (): void {
    $config = require dirname(__DIR__, 3) . '/config/capell.php';

    expect($config['disable_cache'])->toBeFalse();
});

it('reuses a persisted cache value after the request cache is flushed', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    $manager = resolve(CapellCacheManager::class);
    $callbackRuns = 0;

    $first = $manager->rememberCache('cache-hit-contract', function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'cached-value';
    });

    $manager->flushLocalCache();

    $second = $manager->rememberCache('cache-hit-contract', function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'unexpected-miss';
    });

    expect($first)->toBe('cached-value')
        ->and($second)->toBe('cached-value')
        ->and($callbackRuns)->toBe(1);
});

it('can fill a cache key after a read-only miss probe', function (string $probe): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);

    $manager = resolve(CapellCacheManager::class);
    $manager->{$probe}('missing-then-filled');

    $callbackRuns = 0;

    $value = $manager->rememberCache('missing-then-filled', function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'filled';
    });

    expect($value)->toBe('filled')
        ->and($callbackRuns)->toBe(1)
        ->and($manager->getFromCache('missing-then-filled'))->toBe('filled');
})->with(['getFromCache', 'cacheExists']);

it('fills a cold cache once when two visitors ask at the same moment', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    $firstVisitor = new Fiber(fn (): mixed => (new CapellCacheManager)->rememberCache('single-fill-contract', function (): string {
        Fiber::suspend();

        return 'filled by the first visitor';
    }));

    Sleep::fake();
    Sleep::whenFakingSleep(static function () use ($firstVisitor): void {
        if ($firstVisitor->isSuspended()) {
            $firstVisitor->resume();
        }
    });

    try {
        $firstVisitor->start();

        $value = (new CapellCacheManager)->rememberCache('single-fill-contract', fn (): string => 'filled by the second visitor');

        expect($value)->toBe('filled by the first visitor')
            ->and($firstVisitor->isTerminated())->toBeTrue();
    } finally {
        if ($firstVisitor->isSuspended()) {
            $firstVisitor->resume();
        }

        Sleep::fake(false);
    }
});

it('waits for the lease of an unfinished fill to end before filling', function (): void {
    config([
        'cache.default' => 'array',
        'capell.cache_lock_seconds' => 2,
        'capell.cache_lock_wait_seconds' => 1,
    ]);
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);

    $value = null;
    $waitedMilliseconds = null;

    try {
        // The outer fill is still under way, and holds the lease, while the inner one asks for the same key.
        (new CapellCacheManager)->rememberCache('contended-fill', function () use (&$value, &$waitedMilliseconds): string {
            $asked = now();
            $value = (new CapellCacheManager)->rememberCache('contended-fill', function () use ($asked, &$waitedMilliseconds): string {
                $waitedMilliseconds = $asked->diffInMilliseconds(now());

                return 'filled-after-lease';
            });

            return 'unfinished';
        });
    } finally {
        Sleep::fake(false);
    }

    expect($value)->toBe('filled-after-lease')
        ->and($waitedMilliseconds)->toBeGreaterThanOrEqual(2000);
});

it('reports safe runtime cache activity and backend reachability', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    $manager = resolve(CapellCacheManager::class);

    $manager->rememberCache('customer:alice@example.test', fn (): string => 'cached');
    $manager->flushLocalCache();
    $manager->rememberCache('customer:alice@example.test', fn (): string => 'unexpected');

    $diagnostics = $manager->runtimeDiagnostics();

    expect($diagnostics->enabled)->toBeTrue()
        ->and($diagnostics->backendReachable)->toBeTrue()
        ->and($diagnostics->store)->toBe('array')
        ->and($diagnostics->hitCount)->toBeGreaterThanOrEqual(1)
        ->and($diagnostics->missCount)->toBeGreaterThanOrEqual(1)
        ->and($diagnostics->sampledKeyHashes)->not->toContain('customer:alice@example.test')
        ->and($diagnostics->sampledKeyHashes)->each->toMatch('/^[a-f0-9]{16}$/');

    $manager->flushRuntimeState();
    $persistedDiagnostics = $manager->runtimeDiagnostics();

    expect($persistedDiagnostics->hitCount)->toBeGreaterThanOrEqual(1)
        ->and($persistedDiagnostics->missCount)->toBeGreaterThanOrEqual(1)
        ->and($persistedDiagnostics->sampledKeyHashes)->not->toBeEmpty();
});

it('returns resolved values when the configured cache backend is unavailable', function (): void {
    $failingStore = new class implements Store
    {
        public function get($key): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function many(array $keys): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function put($key, $value, $seconds): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function putMany(array $values, $seconds): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function increment($key, $value = 1): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function decrement($key, $value = 1): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function forever($key, $value): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function touch($key, $seconds): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function forget($key): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function flush(): never
        {
            throw new RuntimeException('Cache backend unavailable.');
        }

        public function getPrefix(): string
        {
            return 'failing:';
        }
    };

    // The operation read the namespace generation before the backend failed; an unknown
    // generation fails closed instead, which the generation read failure tests cover.
    resolve(CapellCacheManager::class)->getFromCache('backend-up');

    Cache::extend('failing', fn (): Repository => new Repository($failingStore));
    config([
        'cache.default' => 'failing',
        'cache.stores.failing.driver' => 'failing',
    ]);
    Cache::purge('failing');

    try {
        $manager = resolve(CapellCacheManager::class);
        $callbackRuns = 0;

        $first = $manager->rememberCache('backend-down', function () use (&$callbackRuns): string {
            $callbackRuns++;

            return 'resolved';
        });
        $second = $manager->rememberCache('backend-down', function () use (&$callbackRuns): string {
            $callbackRuns++;

            return 'unexpected';
        });
        $diagnostics = $manager->runtimeDiagnostics();

        $manager->setToCache('backend-write-failure', 'not persisted');

        expect($first)->toBe('resolved')
            ->and($second)->toBe('resolved')
            ->and($callbackRuns)->toBe(1)
            ->and($manager->getFromCache('missing-backend-key'))->toBeNull()
            ->and($manager->getFreshFromCache('backend-write-failure'))->toBeNull()
            ->and($diagnostics->backendReachable)->toBeFalse()
            ->and($diagnostics->backendFailureCount)->toBeGreaterThan(0);
    } finally {
        config(['cache.default' => 'array']);
        Cache::purge('failing');
    }
});

it('preserves persisted null values and ignores non-pattern invalidations', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    $manager = resolve(CapellCacheManager::class);
    $manager->invalidateCachePattern('not-a-pattern');
    $manager->setToCache('nullable-persisted-value', null, ttl: 0);
    $manager->flushLocalCache();

    $callbackRuns = 0;

    expect($manager->rememberCache('nullable-persisted-value', function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'unexpectedly-recomputed';
    }))->toBeNull()
        ->and($manager->cacheExists('nullable-persisted-value'))->toBeFalse()
        ->and($callbackRuns)->toBe(0);
});

it('reads the keys that are not stored from a line in the environment', function (bool $published): void {
    $_SERVER['CAPELL_DISABLE_CACHE_SAVE_KEYS'] = 'page-*, my-key';

    try {
        $config = require dirname(__DIR__, 3) . '/config/capell.php';
    } finally {
        unset($_SERVER['CAPELL_DISABLE_CACHE_SAVE_KEYS']);
    }

    // A config file that was published before holds the line as it stands in the environment.
    config(['cache.default' => 'array', 'capell.disable_cache_save_keys' => $published ? 'page-*, my-key' : $config['disable_cache_save_keys']]);

    $manager = new CapellCoreManager;

    foreach (['page-1', 'my-key', 'other-key'] as $key) {
        $manager->rememberCache($key, fn (): string => 'made again');
    }

    $manager->flushLocalCache();

    expect($manager->cacheExists('page-1'))->toBeFalse()
        ->and($manager->cacheExists('my-key'))->toBeFalse()
        ->and($manager->cacheExists('other-key'))->toBeTrue();
})->with(['the config file of Capell' => [false], 'a config file published before' => [true]]);

it('caches values, null sentinels, disabled saves, and cache increments through the core manager', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache_save_keys' => [
            'draft.exact',
            'draft.wildcard.*',
            '/^draft\.regex\.\d+$/',
            '',
            42,
        ],
    ]);

    $manager = new CapellCoreManager;

    $callbackRuns = 0;
    $firstValue = $manager->rememberCache(CacheEnum::Site, function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'site payload';
    });
    $secondValue = $manager->rememberCache(CacheEnum::Site, function () use (&$callbackRuns): string {
        $callbackRuns++;

        return 'fresh payload';
    });

    $nullValue = $manager->rememberCache('nullable-key', fn (): null => null);
    $manager->flushLocalCache();

    expect($firstValue)->toBe('site payload')
        ->and($secondValue)->toBe('site payload')
        ->and($callbackRuns)->toBe(1)
        ->and($nullValue)->toBeNull()
        ->and($manager->getFromCache('nullable-key'))->toBeNull()
        ->and($manager->cacheExists('nullable-key'))->toBeFalse();

    $manager->setToCache('forever-key', 'persisted', ttl: 0);
    $manager->flushLocalCache();

    expect($manager->getFromCache('forever-key'))->toBe('persisted')
        ->and($manager->cacheExists('forever-key'))->toBeTrue()
        ->and($manager->incrementCacheKey('counter'))->toBe(1)
        ->and($manager->incrementCacheKey('counter'))->toBe(2);

    $manager->removeCacheKey('forever-key');

    expect($manager->cacheExists('forever-key'))->toBeFalse()
        ->and($manager->rememberCache('draft.exact', fn (): string => 'not saved'))->toBe('not saved')
        ->and($manager->rememberCache('draft.wildcard.preview', fn (): string => 'not saved'))->toBe('not saved')
        ->and($manager->rememberCache('draft.regex.123', fn (): string => 'not saved'))->toBe('not saved');

    $manager->setToCache('draft.exact', 'not saved through setter');

    $disabledSaveRuns = 0;
    $firstDisabledSave = $manager->rememberCache('draft.exact', function () use (&$disabledSaveRuns): string {
        $disabledSaveRuns++;

        return 'first uncached value';
    });
    $secondDisabledSave = $manager->rememberCache('draft.exact', function () use (&$disabledSaveRuns): string {
        $disabledSaveRuns++;

        return 'second uncached value';
    });

    $manager->flushLocalCache();

    expect($manager->getFromCache('draft.exact'))->toBeNull()
        ->and($manager->getFromCache('draft.wildcard.preview'))->toBeNull()
        ->and($manager->getFromCache('draft.regex.123'))->toBeNull()
        ->and($firstDisabledSave)->toBe('first uncached value')
        ->and($secondDisabledSave)->toBe('second uncached value')
        ->and($disabledSaveRuns)->toBe(2);

    config(['capell.disable_cache' => true]);

    $disabledRuns = 0;
    $manager->rememberCache('disabled-cache', function () use (&$disabledRuns): string {
        $disabledRuns++;

        return 'uncached';
    });
    $manager->rememberCache('disabled-cache', function () use (&$disabledRuns): string {
        $disabledRuns++;

        return 'uncached';
    });

    expect($disabledRuns)->toBe(2);
});

it('keeps cached values separate for hosts sharing a backend', function (): void {
    config(['cache.default' => 'array', 'capell.disable_cache' => false]);
    $manager = resolve(CapellCacheManager::class);

    config(['app.url' => 'https://tenant-a.example.test']);
    $manager->setToCache('shared-key', 'tenant-a');

    config(['app.url' => 'https://tenant-b.example.test']);
    expect($manager->cacheExists('shared-key'))->toBeFalse();
    $manager->setToCache('shared-key', 'tenant-b');
    expect($manager->getFromCache('shared-key'))->toBe('tenant-b');

    config(['app.url' => 'https://tenant-a.example.test']);
    expect($manager->getFromCache('shared-key'))->toBe('tenant-a');
});

it('refreshes matching cache entries after pattern invalidation without disturbing unrelated entries', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    $manager = resolve(CapellCacheManager::class);
    $callbackRuns = [];

    $resolve = fn (string $key, string $value): string => resolve(CapellCacheManager::class)->rememberCache($key, fn (): string => $value);

    expect($resolve('page-home', 'page-v1'))->toBe('page-v1')
        ->and($resolve('settings-global', 'settings-v1'))->toBe('settings-v1');

    $manager->invalidateCachePattern('page-*');
    $manager->flushLocalCache();

    $pageValue = $manager->rememberCache('page-home', function () use (&$callbackRuns): string {
        $callbackRuns['page'] = ($callbackRuns['page'] ?? 0) + 1;

        return 'page-v2';
    });
    $settingsValue = $manager->rememberCache('settings-global', function () use (&$callbackRuns): string {
        $callbackRuns['settings'] = ($callbackRuns['settings'] ?? 0) + 1;

        return 'settings-v2';
    });

    expect($pageValue)->toBe('page-v2')
        ->and($settingsValue)->toBe('settings-v1')
        ->and($callbackRuns)->toBe(['page' => 1]);
});

it('respects ttl callbacks and namespace bumps on cache stores without tag support', function (): void {
    $cachePath = storage_path('framework/testing/cache-store-' . uniqid());
    File::ensureDirectoryExists($cachePath);

    config([
        'cache.default' => 'file',
        'cache.stores.file.driver' => 'file',
        'cache.stores.file.path' => $cachePath,
    ]);

    // The cache manager memoizes resolved stores, so a 'file' store resolved by an
    // earlier test would keep its old path and this test would read someone else's
    // state. Purge it so the config above actually takes effect.
    Cache::purge('file');

    $manager = new CapellCoreManager;

    try {
        $value = $manager->rememberCache('file-backed-key', fn (): string => 'stored', fn (): DateInterval => new DateInterval('PT60S'));
        $manager->flushLocalCache();

        expect($value)->toBe('stored')
            ->and($manager->rememberCache('file-backed-key', fn (): string => 'fresh'))->toBe('stored');

        $manager->flushCache();

        expect($manager->rememberCache('file-backed-key', fn (): string => 'fresh'))->toBe('fresh');
    } finally {
        // Do not leave a store pointing at a directory we are about to delete.
        Cache::purge('file');
        File::deleteDirectory($cachePath);
    }
});

it('falls back to in-memory cache storage when the configured database cache table is unavailable', function (): void {
    config([
        'cache.default' => 'database',
        'cache.stores.database.driver' => 'database',
        'cache.stores.database.table' => 'missing_cache_table_for_install',
    ]);

    $manager = new CapellCoreManager;

    expect($manager->rememberCache('database-cache-miss', fn (): string => 'fallback'))->toBe('fallback')
        ->and($manager->getFromCache('database-cache-miss'))->toBe('fallback');
});

it('discovers, restores, and clears cached frontend component registrations', function (): void {
    $root = storage_path('framework/testing/components-' . uniqid());

    File::ensureDirectoryExists($root . '/page-sections');
    File::ensureDirectoryExists($root . '/media_cards');
    File::put($root . '/page-sections/hero.blade.php', '<section>Hero</section>');
    File::put($root . '/page-sections/readme.txt', 'ignored');
    File::put($root . '/media_cards/tile.blade.php', '<article>Tile</article>');

    config(['capell.cache_path' => $root . '/cache']);

    $manager = new CapellCoreManager;
    $manager
        ->registerComponent(AssetComponentEnum::Card, AssetComponentEnum::Media, 'manual-card')
        ->registerComponent(AssetComponentEnum::Card, AssetComponentEnum::Media, 'ignored-duplicate')
        ->registerComponents('Widget', [
            'alpha' => 'widget-alpha',
            AssetComponentEnum::Tile,
            'invalid' => 123,
        ])
        ->registerDiscoverableComponents($root, 'public')
        ->discoverComponents('')
        ->registerDiscoverableComponents($root . '/missing-components');

    expect(CapellCoreManager::getComponentTypeFromDirectory($root . '/page-sections'))->toBe('PageSections')
        ->and($manager->hasCachedComponents())->toBeFalse()
        ->and($manager->getComponent(AssetComponentEnum::Card, AssetComponentEnum::Media->name))->toBe('manual-card')
        ->and($manager->getCoreComponents(AssetComponentEnum::Card))->toBe([
            AssetComponentEnum::Media->name => 'manual-card',
        ])
        ->and($manager->getComponents('Widget'))->toBe([
            AssetComponentEnum::Tile->name => AssetComponentEnum::Tile->value,
            'alpha' => 'widget-alpha',
        ])
        ->and($manager->getComponent('PageSections', 'public.hero'))->toBe('public.hero')
        ->and($manager->hasComponent('MediaCards', 'public.tile'))->toBeTrue()
        ->and($manager->getComponents())->toHaveKeys(['Card', 'MediaCards', 'PageSections', 'Widget']);

    $manager->cacheComponents();
    $manager->registerComponent('Widget', 'beta', 'widget-beta');
    $manager->discoverComponents($root);

    expect(File::exists($manager->getComponentCachePath()))->toBeTrue()
        ->and($manager->hasCachedComponents())->toBeTrue();

    $manager->restoreCachedComponents();

    expect($manager->hasComponent('Widget', 'beta'))->toBeFalse()
        ->and($manager->getComponent('PageSections', 'public.hero'))->toBe('public.hero');

    $manager->clearCachedComponents();

    expect(File::exists($manager->getComponentCachePath()))->toBeFalse();

    File::deleteDirectory($root);
});

it('throws a clear exception for unknown core and discovered components', function (): void {
    $manager = new CapellCoreManager;

    expect(fn (): string => $manager->getComponent('MissingType', 'missing'))
        ->toThrow(InvalidArgumentException::class, 'MissingType');

    expect(fn (): array => $manager->getCoreComponents('MissingType'))
        ->toThrow(InvalidArgumentException::class, 'MissingType');
});
