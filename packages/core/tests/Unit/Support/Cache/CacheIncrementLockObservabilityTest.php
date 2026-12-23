<?php

declare(strict_types=1);

use Capell\Core\Support\Cache\CapellCacheManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
        'capell.cache_tag' => 'capell-app',
    ]);

    Cache::purge('lockless');
    Cache::flush();
});

/**
 * A store that increments non-atomically and cannot hand out locks, which is the
 * shape of a file or database cache whose lock backend has failed.
 */
function capellLocklessCacheStore(): Repository
{
    return new Repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): never
        {
            throw new RuntimeException('Lock backend unavailable.');
        }
    });
}

it('records and logs an increment that had to run without its lock', function (): void {
    Cache::extend('lockless', capellLocklessCacheStore(...));
    config([
        'cache.default' => 'lockless',
        'cache.stores.lockless.driver' => 'lockless',
        'capell.disable_cache' => false,
    ]);
    Cache::purge('lockless');

    Log::spy();

    $manager = new CapellCacheManager;
    $manager->invalidateCachePattern('increment-lock-observability-*');

    $diagnostics = $manager->runtimeDiagnostics();

    expect($diagnostics->unlockedIncrementCount)->toBeGreaterThanOrEqual(1);

    Log::getFacadeRoot()->shouldHaveReceived('warning')
        ->atLeast()
        ->once()
        ->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'ran unlocked')
                && $context['store'] === 'lockless'
                && $context['reason'] === 'Lock backend unavailable.'
                && preg_match('/^[a-f0-9]{16}$/', (string) $context['key_hash']) === 1);
});

it('leaves the unlocked increment counter untouched when the lock is available', function (): void {
    config([
        'cache.default' => 'array',
        'capell.disable_cache' => false,
    ]);

    Log::spy();

    $manager = new CapellCacheManager;
    $manager->invalidateCachePattern('increment-lock-healthy-*');

    expect($manager->runtimeDiagnostics()->unlockedIncrementCount)->toBe(0);

    Log::getFacadeRoot()->shouldNotHaveReceived('warning');
});

it('takes a cache lock for a counter in the database cache only where the database cannot lock its row', function (string $driver, bool $locks, ?string $named = 'counters'): void {
    Schema::dropIfExists('increment_cache');
    Schema::create('increment_cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::dropIfExists('increment_cache_locks');
    Schema::create('increment_cache_locks', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    // Only the name of the driver matters here; the counter itself is kept in the test's own database.
    $connection = DB::connection();
    DB::extend('counters', static fn (): Connection => $connection);
    config([
        'database.connections.' . ($named ?? DB::getDefaultConnection()) . '.driver' => $driver,
        'cache.default' => 'increment_database',
        'cache.stores.increment_database' => ['driver' => 'database', 'connection' => $named, 'table' => 'increment_cache', 'lock_table' => 'increment_cache_locks'],
        'capell.disable_cache' => false,
    ]);
    Log::spy();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $manager = new CapellCacheManager;
    $first = $manager->incrementCacheKey('increment-in-the-database');
    $second = $manager->incrementCacheKey('increment-in-the-database');
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect($second)->toBe($first + 1)
        ->and($queries)->toContain('increment_cache')
        ->and(str_contains($queries, 'increment_cache_locks'))->toBe($locks)
        ->and($manager->runtimeDiagnostics()->unlockedIncrementCount)->toBe(0);

    Log::getFacadeRoot()->shouldNotHaveReceived('warning');
})->with(['MySQL' => ['mysql', false], 'MariaDB' => ['mariadb', false], 'PostgreSQL' => ['pgsql', false], 'SQLite' => ['sqlite', true], 'the default connection, as in a new application' => ['mysql', false, null]]);
