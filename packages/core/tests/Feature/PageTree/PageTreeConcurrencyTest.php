<?php

declare(strict_types=1);

use Capell\Core\Tests\Support\PageTreeRace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('gives every page its own place when several people change pages at the same moment', function (): void {
    // The suite's database is private to this process, so the race has a migrated file of its own.
    $file = (string) tempnam(sys_get_temp_dir(), 'page-tree-');
    $database = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 10000];
    config()->set('database.connections.page_tree_file', $database);

    try {
        expect(Artisan::call('migrate', ['--database' => 'page_tree_file', '--path' => $this->resolveMigrationPaths(), '--realpath' => true, '--force' => true]))->toBe(0);
        DB::purge('page_tree_file');

        ['failures' => $failures, 'pages' => $pages, 'health' => $health] = PageTreeRace::run($database);
    } finally {
        unlink($file);
    }

    expect($failures)->toBe('')
        ->and($pages)->toBe(PageTreeRace::PAGES_LEFT)
        ->and($health->misplaced)->toBe(0)
        ->and($health->brokenParentIds)->toBe([]);
});
