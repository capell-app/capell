<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Events\PublicationTransitioned;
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
            $editor->get('notSavedMessages')[$button === null ? 'words-not-kept' : 'save-stopped'] => __('capell-admin::message.save_stopped'),
        ]);

    $this->timesBusy = 0;
    $editor->call('autosave');

    expect(titleInDraft($page))->toBe('The last words')
        ->and($editor->get('wordsAreNotKept'))->toBeFalse()
        ->and(shownTitles())->toBe([]);
})->with('busy databases')->with(['typing' => null, 'publishing' => 'save']);

it('leaves the message alone while the words stay refused, and has a new one when later words are refused', function (): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 99, message: BUSY_LOCK_WAIT);
    typeAndPress($editor, titleField($page), 'The last words');
    $first = array_column(shownMessages(), 'id');

    $editor->call('autosave')->assertNotDispatched('close-notification');

    expect($first)->toHaveCount(1)
        ->and(array_column(shownMessages(), 'id'))->toBe($first);

    $this->timesBusy = 0;
    $editor->call('save');
    shownMessages();
    $this->timesBusy = 99;
    typeAndPress($editor, titleField($page), 'Words after it');
    $second = array_column(shownMessages(), 'id');

    expect($second)->toHaveCount(1)
        ->and($second)->not->toBe($first);
});

it('says that a save was undone with a message of its own each time', function (): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    Event::listen(RecordSaved::class, static fn () => throw (new Halt)->rollBackDatabaseTransaction());

    typeAndPress($editor, titleField($page), 'The last words', 'save');
    [$first] = array_column(shownMessages(), 'id');
    $editor->call('save')->assertDispatched('close-notification', id: $first);
    [$second] = array_column(shownMessages(), 'id');

    expect($second)->not->toBe($first);
});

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

it('goes on from the words it kept when it is stopped twice in a row', function (): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('public_read_owed_withdrawals', times: 1, message: BUSY_DEADLOCK);
    $isRefused = false;
    // The second run is stopped where it locks the draft, before it keeps anything itself.
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$isRefused): void {
        if (test()->refusals === 1 && ! $isRefused && DB::transactionLevel() > 1 && str_contains($sql, 'page_drafts')) {
            $isRefused = true;

            throw new QueryException('testing', $sql, $bindings, new PDOException(BUSY_DEADLOCK));
        }
    });

    typeAndPress($editor, titleField($page), 'The last words', 'save')->assertSet(titleField($page), 'The last words');

    expect($isRefused)->toBeTrue()
        ->and(shownTitles())->toHaveCount(1)->not->toContain(__('capell-admin::page_drafts.gone_meanwhile'))
        ->and($page->translations()->sole()->title)->toBe('The last words')
        ->and(PageDraft::of($page))->toBeNull()
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('goes on from the draft after it moved the refused words of another tab out of it', function (): void {
    $page = pageWithLiveWords();
    $here = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    typeAndPress($here, titleField($page), 'Words of this tab');
    $draft = PageDraft::of($page);
    assert($draft instanceof PageDraft);
    SavePageDraftAction::run($page, auth()->user(), ['form' => [...$draft->parts['form'], 'name' => 'Other tab', '_capell_refused_in' => 'other-tab']], $draft->revision);
    refuseInserts('page_drafts', times: 1, message: BUSY_DEADLOCK);

    typeAndPress($here, titleField($page), 'The last words')->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(1)
        ->and(shownTitles())->toBe([])
        ->and(titleInDraft($page))->toBe('The last words')
        // The other tab's words, and no second copy of this one's.
        ->and(EditorScratchDraft::query()->count())->toBe(1);
});

it('says nothing to somebody who only typed when the last run kept the words', function (): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 1, message: BUSY_LOCK_WAIT);

    typeAndPress($editor, titleField($page), 'The last words')->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(1)
        ->and(titleInDraft($page))->toBe('The last words')
        ->and($editor->get('wordsAreNotKept'))->toBeFalse()
        ->and(shownTitles())->toBe([]);
});

it('has nothing left to keep once the refused words are published', function (string $button): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 99, message: BUSY_LOCK_WAIT);
    typeAndPress($editor, titleField($page), 'The last words');
    expect($editor->get('wordsAreNotKept'))->toBeTrue();
    $this->timesBusy = 0;

    // The editor's own repeat stops when this is no longer set.
    $editor->call($button)->assertSet('wordsAreNotKept', false);

    expect($page->translations()->sole()->title)->toBe('The last words')
        ->and(PageDraft::of($page))->toBeNull();
})->with('publish buttons');

it('does not do the work of a button again when the words after it are refused', function (): void {
    $page = pageWithLiveWords();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    refuseInserts('page_drafts', times: 99, message: BUSY_LOCK_WAIT);
    typeAndPress($editor, titleField($page), 'The last words');
    $editor->mountAction('unpublishPage');
    shownMessages();
    [$this->refusals, $this->timesBusy] = [0, 1];
    $timesUnpublished = 0;
    Event::listen(PublicationTransitioned::class, static function () use (&$timesUnpublished): void {
        $timesUnpublished++;
    });

    // The editor's own repeat waited behind the button, and goes in the same request.
    $editor->update(calls: [
        ['method' => 'callMountedAction', 'params' => [], 'metadata' => []],
        ['method' => 'autosave', 'params' => [], 'metadata' => []],
    ])->assertSet(titleField($page), 'The last words');

    expect($this->refusals)->toBe(1)
        ->and($page->refresh()->visible_until)->not->toBeNull()
        ->and($timesUnpublished)->toBe(1)
        ->and(shownTitles())->toBe([__('capell-admin::message.unpublished_notification')])
        ->and($editor->get('wordsAreNotKept'))->toBeTrue();

    $editor->call('autosave')->assertSet('wordsAreNotKept', false);

    expect(titleInDraft($page))->toBe('The last words');
});

it('still knows its own draft when something undid a schedule without an error', function (): void {
    $page = pageWithLiveWords();
    $page->update(['visible_from' => now()->addCentury()]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    Event::listen(RecordSaved::class, static fn () => throw (new Halt)->rollBackDatabaseTransaction());

    typeAndPress($editor, titleField($page), 'The last words');
    $editor->callAction('schedulePublish', ['publish_at' => now()->addDays(2)->startOfMinute()->toDateTimeString()]);
    expect(shownTitles())->toBe([__('capell-admin::message.save_undone')])
        ->and(titleInDraft($page))->toBe('The last words');

    typeAndPress($editor, titleField($page), 'Words after it');

    expect(shownTitles())->toBe([])
        ->and(titleInDraft($page))->toBe('Words after it')
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});
