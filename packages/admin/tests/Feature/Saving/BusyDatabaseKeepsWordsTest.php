<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Notifications\NotificationMailbox;
use Filament\Resources\Events\RecordSaved;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

const BUSY_SQLITE = 'SQLSTATE[HY000]: General error: 5 database is locked';
const BUSY_DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';
const BUSY_LOCK_WAIT = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction';

dataset('busy databases', [
    'SQLite, locked' => BUSY_SQLITE,
    'MySQL, deadlock' => BUSY_DEADLOCK,
    'MySQL, lock wait timeout' => BUSY_LOCK_WAIT,
]);

// MySQL says 1205 after a wait of its own, which nobody is made to sit through again.
dataset('refusals at once', ['SQLite, locked' => BUSY_SQLITE, 'MySQL, deadlock' => BUSY_DEADLOCK]);

dataset('publish buttons', ['save', 'saveAndPublish']);

beforeEach(function (): void {
    // As with the public site installed: a save clears caches, and first writes down that it has to.
    Translation::saved(static fn () => resolve(AfterSave::class)->once('words', static fn (): null => null));
    test()->actingAsAdmin();
    Sleep::fake();
    Exceptions::fake();
    $this->refusals = 0;
    $this->timesBusy = 0;
});

/** The database refuses this many inserts into the table, each after the given wait. */
function refuseInserts(string $table, int $times, string $message, int $secondsWaited = 0): void
{
    test()->timesBusy = $times;

    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($table, $message, $secondsWaited): void {
        if (test()->timesBusy < 1 || preg_match('/^insert (or ignore )?into ["`]' . $table . '["`]/', $sql) !== 1) {
            return;
        }

        test()->timesBusy--;
        test()->refusals++;
        Date::setTestNow(now()->addSeconds($secondsWaited));

        throw new QueryException('testing', $sql, $bindings, new PDOException($message));
    });
}

function pageWithLiveWords(): Page
{
    return Page::factory()->withTranslations()->createOne(['name' => 'Before', 'visible_from' => now()->subDay(), 'visible_until' => null]);
}

function titleField(Page $page): string
{
    return sprintf('data.translations.record-%s.title', $page->translations()->sole()->getKey());
}

/**
 * What the browser sends when somebody types and then presses a button: the words, the autosave and the button
 * go in one request.
 */
function typeAndPress(Testable $editor, string $field, string $words, ?string $button = null): Testable
{
    return $editor->update(
        calls: array_map(
            static fn (string $method): array => ['method' => $method, 'params' => [], 'metadata' => []],
            array_values(array_filter(['autosave', $button])),
        ),
        updates: [$field => $words],
    );
}

/** @return list<array<string, mixed>> */
function shownMessages(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values($mailbox->pull());
}

/** @return list<string> */
function shownTitles(): array
{
    return array_column(shownMessages(), 'title');
}

function titleInDraft(Page $page): ?string
{
    $translations = KeptPageForm::shared(PageDraft::of($page))?->payload['translations'] ?? null;

    return is_array($translations) ? array_values($translations)[0]['title'] : null;
}

it('publishes by itself what a busy database refused at first', function (string $message, string $button): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('public_read_owed_withdrawals', times: 1, message: $message);

    typeAndPress($editor, titleField($page), 'The last words', $button)->assertOk()->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(1)
        ->and($page->translations()->sole()->title)->toBe('The last words')
        ->and(shownTitles())->toHaveCount(1)->not->toContain(__('capell-admin::message.save_stopped'))
        ->and(PageDraft::of($page))->toBeNull()
        ->and(EditorScratchDraft::query()->count())->toBe(0);
})->with('refusals at once')->with('publish buttons');

it('never says published when the words are not live, and keeps them in the box and in the draft', function (string $message, string $button): void {
    $page = pageWithLiveWords();
    $title = $page->translations()->sole()->title;
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('public_read_owed_withdrawals', times: 99, message: $message);

    typeAndPress($editor, titleField($page), 'The last words', $button)->assertOk()->assertSet(titleField($page), 'The last words');
    $messages = shownMessages();

    expect($page->translations()->sole()->title)->toBe($title)
        ->and(array_column($messages, 'title'))->toBe([__('capell-admin::message.save_stopped')])
        ->and(array_column($messages, 'body'))->toBe([__('capell-admin::message.publish_stopped_body')])
        ->and(titleInDraft($page))->toBe('The last words')
        ->and(EditorScratchDraft::query()->count())->toBe(0);

    $this->timesBusy = 0;
    $editor->call($button)->assertHasNoFormErrors();

    expect($page->translations()->sole()->title)->toBe('The last words')
        ->and(PageDraft::of($page))->toBeNull()
        ->and(shownTitles())->toHaveCount(1)->not->toContain(__('capell-admin::message.save_stopped'));
})->with('busy databases')->with('publish buttons');

it('keeps the words by itself when a busy database refused the draft at first', function (string $message): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 2, message: $message);

    typeAndPress($editor, titleField($page), 'The last words')->assertOk()->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(2)
        ->and(titleInDraft($page))->toBe('The last words')
        ->and($editor->get('wordsAreNotKept'))->toBeFalse()
        ->and(shownTitles())->toBe([]);
})->with('refusals at once');

it('says that the words are not saved while the draft stays refused, and keeps them once it is not', function (string $message, ?string $button): void {
    $page = pageWithLiveWords();
    $title = $page->translations()->sole()->title;
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 99, message: $message);

    typeAndPress($editor, titleField($page), 'The last words', $button)->assertOk()->assertSet(titleField($page), 'The last words');

    expect(PageDraft::of($page))->toBeNull()
        ->and($page->translations()->sole()->title)->toBe($title)
        ->and($editor->get('wordsAreNotKept'))->toBeTrue()
        ->and(array_column(shownMessages(), 'title', 'id'))->toBe([
            $button === null ? 'words-not-kept' : 'save-stopped' => __('capell-admin::message.save_stopped'),
        ]);

    $this->timesBusy = 0;
    $editor->call('autosave');

    expect(titleInDraft($page))->toBe('The last words')
        ->and($editor->get('wordsAreNotKept'))->toBeFalse()
        ->and(shownTitles())->toBe([]);
})->with('busy databases')->with(['typing' => null, 'publishing' => 'save']);

it('does not make somebody wait again after a long wait', function (string $message): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('public_read_owed_withdrawals', times: 99, message: $message, secondsWaited: 50);

    typeAndPress($editor, titleField($page), 'The last words', 'save')->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(1)
        ->and(shownTitles())->toBe([__('capell-admin::message.save_stopped')]);
})->with(['SQLite' => BUSY_SQLITE, 'MySQL' => BUSY_LOCK_WAIT]);

it('does not say published when something undid the save without an error', function (string $button): void {
    $page = pageWithLiveWords();
    $title = $page->translations()->sole()->title;
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $isUndone = true;
    Event::listen(RecordSaved::class, static function () use (&$isUndone): void {
        throw_if($isUndone, (new Halt)->rollBackDatabaseTransaction());
    });

    typeAndPress($editor, titleField($page), 'The last words', $button)->assertSet(titleField($page), 'The last words');

    expect($page->translations()->sole()->title)->toBe($title)
        ->and(shownTitles())->toBe([__('capell-admin::message.save_undone')])
        ->and(titleInDraft($page))->toBe('The last words');

    $isUndone = false;
    $editor->call($button);

    expect($page->translations()->sole()->title)->toBe('The last words');
})->with('publish buttons');
