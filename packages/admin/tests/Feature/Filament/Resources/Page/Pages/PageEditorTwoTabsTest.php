<?php

declare(strict_types=1);

use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Subscriber\Contracts\Subscriber;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

afterEach(function (): void {
    Date::setTestNow();
});

function twoTabsPage(): Page
{
    return Page::factory()->withTranslations()->createOne([
        'name' => 'First name',
        'visible_from' => now()->subDay(),
        'visible_until' => null,
    ]);
}

function openTab(Page $page): Testable
{
    return Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSuccessful();
}

/** @return string|list<TestAction> */
function answerWith(string $answer): string|array
{
    return $answer === 'useSavedPage' ? [TestAction::make('resolveStaleAutosave'), TestAction::make('useSavedPage')] : $answer;
}

/** @return list<mixed> */
function namesInHistory(Page $page): array
{
    return array_values(StoredEvent::query()
        ->where('aggregate_uuid', $page->getAttribute('uuid'))
        ->orderBy('aggregate_version')
        ->toBase()
        ->pluck('event_properties')
        ->map(fn (mixed $properties): mixed => data_get(json_decode((string) $properties, true), 'state.attributes.name'))
        ->filter()
        ->all());
}

/** The refusal, with the time the other tab's save was made. */
function assertRefusedForOwnNewerSave(Testable $tab): Testable
{
    $time = $tab->get('newerOwnSaveAt');
    expect($time)->toBeString();

    return $tab->assertSet('newerSaveBy', null)
        ->assertNotified(__('capell-admin::message.newer_save_blocked_own', ['time' => $time]));
}

it('refuses older words from one tab after the same person saved newer ones in another', function (string $method): void {
    $page = twoTabsPage();
    $older = openTab($page);

    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();

    assertRefusedForOwnNewerSave($older->fillForm(['name' => 'Older words'])->call($method))
        ->assertSchemaStateSet(['name' => 'Older words']);

    expect($page->refresh()->name)->toBe('Newer words')
        ->and(KeptPageForms::sole()['name'])->toBe('Older words');

    // Reloading asks which of the two to keep.
    openTab($page)->assertSet('defaultAction', 'resolveStaleAutosave');
})->with(['save', 'saveAndPublish', 'saveFormOnly', 'saveAsDraft']);

it('refuses them when the newer save changed only the text of a language', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page);
    $key = array_key_first($newer->get('data.translations'));

    $newer->set(sprintf('data.translations.%s.title', $key), 'Newer title')->call('save')->assertHasNoFormErrors();
    assertRefusedForOwnNewerSave($older->fillForm(['name' => 'Older words'])->call('save'));

    expect($page->translations()->firstOrFail()->title)->toBe('Newer title');
});

it('goes by what was saved for content that records no versions, such as an article', function (): void {
    $page = twoTabsPage();
    StoredEvent::query()->toBase()->delete();
    $older = openTab($page);

    Date::setTestNow(now()->addMinute());
    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    StoredEvent::query()->toBase()->delete();

    assertRefusedForOwnNewerSave($older->fillForm(['name' => 'Older words'])->call('save'));

    expect($page->refresh()->name)->toBe('Newer words');
});

it('names the colleague who saved only the text of such content', function (): void {
    $page = twoTabsPage();
    StoredEvent::query()->toBase()->delete();
    $older = openTab($page);
    $person = Auth::user();
    assert($person instanceof User);

    Date::setTestNow(now()->addMinute());
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Sam']));
    $page->translations()->firstOrFail()->update(['title' => 'Words of Sam']);
    StoredEvent::query()->toBase()->delete();
    test()->actingAs($person);

    $older->fillForm(['name' => 'Older words'])->call('save')
        ->assertNotified(__('capell-admin::message.newer_save_blocked', ['name' => 'Sam']));

    expect($page->translations()->firstOrFail()->title)->toBe('Words of Sam');
});

it('keeps every saved version in History', function (): void {
    $page = twoTabsPage();

    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    openTab($page)->fillForm(['name' => 'Later words'])->call('save')->assertHasNoFormErrors();

    expect(namesInHistory($page))->toContain('Newer words')->toContain('Later words');
});

it('saves again and again in one tab', function (): void {
    $page = twoTabsPage();
    $tab = openTab($page);

    foreach (['Once', 'Twice', 'Three times'] as $name) {
        $tab->fillForm(['name' => $name])->call('save')->assertHasNoFormErrors()->assertSet('newerSaveBy', null)->assertSet('newerOwnSaveAt', null);

        expect($page->refresh()->name)->toBe($name);
    }
});

it('saves in a tab whose own publish panel changed when the page is live', function (): void {
    $page = twoTabsPage();
    $tab = openTab($page);

    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->callAction('unpublish');
    $sent = collect(data_get($panel->effects, 'dispatches'))->firstWhere('name', 'editor-record-changed-here');
    $tab->dispatch('editor-record-changed-here', ...$sent['params']);

    expect($page->refresh()->visible_until)->not->toBeNull();

    $tab->fillForm(['name' => 'After the panel'])->call('saveFormOnly')->assertSet('newerSaveBy', null)->assertSet('newerOwnSaveAt', null);

    expect($page->refresh()->name)->toBe('After the panel');
});

it('saves after the editor itself changed the kind of content', function (): void {
    $page = twoTabsPage();
    $tab = openTab($page);

    $tab->call('pageTypeContentStructureUpdated', ContentStructure::Blocks);
    $tab->fillForm(['name' => 'After the change'])->call('save')->assertSet('newerSaveBy', null)->assertSet('newerOwnSaveAt', null);

    expect($page->refresh()->name)->toBe('After the change');
});

it('still refuses older words after their own tab takes the page down', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();

    $older->fillForm(['name' => 'Older words'])->callAction('unpublishPage')->assertHasNoActionErrors();
    assertRefusedForOwnNewerSave($older->call('save'));

    expect($page->refresh()->name)->toBe('Newer words');
});

it('saves after nobody signed in, such as a scheduled job, saved the page', function (): void {
    $page = twoTabsPage();
    $tab = openTab($page);
    $person = Auth::user();
    assert($person instanceof User);

    Auth::logout();
    Page::query()->whereKey($page->getKey())->sole()->update(['name' => 'Saved by a job']);
    test()->actingAs($person);

    $tab->fillForm(['name' => 'Latest words'])->call('save')->assertHasNoFormErrors()->assertSet('newerSaveBy', null)->assertSet('newerOwnSaveAt', null);

    expect($page->refresh()->name)->toBe('Latest words');
});

it('does not speak of a newer version after the person deleted and restored their own page', function (bool $changedSince): void {
    $page = twoTabsPage();
    openTab($page)->fillForm(['name' => 'Not saved yet'])->call('autosave');

    $page->refresh()->delete();
    expect(RestorePageCascadeAction::run($page->refresh()))->toBeTrue();

    if ($changedSince) {
        $page->refresh()->update(['name' => 'Really newer']);
    }

    $reopened = openTab($page);

    if ($changedSince) {
        $reopened->assertSet('defaultAction', 'resolveStaleAutosave');
    } else {
        $reopened->assertSet('defaultAction', null)->assertSchemaStateSet(['name' => 'Not saved yet']);
    }
})->with(['nothing changed' => false, 'words changed since' => true]);

it('records no version when a page with versions is deleted and restored unchanged', function (): void {
    $page = twoTabsPage();
    openTab($page)->fillForm(['name' => 'Saved once'])->call('save')->assertHasNoFormErrors();
    $version = RecordSaves::version($page);

    $page->refresh()->delete();
    expect(RestorePageCascadeAction::run($page->refresh()))->toBeTrue()
        ->and($version)->toBeGreaterThan(0)
        ->and(RecordSaves::version($page))->toBe($version);
});

it('keeps the refused words when the other tab goes on writing and saves again', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');

    $newer->fillForm(['name' => 'Newest words'])->call('autosave');

    expect(KeptPageForms::all()->pluck('name')->sort()->values()->all())->toBe(['Newest words', 'Refused words']);

    $newer->call('save')->assertHasNoFormErrors();

    $kept = EditorScratchDraft::query()->sole();
    expect($kept->payload['name'])->toBe('Refused words')
        ->and($page->refresh()->name)->toBe('Newest words');

    // The reloaded editor offers them, and they go back in the form as they were.
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->id, 'currentContext' => 'page-editor'])
        ->assertSee(__('capell-admin::scratch_drafts.restore'));
    openTab($page)
        ->call('restoreEditorScratchDraft', $page->id, $kept->payload, $kept->id, $kept->revision, $kept->content_hash)
        ->assertSchemaStateSet(['name' => 'Refused words']);
});

it('keeps one set of refused words for each tab, however often the tabs take turns', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save');
    $older->fillForm(['name' => 'Refused words'])->call('save');

    foreach (['one', 'two', 'three'] as $turn) {
        $newer->fillForm(['name' => 'Newer ' . $turn])->call('autosave');
        $older->fillForm(['name' => 'Refused ' . $turn])->call('autosave');
    }

    $newer->fillForm(['name' => 'Newer last'])->call('autosave');

    expect(KeptPageForms::all()->pluck('name')->sort()->values()->all())->toBe(['Newer last', 'Refused three']);
});

it('shows the newest words rather than keep an old form when the page is saved again before the question is answered', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save');
    $older->fillForm(['name' => 'Refused words'])->call('save');

    $asked = openTab($page)->assertSet('autosaveIsStale', true);
    Date::setTestNow(now()->addMinute());
    $newer->fillForm(['name' => 'Newest words'])->call('save')->assertHasNoFormErrors();

    $asked->callAction([
        TestAction::make('resolveStaleAutosave'),
        TestAction::make('useSavedPage'),
    ])->assertSet('data.name', 'Newest words');

    $asked->call('save');
    expect($page->refresh()->name)->toBe('Newest words');
});

it('leaves what the other tab has not published yet alone when this tab is refused', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $newer->fillForm(['name' => 'Not published yet'])->call('autosave');

    assertRefusedForOwnNewerSave($older->fillForm(['name' => 'Refused words'])->call('save'));
    $older->fillForm(['name' => 'Refused, typed on'])->call('autosave');

    expect(KeptPageForms::all()->pluck('name')->sort()->values()->all())
        ->toBe(['Not published yet', 'Refused, typed on']);

    // Either tab, reloaded, shows the one and offers the other.
    openTab($page)->assertSchemaStateSet(['name' => 'Not published yet']);
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->id, 'currentContext' => 'page-editor'])
        ->assertSee(__('capell-admin::scratch_drafts.restore'));

    $newer->call('save')->assertHasNoFormErrors();
    expect(KeptPageForms::sole()['name'])->toBe('Refused, typed on')
        ->and($page->refresh()->name)->toBe('Not published yet');
});

it('takes refused words for this tab’s own once it opened with them', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');

    openTab($page)->callAction('resolveStaleAutosave')->call('save')->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Refused words')
        ->and(KeptPageForms::all()->count())->toBe(0);
});

it('answers only for the words it asked about when another tab stored others since', function (string $answer): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');
    $asked = openTab($page)->assertSet('autosaveIsStale', true);

    $newer->fillForm(['name' => 'Typed since'])->call('autosave');
    $asked->callAction(answerWith($answer))
        ->assertNotified(__('capell-admin::scratch_drafts.stale_changed'))
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', 'Typed since');

    expect(KeptPageForms::all()->pluck('name')->sort()->values()->all())->toBe(['Refused words', 'Typed since']);
})->with(['resolveStaleAutosave', 'useSavedPage']);

it('asks again when the words another tab stored since are older than the page too', function (string $answer, string $name): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $another = openTab($page);
    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'One'])->call('autosave');
    $asked = openTab($page)->assertSet('autosaveIsStale', true);
    // Words of a third tab are kept beside the draft, so only the tab they came from can change them there.
    $another->fillForm(['name' => 'Third tab'])->call('autosave');
    expect(KeptPageForms::all()->pluck('name')->all())->toBe(['One', 'Third tab']);
    EditorScratchDraft::query()->delete();
    $older->fillForm(['name' => 'Two'])->call('autosave');

    $asked->callAction(answerWith($answer))->assertSet('autosaveIsStale', true)->assertActionMounted('resolveStaleAutosave');
    expect(KeptPageForms::sole()['name'])->toBe('Two');

    ($answer === 'useSavedPage' ? $asked->callAction(TestAction::make('useSavedPage')) : $asked->callMountedAction())
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', $name);
})->with([
    'keep mine' => ['resolveStaleAutosave', 'Two'],
    'use the published version' => ['useSavedPage', 'Newer words'],
]);

it('goes on from the page as it is now when another tab saved it before the question was answered', function (string $answer): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');
    $asked = openTab($page)->assertSet('autosaveIsStale', true);
    Date::setTestNow(now()->addMinute());
    $newer->fillForm(['name' => 'Published since'])->call('save')->assertHasNoFormErrors();
    $newer->fillForm(['name' => 'Typed since'])->call('autosave');

    $asked->callAction(answerWith($answer))->assertSet('data.name', 'Typed since')
        ->call('save')->assertHasNoFormErrors()->assertSet('newerOwnSaveAt', null);

    expect($page->refresh()->name)->toBe('Typed since')
        ->and(KeptPageForms::sole()['name'])->toBe('Refused words');
})->with(['resolveStaleAutosave', 'useSavedPage']);

it('does not go on from its own save when something undid that save', function (): void {
    $page = twoTabsPage();
    $tab = openTab($page);
    app()->bind(Subscriber::class, fn (): Subscriber => new class implements Subscriber
    {
        public function handle(string $event, object $context): void
        {
            throw (new Halt)->rollBackDatabaseTransaction();
        }
    });
    CapellCore::subscriberManager()->subscribe(Subscriber::class);
    $tab->fillForm(['name' => 'Undone'])->call('save');
    CapellCore::subscriberManager()->unsubscribe(Subscriber::class);
    expect($page->refresh()->name)->toBe('First name');

    openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();

    assertRefusedForOwnNewerSave($tab->fillForm(['name' => 'Older words'])->call('save'));
    expect($page->refresh()->name)->toBe('Newer words');
});

it('says so when the words it asked about were set aside meanwhile', function (): void {
    $page = twoTabsPage();
    $older = openTab($page);
    $newer = openTab($page)->fillForm(['name' => 'Newer words'])->call('save')->assertHasNoFormErrors();
    $older->fillForm(['name' => 'Refused words'])->call('save');
    $asked = openTab($page)->assertSet('autosaveIsStale', true);
    Date::setTestNow(now()->addMinute());
    $newer->fillForm(['name' => 'Published since'])->call('save')->assertHasNoFormErrors();

    $asked->callAction('resolveStaleAutosave')
        ->assertNotified(__('capell-admin::scratch_drafts.stale_moved'))
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', 'Published since');
    expect(KeptPageForms::sole()['name'])->toBe('Refused words');

    $asked->fillForm(['name' => 'Goes on'])->call('save')->assertHasNoFormErrors()->assertSet('newerOwnSaveAt', null);
});

it('sets refused words aside also when they are stored while this tab waits to store its own', function (string $does): void {
    $page = twoTabsPage();
    $tab = openTab($page)->fillForm(['name' => 'Mine'])->call('autosave');
    $level = DB::transactionLevel();
    $isWaiting = true;

    // The first look at the page in a transaction is the one that waits for the other tab to finish.
    DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$isWaiting, $level): void {
        if ($isWaiting && $connection->transactionLevel() > $level && preg_match('/^select .* from ["`]pages["`]/', $query) === 1) {
            $isWaiting = false;
            $draft = PageDraft::query()->sole();
            $draft->update([
                'parts' => ['form' => [...(array) $draft->part('form'), 'name' => 'Refused words', '_capell_refused_in' => 'the other tab']],
                'revision' => (string) Str::uuid(),
            ]);
        }
    });

    $tab->set('data.name', 'Mine, typed on')->call($does);

    expect($isWaiting)->toBeFalse()
        ->and(KeptPageForms::all()->pluck('name'))->toContain('Refused words');
})->with(['autosave', 'save']);
