<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Actions\Pages\SchedulePageAction;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\TableName;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('mariadb');

/**
 * A colleague saves the draft of a page just before this person's request locks the page. MariaDB from 11.6.2 on refuses
 * to lock a row that somebody changed since the transaction first read, so nothing may be read before that lock. It
 * needs a second connection whose save is committed, so SQLite cannot run it. Declared only in phpunit.mariadb.xml.
 */
beforeEach(function (): void {
    throw_unless(
        in_array(DB::connection()->getDriverName(), ['mysql', 'pgsql'], true) && DB::connection()->getDatabaseName() === 'capell_editor_race_test',
        RuntimeException::class,
        'Run with DB_CONNECTION=mysql DB_DATABASE=capell_editor_race_test against a disposable MariaDB server: vendor/bin/pest --configuration=phpunit.mariadb.xml',
    );
    throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start another process.');

    DB::connection()->getSchemaBuilder()->hasTable('pages');
    // The colleague needs rows that are committed, which the test's own transaction would keep locked.
    DB::rollBack();
    $this->previous = DB::getDefaultConnection();
    $name = 'db.transactions';
    app()->instance($name, new DatabaseTransactionsManager);
    config()->set('database.connections.draft_form_one', config('database.connections.' . $this->previous));
    config()->set('database.connections.draft_form_two', config('database.connections.' . $this->previous));
    DB::setDefaultConnection('draft_form_one');

    Role::findOrCreate('super_admin');
    $this->person = test()->actingAsAdmin()->authenticatedUser();
    $this->page = Page::factory()->createOne(['name' => 'Before', 'visible_from' => now()->subDay()]);
    Translation::factory()->translatable($this->page)->slug('draft-form')->createOne(['language_id' => $this->page->site->language_id]);
    $this->colleague = User::factory()->createOne(['name' => 'Colleague']);
    $this->colleague->assignRole('super_admin');
});

afterEach(function (): void {
    // What this test committed must not reach the next one.
    RefreshDatabaseState::$migrated = false;
    DB::setDefaultConnection($this->previous);
    DB::purge('draft_form_one');
    DB::purge('draft_form_two');
});

/**
 * Commits the work from another process, at the moment this one is about to take its first lock in a transaction.
 * Where another transaction locks before the one that is meant, $on names a column that only the right lock asks for.
 */
function justBeforeTheLock(Closure $work, string $on = ''): void
{
    $done = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$done, $work, $on): void {
        if ($done || DB::connection()->transactionLevel() === 0 || ! str_contains($sql, 'for update') || ! str_contains($sql, $on)) {
            return;
        }

        $done = true;
        $process = pcntl_fork();

        if ($process === 0) {
            DB::setDefaultConnection('draft_form_two');

            try {
                $work();
            } catch (Throwable $throwable) {
                fwrite(STDERR, $throwable::class . ': ' . $throwable->getMessage() . PHP_EOL);
            } finally {
                // An ordinary exit would close the connection this process shares with the test.
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        pcntl_waitpid($process, $status);
    });
}

function colleagueSavesTheDraft(int $page, int $colleague, string $revision): Closure
{
    return static fn (): ?PageDraft => SavePageDraftAction::run(
        Page::query()->findOrFail($page),
        User::query()->findOrFail($colleague),
        ['form' => ['name' => 'Theirs', '_writers' => [(string) $colleague]]],
        $revision,
    );
}

it('names the colleague and leaves their text alone when they save the draft at the same moment', function (Closure $act, array $keptApart): void {
    $form = Livewire::test(EditPage::class, ['record' => $this->page->getKey()])->fillForm(['name' => 'Mine one'])->callAction('saveDraft');
    $form->fillForm(['name' => 'Mine two']);

    toldSince();
    justBeforeTheLock(colleagueSavesTheDraft($this->page->getKey(), $this->colleague->getKey(), PageDraft::query()->sole()->revision));

    $act($form);

    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    $own = EditorScratchDraft::query()->where('user_id', $this->person->getKey())->get()->map(static fn (EditorScratchDraft $draft): mixed => $draft->payload['name'] ?? null)->all();

    expect(array_column($mailbox->pull(), 'title'))->toBe([__('capell-admin::page_drafts.saved_meanwhile', ['name' => 'Colleague'])])
        ->and(PageDraft::query()->sole()->parts['form']['name'])->toBe('Theirs')
        ->and($form->get('data.name'))->toBe('Mine two')
        ->and($own)->toBe($keptApart)
        ->and($this->page->fresh()->name)->toBe('Before');
})->with([
    'while the draft is saved' => [static fn (mixed $form): mixed => $form->callAction('saveDraft'), ['Mine two']],
    'while the draft is published' => [static fn (mixed $form): mixed => $form->call('save'), ['Mine two']],
    // They stay in the form, and typing on keeps them.
    'while the draft is thrown away' => [static fn (mixed $form): mixed => $form->callAction('discardPageDraft'), []],
]);

function pageIsSaved(Page $page): Closure
{
    $id = $page->getKey();

    return static fn (): int => DB::table('pages')->where('id', $id)->update(['updated_at' => now()->addMinute()]);
}

/** @return list<string> the titles of what the person was told since the last time this was asked */
function toldSince(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values(array_column($mailbox->pull(), 'title'));
}

it('settles the own words of an author when the page is saved at the same moment', function (): void {
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
    $desk = new PageDraftDesk;

    try {
        $desk->signIn($desk->author);
        $form = Livewire::test(EditPage::class, ['record' => $desk->page->getKey()])->fillForm(['name' => 'Mine one'])->call('autosave');
        $form->fillForm(['name' => 'Mine two']);

        expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Mine one');

        toldSince();
        justBeforeTheLock(pageIsSaved($desk->page), on: 'site_id');

        $form->call('autosave');

        expect(toldSince())->not->toContain(__('capell-admin::message.save_may_be_incomplete'))
            ->and(EditorScratchDraft::query()->get()->map(static fn (EditorScratchDraft $draft): mixed => $draft->payload['name'] ?? null)->all())->toBe(['Mine two'])
            ->and($desk->page->fresh()?->name)->toBe('Opening hours')
            ->and($desk->page->fresh()?->updated_at?->isFuture())->toBeTrue();
    } finally {
        $desk->close();
        app()->forgetInstance(PageReviewGuard::HANDLER);
    }
});

it('restores older words when the page is saved at the same moment', function (): void {
    $tab = fn (): mixed => Livewire::test(EditPage::class, ['record' => $this->page->getKey()]);
    $older = $tab();
    $tab()->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');
    $kept = EditorScratchDraft::query()->sole();
    $opened = $tab()->assertSet('data.name', 'Newer words');
    toldSince();
    justBeforeTheLock(pageIsSaved($this->page));

    $opened->call('restoreEditorScratchDraft', $this->page->getKey(), $kept->payload, $kept->getKey(), $kept->revision, $kept->content_hash)
        ->assertSet('data.name', 'Refused words');

    expect(toldSince())->not->toContain(__('capell-admin::message.save_may_be_incomplete'))
        ->and(KeptPageForms::sole()['name'])->toBe('Refused words');
});

it('deletes a recovered copy when the page is saved at the same moment', function (): void {
    SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $this->page,
        user: $this->person,
        locale: app()->getLocale(),
        payload: ['name' => 'Recovered'],
        context: 'page-editor:' . Str::uuid(),
    ));
    $panel = Livewire::test(PageScratchDraftPanel::class, ['pageId' => $this->page->getKey()]);
    justBeforeTheLock(pageIsSaved($this->page));

    $panel->call('discard')->assertNotified(__('capell-admin::scratch_drafts.discarded'));

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('does not throw away a draft that a colleague saved at the same moment', function (): void {
    $opened = SavePageDraftAction::run($this->page, $this->person, ['form' => ['name' => 'Opened']], null);
    justBeforeTheLock(colleagueSavesTheDraft($this->page->getKey(), $this->colleague->getKey(), $opened->revision));

    expect(fn (): mixed => DiscardPageDraftAction::run($this->page, $this->person, $opened->revision))->toThrow(PageDraftSavedMeanwhileException::class)
        ->and(PageDraft::query()->sole()->parts['form']['name'])->toBe('Theirs');
});

it('keeps a person’s own words when the page itself is saved at the same moment', function (): void {
    justBeforeTheLock(pageIsSaved($this->page));

    $result = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $this->page,
        user: $this->person,
        locale: 'en',
        payload: ['name' => 'My words'],
        context: 'page-editor:' . Str::uuid(),
    ));

    expect($result->wasSaved())->toBeTrue()
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('My words');
});

/** A draft of the live page whose date has come. */
function dueDraftOf(Page $page, User $person): PageDraft
{
    SavePageDraftAction::run($page, $person, ['form' => [...Livewire::test(EditPage::class, ['record' => $page->getKey()])->instance()->data, 'name' => 'Due words']], null);
    SchedulePageAction::run($page, $person, CarbonImmutable::now()->addMinute(), null, PageDraft::query()->sole()->revision);
    Date::setTestNow(now()->addMinutes(2));

    return PageDraft::query()->sole();
}

it('puts a due draft live once when the scheduler runs on two servers at the same moment', function (): void {
    dueDraftOf($this->page, $this->person);
    justBeforeTheLock(static fn (): int => PublishDuePageDraftsAction::run());

    $here = PublishDuePageDraftsAction::run();

    $names = DB::table('stored_events')->where('aggregate_uuid', $this->page->getAttribute('uuid'))->orderBy('aggregate_version')->pluck('event_properties')
        ->map(static fn (string $properties): mixed => data_get(json_decode($properties, true), 'state.attributes.name'))->all();

    expect($here)->toBe(0)
        ->and($this->page->fresh()->name)->toBe('Due words')
        ->and(array_count_values(array_filter($names))['Due words'] ?? 0)->toBe(1)
        ->and(PageDraft::query()->count())->toBe(0);
});

it('leaves a due draft alone when its date is taken away at that moment', function (): void {
    dueDraftOf($this->page, $this->person);
    justBeforeTheLock(static fn (): int => PageDraft::query()->update(['goes_live_at' => null, 'scheduled_by' => null]));

    expect(PublishDuePageDraftsAction::run())->toBe(0)
        ->and($this->page->fresh()->name)->toBe('Before')
        ->and(PageDraft::query()->count())->toBe(1);
});

it('tries a due draft again at once when the database stops it', function (): void {
    dueDraftOf($this->page, $this->person);
    $isStopped = false;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$isStopped): void {
        // In the transaction that publishes, which is inside the one that looks whether the draft is still due.
        if ($isStopped || DB::connection()->transactionLevel() < 2 || ! str_contains($sql, 'for update')) {
            return;
        }

        $isStopped = true;

        throw new PDOException('Deadlock found when trying to get lock; try restarting transaction');
    });

    expect(PublishDuePageDraftsAction::run())->toBe(1)
        ->and($isStopped)->toBeTrue()
        ->and($this->page->fresh()->name)->toBe('Due words');
});

it('leaves a due draft that a colleague saves at that moment, and puts their words live in the next run', function (): void {
    $due = dueDraftOf($this->page, $this->person);
    $form = [...$due->parts['form'], 'name' => 'Theirs'];
    [$page, $colleague, $revision] = [$this->page->getKey(), $this->colleague->getKey(), $due->revision];
    justBeforeTheLock(static fn (): ?PageDraft => SavePageDraftAction::run(Page::query()->findOrFail($page), User::query()->findOrFail($colleague), ['form' => $form], $revision));

    expect(PublishDuePageDraftsAction::run())->toBe(0)
        ->and($this->page->fresh()->name)->toBe('Before')
        ->and(PageDraft::query()->sole()->goes_live_at)->not->toBeNull();

    expect(PublishDuePageDraftsAction::run())->toBe(1)
        ->and($this->page->fresh()->name)->toBe('Theirs');
});

it('refuses a date for a draft that a colleague saved at that moment', function (): void {
    $opened = SavePageDraftAction::run($this->page, $this->person, ['form' => ['name' => 'Opened']], null);
    justBeforeTheLock(colleagueSavesTheDraft($this->page->getKey(), $this->colleague->getKey(), $opened->revision));

    expect(function (): void {
        SchedulePageAction::run($this->page, $this->person, CarbonImmutable::now()->addDay(), null, PageDraft::query()->sole()->revision);
    })->toThrow(PageDraftSavedMeanwhileException::class)
        ->and(PageDraft::query()->sole()->goes_live_at)->toBeNull();
});

it('adds the date to drafts that are there already, and keeps them when the update is taken back and run again', function (): void {
    SavePageDraftAction::run($this->page, $this->person, ['form' => ['name' => 'Kept']], null);
    $migration = require dirname(__DIR__, 3) . '/core/database/migrations/2026_12_26_000010_let_page_drafts_go_live_at_a_date.php';
    Schema::table('page_drafts', static function (Blueprint $table): void {
        $table->dropForeign(TableName::index('page_drafts', 'scheduled_by', 'foreign'));
        $table->dropColumn(['scheduled_by']);
    });
    Schema::table('page_drafts', static function (Blueprint $table): void {
        $table->dropColumn('goes_live_at');
    });

    $migration->up();
    $migration->down();
    $migration->up();

    expect(Schema::hasColumns('page_drafts', ['goes_live_at', 'scheduled_by']))->toBeTrue()
        ->and(PageDraft::query()->sole()->parts['form']['name'])->toBe('Kept')
        ->and(PageDraft::query()->sole()->goes_live_at)->toBeNull();
});
