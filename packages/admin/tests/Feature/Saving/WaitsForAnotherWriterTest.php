<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Table\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkMovePagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class)->group('page');

/**
 * One person, and something else that writes: another process really holds the database, as the scheduler does. That
 * needs a database in a file and no transaction around the test.
 */
beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Only SQLite lets one writer in at a time; the other databases wait by themselves.');
    }

    $this->writer = null;
    DB::connection()->getSchemaBuilder()->hasTable('pages');
    $this->previous = DB::getDefaultConnection();
    $this->file = sys_get_temp_dir() . '/' . uniqid('waits-', true) . '.sqlite';
    DB::rollBack(0);
    DB::statement('vacuum into ?', [$this->file]);
    DB::beginTransaction();
    config()->set('database.connections.waiting', [...config('database.connections.' . $this->previous), 'database' => $this->file, 'busy_timeout' => 5_000]);
    DB::setDefaultConnection('waiting');
    // The one for tests takes the save's own transaction for the test's.
    $transactions = new DatabaseTransactionsManager;
    app()->instance('db.transactions', $transactions);
    DB::connection()->setTransactionManager($transactions);

    Role::findOrCreate('super_admin');
    test()->actingAsAdmin();
    Exceptions::fake();
    $site = Site::factory()->withTranslations()->createOne();
    $this->page = Page::factory()->recycle($site)->withTranslations()->createOne(['name' => 'Evening cruise']);
    $this->parent = Page::factory()->recycle($site)->withTranslations()->createOne(['name' => 'Trips']);
});

afterEach(function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        return;
    }

    $this->writer?->stop(0);
    DB::setDefaultConnection($this->previous);
    DB::purge('waiting');
    array_map(unlink(...), glob($this->file . '*') ?: []);
});

/** Another process writes, and is done after this long. Returns once it has the database. */
function somethingElseWrites(float $seconds): void
{
    $writer = new Process([PHP_BINARY, '-r', <<<'PHP'
        $database = new PDO('sqlite:' . $argv[1]);
        $database->exec('BEGIN IMMEDIATE');
        $database->exec('create table written_elsewhere (id integer)');
        echo 'writing';
        usleep((int) ($argv[2] * 1_000_000));
        $database->exec('COMMIT');
        PHP, test()->file, (string) $seconds]);
    $writer->start();
    $writer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'writing'));

    test()->writer = $writer;
}

/** @return list<string> */
function busyMessages(): array
{
    return [__('capell::message.page_tree_busy'), __('capell-admin::message.save_stopped'), __('capell-admin::message.save_may_be_incomplete')];
}

/** @return list<string> */
function toldWhileWaiting(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'title'));
}

/**
 * A screen with everything filled in, and the last click that is left.
 *
 * @return array{Testable, Closure(Testable): mixed}
 */
function oneClickBefore(string $change): array
{
    [$page, $parent] = [test()->page, test()->parent];

    return match ($change) {
        'create' => [
            Livewire::test(CreatePage::class)->set('data.translations', [])->fillForm([
                'name' => 'Night lamps',
                'blueprint_id' => $page->blueprint_id,
                'layout_id' => $page->layout_id,
                'translations' => [(string) Str::uuid() => ['language_id' => $page->site->language_id, 'title' => 'Night lamps']],
            ]),
            static fn (Testable $screen): mixed => $screen->call('create')->assertHasNoFormErrors(),
        ],
        'edit', 'publish' => [
            Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->fillForm(['name' => 'Morning cruise', 'parent_id' => $parent->getKey()]),
            static fn (Testable $screen): mixed => $screen->call($change === 'edit' ? 'save' : 'saveAndPublish'),
        ],
        'move' => [
            Livewire::test(ListPages::class)->selectTableRecords([$page])
                ->mountAction(TestAction::make(BulkMovePagesBulkAction::class)->table()->bulk())
                ->fillForm(['parent_id' => $parent->getKey()]),
            static fn (Testable $screen): mixed => $screen->callMountedAction(),
        ],
        'delete' => [
            Livewire::test(ListPages::class)->mountAction(TestAction::make('delete')->table($page)),
            static fn (Testable $screen): mixed => $screen->callMountedAction(),
        ],
        default => [
            Livewire::test(ListPages::class)->mountAction(TestAction::make(ReplicatePageAction::class)->table($page)),
            static fn (Testable $screen): mixed => $screen->callMountedAction(),
        ],
    };
}

/** @return list<string> the pages that are stored, each with the page it is under */
function pagesStored(): array
{
    return array_values(Page::query()->with('parent')->orderBy('id')->get()
        ->map(static fn (Page $page): string => $page->name . ($page->parent instanceof Page ? ' under ' . $page->parent->name : ''))->all());
}

dataset('changes', [
    'create' => ['create', ['Evening cruise', 'Trips', 'Night lamps']],
    'edit' => ['edit', ['Morning cruise under Trips', 'Trips']],
    'publish' => ['publish', ['Morning cruise under Trips', 'Trips']],
    'move' => ['move', ['Evening cruise under Trips', 'Trips']],
    'delete' => ['delete', ['Trips']],
    'copy' => ['copy', ['Evening cruise', 'Trips', 'Evening cruise (2)']],
]);

it('waits by itself while something else writes, does the change once and mentions nobody', function (string $change, array $stored): void {
    [$screen, $click] = oneClickBefore($change);
    toldWhileWaiting();
    somethingElseWrites(seconds: 1);

    $click($screen);

    expect(pagesStored())->toBe($stored)
        ->and(toldWhileWaiting())->each->not->toBeIn(busyMessages())
        ->and(DB::transactionLevel())->toBe(0);
})->with('changes');

it('says what is true when it stays busy, keeps everything, and needs one more click', function (string $change, array $stored): void {
    [$screen, $click] = oneClickBefore($change);
    toldWhileWaiting();
    DB::statement('pragma busy_timeout = 200');
    somethingElseWrites(seconds: 60);

    $click($screen);

    expect(toldWhileWaiting())->toBe([__('capell::message.page_tree_busy')])
        ->and(pagesStored())->toBe(['Evening cruise', 'Trips'])
        ->and(DB::transactionLevel())->toBe(0);

    $this->writer?->stop(0);
    $click($screen);

    expect(pagesStored())->toBe($stored)
        ->and(toldWhileWaiting())->each->not->toBeIn(busyMessages());
})->with('changes');

it('never says that somebody else did it, in both languages', function (string $locale): void {
    app()->setLocale($locale);

    expect([...busyMessages(), __('capell-admin::outcome.reason.busy')])->each->not->toContain('omeone else')->not->toContain('emand anderes');
})->with(['en', 'de']);
