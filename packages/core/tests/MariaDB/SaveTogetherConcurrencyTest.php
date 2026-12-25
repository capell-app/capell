<?php

declare(strict_types=1);

use Capell\Core\Events\PageSaved;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\CapellCacheManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

uses()->group('mariadb');

/**
 * Two people save different pages of one site at the same moment, with the cache in the database, which is what a new
 * application uses. Declared only in phpunit.mariadb.xml; it throws, never skips, away from the disposable
 * database.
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
    config()->set('database.connections.save_one', $database);
    config()->set('database.connections.save_two', $database);
    DB::setDefaultConnection('save_one');

    Schema::dropIfExists('save_cache');
    Schema::create('save_cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::dropIfExists('save_cache_locks');
    Schema::create('save_cache_locks', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config()->set('cache.stores.saves', ['driver' => 'database', 'connection' => null, 'table' => 'save_cache', 'lock_table' => 'save_cache_locks', 'prefix' => '']);
    config()->set('cache.default', 'saves');
    config()->set('capell.disable_cache', false);

    $this->marks = (string) tempnam(sys_get_temp_dir(), 'saves-');
    $first = Page::factory()->createOne(['name' => 'Before']);
    $this->pages = [$first, Page::factory()->site($first->site)->createOne(['name' => 'Before'])];

    foreach ($this->pages as $page) {
        Translation::factory()->translatable($page)->slug('before-' . $page->id)->createOne(['language_id' => $page->site->language_id]);
    }
});

afterEach(function (): void {
    config()->set('cache.default', 'array');
    Page::withTrashed()->toBase()->delete();
    Schema::dropIfExists('save_cache');
    Schema::dropIfExists('save_cache_locks');
    DB::setDefaultConnection($this->previous);
    DB::purge('save_one');
    array_map(unlink(...), glob($this->marks . '*') ?: []);
});

/** Runs the work in another process, on a connection of its own, and returns that process's id. */
function saveInAnotherProcess(Closure $work): int
{
    $process = pcntl_fork();

    if ($process === 0) {
        DB::setDefaultConnection('save_two');
        Cache::purge('saves');

        try {
            $work();
        } finally {
            // Ending normally would close the first process's connection.
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    return $process;
}

/** Whether the other process left this mark within eight seconds. */
function markedByOther(string $mark): bool
{
    for ($waited = 0; ! is_file($mark) && $waited < 4_000; $waited++) {
        Sleep::usleep(2_000);
        clearstatcache();
    }

    return is_file($mark);
}

/**
 * An earlier test may have left pages of its own.
 *
 * @param  list<Page>  $pages
 * @return list<string>
 */
function namesOfOwnPages(array $pages): array
{
    return array_values(Page::query()->whereKey(array_column($pages, 'id'))->pluck('name')->all());
}

/** Everything a save of a page does, with the transaction still open at the end. */
function writePage(int $id, string $name): void
{
    // Loaded here, because a loaded page keeps the connection of the process that loaded it.
    $page = Page::query()->findOrFail($id);
    $page->update(['name' => $name]);
    $page->translations()->sole()->update(['title' => $name]);
    event(new PageSaved($page));
}

it('lets two people save different pages of a site at the same moment without waiting for each other', function (): void {
    $marks = $this->marks;
    $save = static function (int $id, string $who, string $other) use ($marks): void {
        DB::transaction(static function () use ($id, $who, $other, $marks): void {
            writePage($id, 'After');
            touch($marks . '.written-' . $who);
            // Both saves are written and neither is committed: a row they both need would keep one of them out.
            file_put_contents($marks . '.together', markedByOther($marks . '.written-' . $other) ? 'yes ' : 'no ', FILE_APPEND);
        });
    };
    // Both pages are in one menu, so both saves raise its counter.
    resolve(CapellCacheManager::class)->incrementCacheKey('menu');
    Event::listen(PageSaved::class, static fn (): int => resolve(CapellCacheManager::class)->incrementCacheKey('menu'));
    [$one, $two] = array_column($this->pages, 'id');

    $process = saveInAnotherProcess(static fn () => $save($two, 'b', 'a'));
    $save($one, 'a', 'b');
    pcntl_waitpid($process, $status);

    expect(file_get_contents($marks . '.together'))->toBe('yes yes ')
        ->and(namesOfOwnPages($this->pages))->toBe(['After', 'After']);
});

it('leaves nothing half saved when somebody catches the deadlock on the way', function (): void {
    [$page, $other] = $this->pages;
    $marks = $this->marks;

    // An optional step that must not stop the save, as packages have.
    Event::listen(PageSaved::class, static function () use ($marks, $other): void {
        if (is_file($marks . '.holds-page')) {
            return;
        }

        touch($marks . '.holds-page');

        try {
            DB::table('pages')->where('id', $other->id)->update(['updated_at' => now()]);
        } catch (Throwable) {
            touch($marks . '.caught');
        }
    });

    $process = saveInAnotherProcess(static function () use ($page, $other, $marks): void {
        DB::transaction(static function () use ($page, $other, $marks): void {
            // The database undoes the change that has written least, which must be the page's.
            DB::table('save_cache')->insert(array_map(static fn (int $number): array => ['key' => 'filler-' . $number, 'value' => '0', 'expiration' => 0], range(1, 400)));
            DB::table('pages')->where('id', $other->id)->update(['updated_at' => now()]);
            touch($marks . '.holds-other');
            markedByOther($marks . '.holds-page');
            Sleep::usleep(300_000);
            DB::table('pages')->where('id', $page->id)->update(['updated_at' => now()]);
        });
    });
    $failure = null;
    markedByOther($marks . '.holds-other');

    try {
        DB::transaction(static function () use ($page): void {
            DB::table('pages')->where('id', $page->id)->update(['name' => 'Half saved']);
            event(new PageSaved($page));
            $page->translations()->sole()->update(['title' => 'Written after the deadlock']);
        });
    } catch (Throwable $throwable) {
        $failure = $throwable;
    }

    pcntl_waitpid($process, $status);

    expect(is_file($marks . '.caught'))->toBeTrue()
        ->and($failure?->getMessage())->toContain('Deadlock')
        ->and(namesOfOwnPages($this->pages))->toBe(['Before', 'Before'])
        ->and(Translation::query()->where('title', 'Written after the deadlock')->exists())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
});
