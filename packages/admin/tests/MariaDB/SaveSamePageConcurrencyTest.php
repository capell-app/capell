<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Table\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkMovePagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\NotificationMailbox;
use Filament\Resources\Events\RecordSaved;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('mariadb');

/**
 * One page is saved twice at the same moment, through the real form. The editing lock keeps other people out, but not
 * the same person with the page open in a second window. It needs a second process whose save is committed, so SQLite
 * cannot run it. Declared only in phpunit.mariadb.xml; it throws, never skips, away from the disposable database. It
 * runs on PostgreSQL too, with DB_CONNECTION=pgsql.
 */
beforeEach(function (): void {
    throw_unless(
        in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true) && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
    throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start another process.');

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    // Both windows need rows that are committed, which the test's own transaction would keep locked.
    DB::rollBack();
    $this->previous = DB::getDefaultConnection();
    // The one for tests takes the save's own transaction for the test's, and runs what waits for a commit at once.
    $name = 'db.transactions';
    app()->instance($name, new DatabaseTransactionsManager);
    config()->set('database.connections.same_page_one', config('database.connections.' . $this->previous));
    config()->set('database.connections.same_page_two', config('database.connections.' . $this->previous));
    DB::setDefaultConnection('same_page_one');

    Role::findOrCreate('super_admin');
    $this->person = test()->actingAsAdmin()->authenticatedUser()->getKey();
    $this->page = Page::factory()->createOne(['name' => 'Before']);
    Translation::factory()->translatable($this->page)->slug('same-page')->createOne(['language_id' => $this->page->site->language_id]);
    $this->marks = (string) tempnam(sys_get_temp_dir(), 'same-page-');
});

afterEach(function (): void {
    // What this test committed must not reach the next one.
    RefreshDatabaseState::$migrated = false;
    Schema::dropIfExists('same_page_rows');
    DB::setDefaultConnection($this->previous);
    DB::purge('same_page_one');
    DB::purge('same_page_two');
    array_map(unlink(...), glob($this->marks . '*') ?: []);
});

/** Runs the work in another process, on a connection of its own, and returns that process's id. */
function inAnotherWindow(Closure $work): int
{
    $process = pcntl_fork();

    if ($process === 0) {
        DB::setDefaultConnection('same_page_two');

        try {
            $work();
        } finally {
            // Ending normally would close the first process's connection.
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    return $process;
}

/** Saves the page in another window, and returns when that save is committed. */
function saveInOtherWindow(int $page, int $person): void
{
    $process = inAnotherWindow(static function () use ($page, $person): void {
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->setUser(User::query()->whereKey($person)->sole());
        Livewire::test(EditPage::class, ['record' => $page])->fillForm(['name' => 'Other window'])->call('save');
    });
    pcntl_waitpid($process, $status);
}

/** Whether the file was there within eight seconds. */
function appears(string $file): bool
{
    for ($waited = 0; ! is_file($file) && $waited < 4_000; $waited++) {
        time_nanosleep(0, 2_000_000);
        clearstatcache();
    }

    return is_file($file);
}

/** The page of these tests has no history, so the first save also records the page as it was. */
function versionsOf(Page $page): int
{
    return EloquentStoredEvent::query()->where('aggregate_uuid', $page->getAttribute('uuid'))->count();
}

/** @return list<string> */
function toldInThisWindow(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'title'));
}

it('says that a page was not saved when it was saved in another window at the same moment', function (): void {
    $id = $this->page->getKey();
    $person = $this->person;
    $form = Livewire::test(EditPage::class, ['record' => $id])->fillForm(['name' => 'Mine']);
    $hasLooked = false;
    $isSavedElsewhere = false;

    // The form first looks whether somebody saved the page since it was opened, and then starts its save.
    Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$hasLooked): void {
        $hasLooked = $hasLooked || str_contains($query->sql, 'stored_events');
    });
    Event::listen(TransactionBeginning::class, static function () use (&$hasLooked, &$isSavedElsewhere, $id, $person): void {
        if (! $hasLooked || $isSavedElsewhere) {
            return;
        }

        $isSavedElsewhere = true;
        // From this read on, this save sees the page as it was before the other window's save.
        Page::query()->whereKey($id)->value('name');
        saveInOtherWindow($id, $person);
    });

    $form->call('save')->assertOk()->assertSet('data.name', 'Mine')->assertNoRedirect();

    expect($isSavedElsewhere)->toBeTrue()
        ->and(toldInThisWindow())->toBe([__('capell-admin::message.save_stopped')])
        ->and(Page::query()->findOrFail($id)->name)->toBe('Other window')
        ->and(versionsOf($this->page))->toBe(2)
        ->and(DB::transactionLevel())->toBe(0);

    // Saving once more does not put this window's words over the other's. They are kept, and Restore brings them back.
    $form->call('save')->assertSet('newerOwnSaveAt', fn (?string $time): bool => $time !== null)->assertSet('data.name', 'Mine');
    expect(Page::query()->findOrFail($id)->name)->toBe('Other window')
        ->and(versionsOf($this->page))->toBe(2);

    KeptPageForms::reopen(EditPage::class, $this->page)->assertSet('data.name', 'Mine')->call('save')->assertHasNoFormErrors();

    expect(Page::query()->findOrFail($id)->name)->toBe('Mine')
        ->and(versionsOf($this->page))->toBe(3);
});

it('does not put its version over one that another window saved while it waited to try again', function (): void {
    $id = $this->page->getKey();
    $person = $this->person;
    $marks = $this->marks;
    Schema::create('same_page_rows', static function (Blueprint $table): void {
        $table->integer('id')->primary();
        $table->integer('value');
    });
    DB::table('same_page_rows')->insert(['id' => 0, 'value' => 0]);
    $form = Livewire::test(EditPage::class, ['record' => $id])->fillForm(['name' => 'Mine']);
    $attempts = 0;
    $deadlocks = 0;
    $rival = null;

    // The first save holds the page and then needs a row that is held by a process which needs the page.
    Event::listen(RecordSaved::class, static function () use (&$attempts, &$deadlocks, &$rival, $id, $marks): void {
        if (++$attempts > 1) {
            return;
        }

        $rival = inAnotherWindow(static function () use ($id, $marks): void {
            DB::beginTransaction();

            if (DB::connection()->getDriverName() === 'pgsql') {
                // PostgreSQL stops whoever looks for the deadlock first, which must be the save.
                DB::statement("set local deadlock_timeout = '20s'");
            }

            // MySQL stops whoever has written least.
            DB::table('same_page_rows')->insert(array_map(static fn (int $row): array => ['id' => $row, 'value' => 0], range(1, 2_000)));
            DB::table('same_page_rows')->where('id', 0)->update(['value' => 1]);
            touch($marks . '.holds-row');
            DB::table('pages')->where('id', $id)->lockForUpdate()->first(['id']);
            DB::rollBack();
        });
        appears($marks . '.holds-row');
        // Not Laravel's Sleep, which this test fakes.
        time_nanosleep(0, 300_000_000);

        try {
            DB::table('same_page_rows')->where('id', 0)->update(['value' => 2]);
        } catch (DeadlockException|QueryException $exception) {
            $deadlocks++;

            throw $exception;
        }
    });
    $pauses = 0;
    Sleep::fake();
    Sleep::whenFakingSleep(static function () use (&$pauses, &$rival, $id, $person): void {
        $pauses++;
        pcntl_waitpid((int) $rival, $status);
        saveInOtherWindow($id, $person);
    });

    $form->call('save')->assertOk()->assertSet('data.name', 'Mine')->assertNoRedirect();

    $savedAt = $form->get('newerOwnSaveAt');
    expect($savedAt)->toBeString()
        ->and([$deadlocks, $pauses])->toBe([1, 1])
        ->and(toldInThisWindow())->toBe([__('capell-admin::message.newer_save_blocked_own', ['time' => $savedAt])])
        ->and(KeptPageForms::sole()['name'])->toBe('Mine')
        ->and(Page::query()->findOrFail($id)->name)->toBe('Other window')
        ->and(versionsOf($this->page))->toBe(2)
        ->and(DB::transactionLevel())->toBe(0);
});

/** Types a new title and presses a button, which the browser sends in one request. */
function typeTitle(Testable $editor, Page $page, string $words, ?string $button = null): Testable
{
    return $editor->update(
        calls: array_map(static fn (string $method): array => ['method' => $method, 'params' => [], 'metadata' => []], array_values(array_filter(['autosave', $button]))),
        updates: [sprintf('data.translations.record-%s.title', $page->translations()->sole()->getKey()) => $words],
    );
}

it('publishes the last words by itself after the database stopped the save for a deadlock', function (): void {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL says it with another code; the test above covers it.');
    }

    $this->page->update(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $id = $this->page->getKey();
    $marks = $this->marks;
    Schema::create('same_page_rows', static function (Blueprint $table): void {
        $table->integer('id')->primary();
        $table->integer('value');
    });
    DB::table('same_page_rows')->insert(['id' => 0, 'value' => 0]);
    $editor = Livewire::test(EditPage::class, ['record' => $id]);
    $codes = [];
    $attempts = 0;
    $rival = null;
    // The save holds the page and then needs a row that is held by a process which needs the page.
    Event::listen(RecordSaved::class, static function () use (&$codes, &$attempts, &$rival, $id, $marks): void {
        if (++$attempts > 1) {
            return;
        }

        $rival = inAnotherWindow(static function () use ($id, $marks): void {
            DB::beginTransaction();
            // MySQL stops whoever has written least.
            DB::table('same_page_rows')->insert(array_map(static fn (int $row): array => ['id' => $row, 'value' => 0], range(1, 2_000)));
            DB::table('same_page_rows')->where('id', 0)->update(['value' => 1]);
            touch($marks . '.holds-row');
            DB::table('pages')->where('id', $id)->lockForUpdate()->first(['id']);
            DB::rollBack();
        });
        appears($marks . '.holds-row');
        time_nanosleep(0, 300_000_000);

        try {
            DB::table('same_page_rows')->where('id', 0)->update(['value' => 2]);
        } catch (QueryException $queryException) {
            $codes[] = $queryException->errorInfo[1] ?? null;

            throw $queryException;
        }
    });

    typeTitle($editor, $this->page, 'The last words', 'saveAndPublish')->assertOk();
    pcntl_waitpid((int) $rival, $status);

    expect($codes)->toBe([1213])
        ->and($attempts)->toBe(2)
        ->and(toldInThisWindow())->toBe([__('capell-admin::page_saving.saved_live')])
        ->and($this->page->translations()->sole()->title)->toBe('The last words')
        ->and(PageDraft::of($this->page))->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
});

it('says that the words are not kept while another process holds the page, and keeps them after it', function (): void {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL has no lock wait of its own unless it is set.');
    }

    $this->page->update(['visible_from' => now()->subDay(), 'visible_until' => null]);
    $id = $this->page->getKey();
    $marks = $this->marks;
    $title = $this->page->translations()->sole()->title;
    $editor = Livewire::test(EditPage::class, ['record' => $id]);
    Exceptions::fake();
    DB::statement('set session innodb_lock_wait_timeout = 1');
    $rival = inAnotherWindow(static function () use ($id, $marks): void {
        DB::beginTransaction();
        DB::table('pages')->where('id', $id)->lockForUpdate()->first(['id']);
        touch($marks . '.holds-page');
        appears($marks . '.let-go');
        DB::rollBack();
    });
    expect(appears($marks . '.holds-page'))->toBeTrue();
    $startedAt = microtime(true);

    typeTitle($editor, $this->page, 'The last words', 'saveAndPublish')->assertOk();
    $waited = microtime(true) - $startedAt;
    $told = toldInThisWindow();
    touch($marks . '.let-go');
    pcntl_waitpid($rival, $status);

    // One second for the first try and one to keep the words after it, and nothing tried over and over.
    expect($waited)->toBeLessThan(3.0)
        ->and($told)->toBe([__('capell-admin::message.save_stopped')])
        ->and($editor->get('wordsAreNotKept'))->toBeTrue()
        ->and($this->page->translations()->sole()->title)->toBe($title);

    Exceptions::assertReported(static fn (QueryException $exception): bool => str_contains($exception->getMessage(), '1205 Lock wait timeout exceeded'));

    $editor->call('autosave')->assertSet('wordsAreNotKept', false);
    expect(KeptPageForms::all()->count())->toBe(1);

    $editor->call('saveAndPublish');
    expect($this->page->translations()->sole()->title)->toBe('The last words')
        ->and(PageDraft::of($this->page))->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
});

it('waits by itself while another process adds a page, does the change once and mentions nobody', function (string $change, array $stored): void {
    $marks = $this->marks;
    $page = $this->page;
    $parent = $change === 'move' ? Page::factory()->createOne(['name' => 'Parent', 'site_id' => $page->site_id]) : null;
    $screen = match ($change) {
        'edit' => Livewire::test(EditPage::class, ['record' => $page->getKey()])->fillForm(['name' => 'Renamed']),
        'move' => Livewire::test(ListPages::class)->selectTableRecords([$page])
            ->mountAction(TestAction::make(BulkMovePagesBulkAction::class)->table()->bulk())->fillForm(['parent_id' => $parent?->getKey()]),
        default => Livewire::test(ListPages::class)->mountAction(TestAction::make($change === 'copy' ? ReplicatePageAction::class : 'delete')->table($page)),
    };
    toldInThisWindow();

    $other = inAnotherWindow(static function () use ($page, $marks): void {
        PageTreeLock::run(DB::connection(), static function () use ($page, $marks): void {
            Page::factory()->createOne(['name' => 'Added meanwhile', 'site_id' => $page->site_id, 'blueprint_id' => $page->blueprint_id, 'layout_id' => $page->layout_id]);
            touch($marks . '-held');
            time_nanosleep(1, 0);
        });
    });
    expect(appears($marks . '-held'))->toBeTrue();

    $change === 'edit' ? $screen->call('save') : $screen->callMountedAction();
    pcntl_waitpid($other, $status);

    expect(Page::query()->orderBy('name')->pluck('name')->all())->toBe($stored)
        ->and(Page::query()->whereKey($page->getKey())->value('parent_id'))->toBe($parent?->getKey())
        ->and(toldInThisWindow())->each->not->toBeIn([__('capell::message.page_tree_busy'), __('capell-admin::message.save_stopped'), __('capell-admin::message.save_may_be_incomplete')])
        ->and(DB::transactionLevel())->toBe(0);
})->with([
    'edit' => ['edit', ['Added meanwhile', 'Renamed']],
    'move' => ['move', ['Added meanwhile', 'Before', 'Parent']],
    'delete' => ['delete', ['Added meanwhile']],
    'copy' => ['copy', ['Added meanwhile', 'Before', 'Before (2)']],
]);
