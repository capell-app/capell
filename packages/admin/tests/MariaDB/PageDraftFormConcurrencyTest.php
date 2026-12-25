<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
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

/** Commits the work from another process, at the moment this one is about to take its first lock in a transaction. */
function justBeforeTheLock(Closure $work): void
{
    $done = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$done, $work): void {
        if ($done || DB::connection()->transactionLevel() === 0 || ! str_contains($sql, 'for update')) {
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

it('names the colleague and keeps both texts when they save the draft at the same moment', function (Closure $act, bool $keepsMine): void {
    $form = Livewire::test(EditPage::class, ['record' => $this->page->getKey()])->fillForm(['name' => 'Mine one'])->call('autosave');
    $form->fillForm(['name' => 'Mine two']);

    resolve(NotificationMailbox::class)->flush();
    justBeforeTheLock(colleagueSavesTheDraft($this->page->getKey(), $this->colleague->getKey(), PageDraft::query()->sole()->revision));

    $act($form);

    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    $own = EditorScratchDraft::query()->where('user_id', $this->person->getKey())->get()->map(static fn (EditorScratchDraft $draft): mixed => $draft->payload['name'] ?? null)->all();

    expect(array_column($mailbox->pull(), 'title'))->toBe([__('capell-admin::page_drafts.saved_meanwhile', ['name' => 'Colleague'])])
        ->and(PageDraft::query()->sole()->parts['form']['name'])->toBe('Theirs')
        ->and($form->get('data.name'))->toBe('Mine two')
        ->and($own)->toBe($keepsMine ? ['Mine two'] : [])
        ->and($this->page->fresh()->name)->toBe('Before');
})->with([
    'while the page keeps what is typed' => [static fn (mixed $form): mixed => $form->call('autosave'), true],
    'while the page is saved' => [static fn (mixed $form): mixed => $form->call('save'), true],
    'while the changes are thrown away' => [static fn (mixed $form): mixed => $form->callAction('discardMyChanges'), false],
]);

it('does not throw away a draft that a colleague saved at the same moment', function (): void {
    $opened = SavePageDraftAction::run($this->page, $this->person, ['form' => ['name' => 'Opened']], null);
    justBeforeTheLock(colleagueSavesTheDraft($this->page->getKey(), $this->colleague->getKey(), $opened->revision));

    expect(fn (): mixed => DiscardPageDraftAction::run($this->page, $this->person, $opened->revision))->toThrow(PageDraftSavedMeanwhileException::class)
        ->and(PageDraft::query()->sole()->parts['form']['name'])->toBe('Theirs');
});

it('keeps a person’s own words when the page itself is saved at the same moment', function (): void {
    $page = $this->page->getKey();
    justBeforeTheLock(static fn (): int => DB::table('pages')->where('id', $page)->update(['updated_at' => now()->addMinute()]));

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
