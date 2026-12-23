<?php

declare(strict_types=1);

use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Page;
use Capell\Core\Support\Cache\CapellCacheManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

uses()->group('mariadb');

/**
 * Counters in the database cache, which is what a new application uses, raised by two processes at once.
 * Declared only in phpunit.mariadb.xml; it throws, never skips, away from the disposable database.
 */
beforeEach(function (): void {
    throw_unless(
        DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
    throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start another process.');

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    $this->previous = DB::getDefaultConnection();
    $database = config('database.connections.' . $this->previous);
    config()->set('database.connections.counter_one', $database);
    config()->set('database.connections.counter_two', $database);
    DB::setDefaultConnection('counter_one');

    Schema::dropIfExists('counter_cache');
    Schema::create('counter_cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::dropIfExists('counter_cache_locks');
    Schema::create('counter_cache_locks', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.counters', ['driver' => 'database', 'connection' => null, 'table' => 'counter_cache', 'lock_table' => 'counter_cache_locks', 'prefix' => '']);
    config()->set('cache.default', 'counters');
    config()->set('capell.disable_cache', false);

    $this->marks = (string) tempnam(sys_get_temp_dir(), 'counters-');
});

afterEach(function (): void {
    config()->set('cache.default', 'array');
    Schema::dropIfExists('counter_cache');
    Schema::dropIfExists('counter_cache_locks');
    DB::setDefaultConnection($this->previous);
    DB::purge('counter_one');
    array_map(unlink(...), glob($this->marks . '*') ?: []);
});

/** Runs the work in another process, on a connection of its own, and returns that process's id. */
function inAnotherProcess(Closure $work): int
{
    $process = pcntl_fork();

    if ($process === 0) {
        DB::setDefaultConnection('counter_two');
        Cache::purge('counters');

        try {
            $work();
        } finally {
            // Ending normally would close the first process's connection.
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    return $process;
}

function waitUntil(Closure $isTrue): void
{
    for ($waited = 0; ! $isTrue() && $waited < 20_000; $waited++) {
        Sleep::usleep(500);
        clearstatcache();
    }
}

it('counts both when two processes raise a new or an expired counter at the same moment', function (): void {
    $marks = $this->marks;
    $count = static function (string $who, string $other) use ($marks): void {
        $manager = new CapellCacheManager;

        foreach (range(1, 40) as $round) {
            touch($marks . $who . $round);
            waitUntil(static fn (): bool => is_file($marks . $other . $round));
            file_put_contents($marks . '.counts' . $round, $manager->incrementCacheKey('counter-' . $round) . ' ', FILE_APPEND);
        }
    };

    $manager = new CapellCacheManager;

    foreach (range(21, 40) as $round) {
        $manager->incrementCacheKey('counter-' . $round);
    }

    DB::table('counter_cache')->update(['expiration' => Date::now()->subMinutes(1)->getTimestamp()]);

    $process = inAnotherProcess(static fn () => $count('b', 'a'));
    $count('a', 'b');
    pcntl_waitpid($process, $status);

    $wrong = [];

    foreach (range(1, 40) as $round) {
        $counts = explode(' ', trim((string) file_get_contents($marks . '.counts' . $round)));
        sort($counts);

        if ($counts !== ['1', '2']) {
            $wrong[$round] = $counts;
        }
    }

    expect($wrong)->toBe([]);
});

it('stops the whole save when the database finds a deadlock while the save raises a counter', function (): void {
    $page = Page::factory()->createOne(['name' => 'Before']);
    $manager = new CapellCacheManager;
    // The cache stores the key in another form, so the row is found by being the only one.
    DB::table('counter_cache')->delete();
    $manager->incrementCacheKey('counter-in-a-save');
    $counter = (string) DB::table('counter_cache')->sole()->key;
    DB::table('counter_cache')->insert(array_map(static fn (int $number): array => ['key' => 'filler-' . $number, 'value' => '0', 'expiration' => 0], range(1, 400)));
    $marks = $this->marks;

    $process = inAnotherProcess(static function () use ($page, $counter, $marks): void {
        DB::transaction(static function () use ($page, $counter, $marks): void {
            // The database undoes the change that has written least, which must be the page's.
            DB::table('counter_cache')->where('key', 'like', 'filler-%')->update(['value' => '1']);
            DB::table('counter_cache')->where('key', $counter)->update(['value' => serialize(5)]);
            touch($marks . '.holds-counter');
            waitUntil(static fn (): bool => is_file($marks . '.holds-page'));
            Sleep::usleep(300_000);
            DB::table('pages')->where('id', $page->id)->update(['updated_at' => now()]);
        });
    });

    $failure = null;
    waitUntil(static fn (): bool => is_file($marks . '.holds-counter'));

    try {
        DB::transaction(static function () use ($page, $manager, $marks): void {
            $page->name = 'Half saved';
            $page->save();
            touch($marks . '.holds-page');
            $manager->incrementCacheKey('counter-in-a-save');
            Page::factory()->site($page->site)->createOne(['name' => 'Written after the deadlock']);
        });
    } catch (Throwable $throwable) {
        $failure = $throwable;
    }

    pcntl_waitpid($process, $status);

    expect($failure)->not->toBeNull()
        ->and($failure)->not->toBeInstanceOf(PageTreeBusyException::class)
        ->and($failure?->getMessage())->toContain('Deadlock')
        ->and(Page::query()->pluck('name')->all())->toBe(['Before'])
        ->and(DB::transactionLevel())->toBe(0);

    Page::withTrashed()->toBase()->delete();
});
