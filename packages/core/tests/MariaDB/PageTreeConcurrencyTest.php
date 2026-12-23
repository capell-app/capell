<?php

declare(strict_types=1);

use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Tests\Support\PageTreeRace;
use Illuminate\Support\Facades\DB;

uses()->group('mariadb');

/**
 * Real row locks on separately committed connections. Declared only in phpunit.mariadb.xml; it throws,
 * never skips, when pointed at anything but the disposable database.
 *
 * @return array<string, mixed>
 */
function pageTreeRaceDatabase(): array
{
    throw_unless(
        DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );

    // Trigger the migrations; the suite's wrapping transaction holds nothing the other connections need.
    DB::connection()->getSchemaBuilder()->hasTable('pages');

    return config('database.connections.' . DB::getDefaultConnection());
}

it('gives every page its own place when several people change pages at the same moment', function (): void {
    ['failures' => $failures, 'pages' => $pages, 'health' => $health] = PageTreeRace::run(pageTreeRaceDatabase());

    expect($failures)->toBe('')
        ->and($pages)->toBe(PageTreeRace::PAGES_LEFT)
        ->and($health->misplaced)->toBe(0)
        ->and($health->brokenParentIds)->toBe([]);
});

it('deletes a child that was added after a longer change began', function (): void {
    $database = pageTreeRaceDatabase();
    config()->set('database.connections.page_tree_first', $database);
    config()->set('database.connections.page_tree_second', $database);

    $previous = DB::getDefaultConnection();

    try {
        DB::setDefaultConnection('page_tree_second');
        $parent = Page::factory()->createOne();
        $first = DB::connection('page_tree_first');
        // MySQL and older MariaDB read on from the old state; a newer MariaDB refuses the whole change instead.
        if ($first->select("show variables like 'innodb_snapshot_isolation'") !== []) {
            $first->statement('set session innodb_snapshot_isolation = 0');
        }

        $first->beginTransaction();
        $first->table('pages')->count();
        $child = Page::factory()->parent($parent)->createOne();

        DB::setDefaultConnection('page_tree_first');
        Page::query()->whereKey($parent->id)->firstOrFail()->delete();
        $first->commit();

        expect($first->table('pages')->where('id', $child->id)->value('deleted_at'))->not->toBeNull();
    } finally {
        DB::setDefaultConnection($previous);
        DB::purge('page_tree_first');
        DB::purge('page_tree_second');
    }
});

it('asks the person to try again when the change before theirs takes too long', function (): void {
    $database = pageTreeRaceDatabase();
    config()->set('database.connections.page_tree_first', $database);
    config()->set('database.connections.page_tree_second', $database);
    [$first, $second] = [DB::connection('page_tree_first'), DB::connection('page_tree_second')];

    try {
        $second->statement('set session innodb_lock_wait_timeout = 1');

        PageTreeLock::run($first, static function () use ($second): void {
            expect(static fn (): mixed => PageTreeLock::run($second, static fn (): bool => true))->toThrow(PageTreeBusyException::class);
        });

        expect(PageTreeLock::run($second, static fn (): bool => true))->toBeTrue()
            ->and((int) $second->scalar('select @@session.innodb_lock_wait_timeout'))->toBe(1);

        $second->statement('set session innodb_lock_wait_timeout = 50');
        $during = PageTreeLock::run($second, static fn (): int => (int) $second->scalar('select @@session.innodb_lock_wait_timeout'));

        expect($during)->toBe(PageTreeLock::WAIT_SECONDS)
            ->and((int) $second->scalar('select @@session.innodb_lock_wait_timeout'))->toBe(50);
    } finally {
        DB::purge('page_tree_first');
        DB::purge('page_tree_second');
    }
});
