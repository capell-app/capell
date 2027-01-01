<?php

declare(strict_types=1);

use Capell\Core\Exceptions\PageTreeBusyException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\TableName;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A second connection to one database file, as another person's request would have. */
function pageTreeConnection(string $name, string $file, int $wait): Connection
{
    config()->set('database.connections.' . $name, ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => $wait]);

    return DB::connection($name);
}

beforeEach(function (): void {
    $this->file = tempnam(sys_get_temp_dir(), 'page-tree-');
    $this->first = pageTreeConnection('page_tree_first', $this->file, 20);
    $this->second = pageTreeConnection('page_tree_second', $this->file, 20);
    $this->first->statement('create table ' . TableName::resolve('site_domain_claim_locks') . ' (id integer primary key)');
});

afterEach(function (): void {
    DB::purge('page_tree_first');
    DB::purge('page_tree_second');
    unlink($this->file);
});

it('makes a second change wait for the first and then asks the person to try again', function (): void {
    $ran = false;

    PageTreeLock::run($this->first, function () use (&$ran): void {
        expect(PageTreeLock::isHeld($this->first))->toBeTrue()
            ->and(PageTreeLock::isHeld($this->second))->toBeFalse()
            ->and(fn () => PageTreeLock::run($this->second, static function () use (&$ran): void {
                $ran = true;
            }))->toThrow(PageTreeBusyException::class, 'it was not saved');
    });

    expect($ran)->toBeFalse()
        ->and(PageTreeLock::isHeld($this->first))->toBeFalse()
        ->and($this->second->transactionLevel())->toBe(0)
        ->and(PageTreeLock::run($this->second, static fn (): string => 'done'))->toBe('done');
});

it('lets a change inside a change go on, and lets go after a failure', function (): void {
    expect(PageTreeLock::run($this->first, fn (): string => PageTreeLock::run($this->first, static fn (): string => 'inside')))->toBe('inside')
        ->and(fn (): mixed => PageTreeLock::run($this->first, static fn () => throw new RuntimeException('Stopped.')))->toThrow(RuntimeException::class, 'Stopped.')
        ->and(PageTreeLock::isHeld($this->first))->toBeFalse()
        ->and(PageTreeLock::run($this->second, static fn (): string => 'next'))->toBe('next');
});

it('waits no longer than the limit and puts the wait of the connection back', function (): void {
    $this->first->statement('pragma busy_timeout = 60000');
    $during = PageTreeLock::run($this->first, fn (): int => (int) $this->first->scalar('pragma busy_timeout'));

    expect($during)->toBe(PageTreeLock::WAIT_SECONDS * 1000)
        ->and((int) $this->first->scalar('pragma busy_timeout'))->toBe(60000);
});

it('does not reword a fault that has nothing to do with waiting', function (): void {
    expect(fn (): mixed => PageTreeLock::run($this->first, fn (): array => $this->first->select('select * from nowhere')))->toThrow(QueryException::class);
});

it('asks the person to try again when the database stops the change because a row changed since it was read', function (): void {
    $stopped = new QueryException('mariadb', 'select', [], new PDOException("SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'page_urls'"));

    expect(fn (): mixed => PageTreeLock::run($this->first, static fn () => throw $stopped))->toThrow(PageTreeBusyException::class)
        ->and($this->first->transactionLevel())->toBe(0);
});

it('takes its turn before it reads the tree, and only when a page gets a new place', function (): void {
    $lock = TableName::resolve('site_domain_claim_locks');
    $queries = static function (Closure $change): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $change();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };
    $parent = Page::factory()->createOne();
    $page = Page::factory()->parent($parent)->makeOne();

    $creating = $queries(static fn (): bool => $page->save());
    $turn = array_find_key($creating, static fn (string $query): bool => str_contains($query, $lock));
    $reads = array_find_key($creating, static fn (string $query): bool => str_contains($query, '_rgt'));
    $saving = $queries(static fn (): bool => $page->fresh()->fill(['name' => 'Renamed'])->save());

    expect($turn)->not->toBeNull()
        ->and($reads)->toBeGreaterThan($turn)
        ->and(array_filter($saving, static fn (string $query): bool => str_contains($query, $lock)))->toBe([]);
});

it('says that it was not saved in words that fit a page and a section alike, and blames nobody', function (string $locale, string $notSaved, string $pages, string $somebody): void {
    app()->setLocale($locale);

    expect((new PageTreeBusyException)->getMessage())->toContain($notSaved)
        ->not->toContain($pages)
        ->not->toContain($somebody);
})->with([
    'English' => ['en', 'it was not saved', 'pages', 'omeone else'],
    'German' => ['de', 'nicht gespeichert', 'Seiten', 'emand anderes'],
]);

it('leaves a connection of the host alone when Capell does not know its database', function (): void {
    $connection = new Connection(new PDO('sqlite::memory:'), config: ['driver' => 'sqlsrv']);
    PageTreeLock::waitUntilFree($connection);
    $connection->beginTransaction();
    PageTreeLock::waitToBegin($connection);

    expect($connection->transactionLevel())->toBe(1);
});
