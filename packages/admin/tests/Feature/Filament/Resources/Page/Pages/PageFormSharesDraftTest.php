<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Fixtures\Publishing\HeldDraftPart;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftUploads;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The page form and every other editor of a page work on the same draft. What somebody saves there must never reach the
 * live page before it is published, never replace a colleague's words, and never go live in halves.
 */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    [$this->page, $this->author, $this->editor, $this->colleague] = [$this->desk->page, $this->desk->author, $this->desk->editor, $this->desk->colleague];
    Filament::bootCurrentPanel();
    $this->open = fn (?Page $page = null): Testable => Livewire::test(EditPage::class, ['record' => ($page ?? $this->page)->getRouteKey()]);
    // Another editor of the page, such as the one for its layout, keeps this part.
    $this->layout = new HeldDraftPart('meta');
    app()->bind('test.draft.meta', fn (): HeldDraftPart => $this->layout);
    app()->tag('test.draft.meta', PageDraftPart::TAG);

    // Somebody else sits down, after the page was closed.
    $this->as = function (Person $person): void {
        $this->desk->signIn($person);
        ContentLock::query()->delete();
    };
    $this->layoutPart = ['from' => $this->page->meta, 'to' => ['note' => 'draft']];
});

afterEach(function (): void {
    $this->desk->close();
});

it('keeps both people’s words when they save the same draft, and publishes neither unseen', function (): void {
    $second = ($this->open)();
    ($this->as)($this->colleague);
    $first = ($this->open)();
    ($this->as)($this->editor);
    $second->set('data.name', 'Second words')->callAction('saveDraft');
    ($this->as)($this->colleague);

    $first->set('data.name', 'Newer first words')->callAction('saveDraft')->assertNotified('Ed Editor changed this draft after you opened it');
    $first->call('save');

    expect(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Second words')
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Newer first words')
        ->and($this->page->refresh()->name)->toBe('Opening hours');

    ($this->as)($this->editor);
    $second->call('save');
    expect($this->page->refresh()->name)->toBe('Second words')->and(PageDraft::query()->count())->toBe(0);
});

it('publishes the form with what other editors keep in the draft, and can go back to the page before it', function (): void {
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);

    // Saving another part does not get in the way of the form.
    $form->set('data.name', 'Winter hours')->callAction('saveDraft')->call('save')->assertHasNoErrors();

    expect($this->page->refresh()->name)->toBe('Winter hours')
        ->and($this->page->meta['note'])->toBe('draft')
        ->and(PageDraft::query()->count() + EditorScratchDraft::query()->count())->toBe(0);
    $form->assertDontSee('You have changes that are not live');

    $history = resolve(RollbackService::class);
    $history->apply($this->page, $history->currentVersion($this->page->uuid) - 1);

    expect($this->page->refresh()->name)->toBe('Opening hours');
});

it('goes on from what an editor in the form saved, and asks when it was not this person or not the only change', function (string $who, bool $changesWords, bool $publishes): void {
    ($this->open)()->set('data.name', 'Autumn hours')->callAction('saveDraft');
    $form = ($this->open)();
    $draft = PageDraft::of($this->page);
    $parts = ['meta' => $this->layoutPart, ...($changesWords ? [PageFormDraftPart::KEY => [...$draft?->part(PageFormDraftPart::KEY) ?? [], 'name' => 'Words from elsewhere']] : [])];
    SavePageDraftAction::run($this->page, $this->{$who}, $parts, $draft?->revision);

    $revision = (string) PageDraft::of($this->page)?->revision;
    $form->set('data.name', 'Winter hours')
        ->dispatch('page-draft-saved-in-editor', pageId: $this->page->id, revision: $revision)
        ->assertSet('data.name', 'Winter hours')
        ->call('save');

    if ($publishes) {
        // The editor in the form knows by this that its own draft went live, and not a colleague's.
        $form->assertDispatched('page-editor-saved', pageId: (int) $this->page->id, publishedRevision: $revision);
    }

    expect($this->page->refresh()->name)->toBe($publishes ? 'Winter hours' : 'Opening hours')
        ->and($this->page->meta['note'] ?? null)->toBe($publishes ? 'draft' : 'live');
})->with([
    'this person, only the other part' => ['editor', false, true],
    'a colleague' => ['colleague', false, false],
    'this person, the words of the form too' => ['editor', true, false],
]);

it('publishes nothing and keeps the draft when a field is wrong or another part cannot be written', function (): void {
    $before = $this->desk->liveRows($this->page);
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);
    $form = ($this->open)();

    $form->set('data.name', '')->call('save')->assertHasErrors('data.name');
    expect($this->desk->liveRows($this->page))->toBe($before);

    DB::table($this->page->getTable())->where('id', $this->page->id)->update(['meta' => json_encode(['note' => 'changed elsewhere'])]);
    $before = $this->desk->liveRows($this->page);
    $form->set('data.name', 'Winter hours')->call('save')->assertActionMounted('publishOverLiveChanges')->tap(fn ($form): mixed => expect((string) $form->instance()->getMountedAction()?->getModalDescription())->toContain('Somebody changed: The meta'));
    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Winter hours');

    $form->callMountedAction();
    expect($this->page->refresh()->name)->toBe('Winter hours')->and($this->page->meta['note'])->toBe('draft');
});

/* Publishing checks that the page is still the one you opened. Schedule and Discard check the same. */
it('checks that the page is still the one you opened', function (Closure $press, bool $isScheduled = false): void {
    ($this->open)()->set('data.name', 'Autumn hours')->callAction('saveDraft');
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], PageDraft::of($this->page)?->revision);
    $before = $this->desk->liveRows($this->page);

    // Saving goes on, and leaves what the colleague did as it is.
    if (! $isScheduled) {
        $form->set('data.name', 'Winter hours')->callAction('saveDraft')->assertHasNoErrors()->assertNotNotified('Cleo Colleague changed this draft after you opened it');
    }

    $press($form);
    $form->assertNotified('Cleo Colleague changed this draft after you opened it');

    $draft = expectPresent(PageDraft::of($this->page));
    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and($draft->goes_live_at)->toBeNull()
        ->and($draft->part('meta'))->toBe($this->layoutPart)
        ->and($draft->part(PageFormDraftPart::KEY)['name'] ?? null)->toBe('Winter hours');

    // Opened again, it is what they saw.
    ($this->open)()->assertSet('data.name', 'Winter hours')->call('save')->assertHasNoErrors();
    expect($this->page->refresh()->only(['name', 'meta']))->toEqual(['name' => 'Winter hours', 'meta' => ['note' => 'draft']]);
})->with([
    'publish' => [fn (Testable $form): Testable => $form->call('save')],
    'publish, pressed again' => [fn (Testable $form): Testable => $form->call('save')->callAction('saveDraft')->call('save')],
    'discard' => [fn (Testable $form): Testable => $form->callAction('discardPageDraft')],
    'schedule in one press' => [fn (Testable $form): Testable => $form->set('data.name', 'Winter hours')->callAction('schedulePage', ['goes_live' => now()->addDay()->toDateTimeString()]), true],
]);

it('keeps what was typed when the page is no longer the one you opened', function (): void {
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], null);

    $form->set('data.name', 'Winter hours')->callAction('saveDraft')->set('data.name', 'Typed later')->call('save')->assertSet('data.name', 'Typed later');

    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Typed later')
        ->and($this->page->refresh()->name)->toBe('Opening hours');
});

it('still checks it after the page was taken off the site', function (): void {
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], null);

    $form->callAction('unpublishPage')->call('saveAndPublish')->assertNotified('Cleo Colleague changed this draft after you opened it');

    expect($this->page->refresh()->meta['note'])->toBe('live')
        ->and($this->page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)
        ->and(PageDraft::query()->count())->toBe(1);
});

it('checks that the page is still the one you opened after a busy database, too', function (): void {
    Exceptions::fake();
    Sleep::fake();
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], null);
    $form->set('data.name', 'Winter hours')->call('autosave');
    $table = (new EditorScratchDraft)->getTable();
    $refusals = 0;
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($table, &$refusals): void {
        if ($refusals === 0 && preg_match('/^delete from ["`]' . $table . '["`]/', $sql) === 1) {
            $refusals++;

            throw new QueryException('testing', $sql, $bindings, new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    $form->callAction('saveDraft');
    expect($refusals)->toBe(1)->and(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY)['name'] ?? null)->toBe('Winter hours');

    $form->call('save');
    expect($this->page->refresh()->only(['name', 'meta']))->toEqual(['name' => 'Opening hours', 'meta' => ['note' => 'live']]);
    $form->assertNotified('Cleo Colleague changed this draft after you opened it');
});

it('opens the page again where the changes show', function (bool $mayOpenLayout, bool $savesFirst, bool $changesWords, bool $showsLayout): void {
    app()->instance('test.layout.editor', Mockery::mock(PageWordsEditor::class, ['urlFor' => $mayOpenLayout ? 'https://example.test/layout' : null, 'holdsWordsOf' => false]));
    app()->tag('test.layout.editor', PageEditorProvider::TAG);

    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart, ...($changesWords ? [PageFormDraftPart::KEY => ['name' => 'Words of Cleo']] : [])], null);

    if ($savesFirst) {
        $form->set('data.name', 'Winter hours')->callAction('saveDraft');
    }

    $form->call('save');

    resolve(NotificationMailbox::class)->flush();
    $shown = new Notifications;
    $shown->mount();
    $shown->pullNotifications();

    $message = $shown->notifications->first(fn (Notification $message): bool => $message->getTitle() === 'Cleo Colleague changed this draft after you opened it');
    expect(expectPresent($message)->getActions()[0]->getUrl())->toBe($showsLayout ? 'https://example.test/layout' : EditPage::getUrl(['record' => $this->page]))
        ->and($this->page->refresh()->meta['note'])->toBe('live');
})->with([
    'only the layout' => [true, false, false, true],
    'only the layout, after saving the form' => [true, true, false, true],
    'only the layout, for somebody who may not open it' => [false, true, false, false],
    'the words of the form, too' => [true, false, true, false],
]);

it('names the other pages that change with the draft before it goes live', function (): void {
    $this->layout->otherPages = ['Home', 'About us'];
    $draft = SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);

    $form = ($this->open)()->mountAction('save')->assertMountedActionModalSee('This also changes what visitors see on other pages: Home, About us.');
    expect(PageDraft::of($this->page)?->revision)->toBe($draft->revision)->and($this->page->refresh()->meta['note'])->toBe('live');

    $form->callMountedAction();
    expect($this->page->refresh()->meta['note'])->toBe('draft');
});

it('publishes the whole of an older draft over a newer live page only after the question', function (): void {
    ($this->open)()->set('data.name', 'Older words')->callAction('saveDraft');
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], PageDraft::of($this->page)?->revision);
    $this->travel(5)->minutes();
    $this->page->update(['name' => 'Newer live words', 'meta' => ['note' => 'changed elsewhere']]);

    // Saving the draft again does not answer the question for whoever publishes it.
    ($this->open)()->assertSet('data.name', 'Older words')->callAction('saveDraft');
    $form = ($this->open)()->call('save')->assertActionMounted('publishOverLiveChanges')->tap(fn ($form): mixed => expect((string) $form->instance()->getMountedAction()?->getModalDescription())->toContain('Somebody changed: Page details'));
    expect($this->page->refresh()->name)->toBe('Newer live words');

    // The other editor's part is asked about too.
    $form->callMountedAction()->assertActionMounted('publishOverLiveChanges');
    expect($this->page->refresh()->name)->toBe('Newer live words')
        ->and((string) $form->instance()->getMountedAction()?->getModalDescription())->toContain('Page details, The meta');

    $form->callMountedAction();
    expect($this->page->refresh()->name)->toBe('Older words')->and($this->page->meta['note'])->toBe('draft');
});

it('makes a page nobody sees yet visible with its draft, and saves a version of a scheduled page without moving its date', function (): void {
    $draft = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    ($this->open)($draft)->set('data.name', 'Ready page')->call('saveAndPublish');
    expect($draft->refresh()->name)->toBe('Ready page')->and($draft->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);

    $date = now()->addWeek()->startOfMinute();
    $scheduled = $this->desk->pageNamed('Sale', ['visible_from' => $date]);
    $form = ($this->open)($scheduled)->set('data.name', 'Winter sale');
    expect($scheduled->refresh()->name)->toBe('Sale');

    $form->callAction('saveDraft');
    expect($scheduled->refresh()->name)->toBe('Winter sale')
        ->and($scheduled->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled)
        ->and($scheduled->visible_from?->equalTo($date))->toBeTrue()
        ->and(PageDraft::query()->count())->toBe(0);
});

it('keeps the words of every language in the draft and puts all of them live', function (): void {
    $german = Language::factory()->createOne(['code' => 'de']);
    $words = Translation::factory()->language($german)->translatable($this->page)->createOne(['title' => 'Öffnungszeiten']);
    $english = $this->page->translations()->whereKeyNot($words->getKey())->firstOrFail();

    ($this->open)()->set(sprintf('data.translations.record-%d.title', $words->getKey()), 'Winterzeiten')
        ->set(sprintf('data.translations.record-%d.title', $english->getKey()), 'Winter hours')->callAction('saveDraft');
    expect($words->refresh()->title)->toBe('Öffnungszeiten');

    ($this->open)()->call('save')->assertHasNoErrors();
    expect($words->refresh()->title)->toBe('Winterzeiten')->and($english->refresh()->title)->toBe('Winter hours');
});

it('lets another editor publish the form’s words, with the rules of the form', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $publish = fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, PageDraft::of($this->page)?->revision);

    $publish();
    expect($this->page->refresh()->name)->toBe('Winter hours')->and(PageDraft::query()->count())->toBe(0);

    ($this->open)()->set('data.name', '')->callAction('saveDraft');
    $before = $this->desk->liveRows($this->page);
    expect($publish)->toThrow(ValidationException::class)
        ->and($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::query()->count())->toBe(1);
});

it('throws the whole draft away only when it is still the one this person sees', function (): void {
    $before = $this->desk->liveRows($this->page);
    $form = ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $draft = SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], PageDraft::of($this->page)?->revision);

    $form->callAction('discardPageDraft')->assertNotified('Cleo Colleague changed this draft after you opened it');
    expect(PageDraft::of($this->page)?->revision)->toBe($draft->revision);

    ($this->open)()->callAction('discardPageDraft');
    expect(PageDraft::query()->count())->toBe(0)->and($this->desk->liveRows($this->page))->toBe($before);
});

it('keeps a draft that two people wrote when one of them goes back to an older version', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    ContentLock::query()->delete();
    $this->desk->signIn($this->colleague);

    ($this->open)()->set('data.name', 'Winter hours,')->callAction('saveDraft')->call('reloadAfterVersionRestore', $this->page->id);

    expect(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Winter hours,');
});

it('gives a colleague their words back when somebody’s own kept words take their place in the draft', function (string $from, string $then): void {
    $colleagueFirst = ($this->open)();
    ($this->as)($this->colleague);
    $refused = ($this->open)();
    ($this->as)($this->editor);
    $colleagueFirst->set('data.name', 'Ed’s words')->callAction('saveDraft');
    ($this->as)($this->colleague);
    $refused->set('data.name', 'Cleo’s words')->callAction('saveDraft');
    $kept = EditorScratchDraft::query()->sole();

    $again = ($this->open)()->assertSet('data.name', 'Ed’s words');
    $again = $from === 'browser'
        ? $again->call('restoreBrowserCopy', [...$again->get('data'), 'name' => 'Cleo’s words'])
        : $again->call('restoreEditorScratchDraft', $this->page->id, $kept->payload, $kept->id, $kept->revision, $kept->content_hash)->assertNotified('The page was saved after you made these changes');
    $again->assertSet('data.name', 'Cleo’s words');
    $then === 'publish' ? $again->call('saveAndPublish')->assertHasNoErrors() : $again->callAction('saveDraft')->set('data.name', 'Cleo’s words, typed on')->callAction('saveDraft');

    expect(EditorScratchDraft::query()->where('user_id', $this->editor->id)->sole()->payload['name'])->toBe('Ed’s words')
        ->and($then === 'publish' ? $this->page->refresh()->name : data_get(PageDraft::of($this->page)?->part('form'), 'name'))->toBe($then === 'publish' ? 'Cleo’s words' : 'Cleo’s words, typed on')
        ->and(KeptPageForm::colleaguesOf(PageDraft::of($this->page), $this->colleague->id))->toBe([]);
})->with(['kept' => 'kept', 'browser' => 'browser'], ['publish', 'save']);

it('gives nothing back and changes nothing when the words that should take their place cannot be stored', function (): void {
    ($this->open)()->set('data.name', 'Ed’s words')->callAction('saveDraft');
    $draft = PageDraft::of($this->page);
    ($this->as)($this->colleague);
    $form = ($this->open)();
    PageDraft::saving(static fn () => throw new RuntimeException('The database went away'));

    $form->call('restoreBrowserCopy', [...$form->get('data'), 'name' => 'Cleo’s words']);

    expect(fn (): Testable => $form->callAction('saveDraft'))->toThrow(RuntimeException::class)
        ->and(PageDraft::of($this->page)?->revision)->toBe($draft?->revision)
        ->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->colleague->id);
});

it('remembers everybody who wrote in a draft, whoever saved it last', function (string $end): void {
    ($this->open)()->set('data.name', 'Ed’s words')->callAction('saveDraft');
    ($this->as)($this->colleague);
    ($this->open)()->set('data.name', 'Ed’s words and Cleo’s')->callAction('saveDraft');
    ($this->as)($this->editor);
    ($this->open)()->set('data.name', 'Ed’s words, and Cleo’s')->callAction('saveDraft');

    if ($end === 'restore a version') {
        ($this->open)()->call('reloadAfterVersionRestore', $this->page->id);
        expect(data_get(PageDraft::of($this->page)?->part('form'), 'name'))->toBe('Ed’s words, and Cleo’s');

        return;
    }

    ($this->open)()->callAction('discardPageDraft');

    expect(PageDraft::query()->count())->toBe(0)
        ->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->colleague->id)
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Ed’s words, and Cleo’s');
})->with(['discard', 'restore a version']);

it('keeps the words of a deleted account for whoever drops them', function (): void {
    ($this->open)()->set('data.name', 'Ed’s words')->callAction('saveDraft');
    ($this->as)($this->colleague);
    $this->editor->delete();

    ($this->open)()->call('reloadAfterVersionRestore', $this->page->id);
    expect(PageDraft::query()->count())->toBe(1);
    ($this->open)()->callAction('discardPageDraft');

    expect(PageDraft::query()->count())->toBe(0)
        ->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->colleague->id)
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Ed’s words');
});

it('does not take somebody who only opened a draft for one of its writers', function (): void {
    ($this->open)()->set('data.name', 'Ed’s words')->callAction('saveDraft');
    ($this->as)($this->colleague);
    ($this->open)()->callAction('saveDraft');

    expect(KeptPageForm::writersOf(PageDraft::of($this->page)))->toBe([(string) $this->editor->id]);
});

it('gives words back in the language their writer uses the admin in', function (): void {
    ($this->open)()->set('data.name', 'Eds Worte')->callAction('saveDraft');
    ($this->as)($this->colleague);
    // Ed works in German, and Cleo, who drops the draft, in English.
    $this->editor->forceFill(['preferred_admin_language_id' => Language::factory()->createOne(['code' => 'de', 'locale' => 'de', 'status' => true])->id])->save();
    ($this->open)()->callAction('discardPageDraft');

    expect(EditorScratchDraft::query()->sole()->locale)->toBe('de');
});

it('gives words back in the site’s own language when their writer chose none and somebody drops them in German', function (): void {
    ($this->open)()->set('data.name', 'Ed’s words')->callAction('saveDraft');
    ($this->as)($this->colleague);
    // Cleo works in German. Laravel writes that over the site's own language, and an update of the form does it again.
    app()->setLocale('de');
    ($this->open)()->callAction('discardPageDraft');
    app()->setLocale('en');

    expect(EditorScratchDraft::query()->sole()->locale)->toBe('en');
});

it('publishes the words of every language after the page got new rows for them', function (): void {
    $german = Language::factory()->createOne(['code' => 'de']);
    Translation::factory()->language($german)->translatable($this->page)->createOne(['title' => 'Öffnungszeiten']);
    $form = ($this->open)();
    foreach ($form->get('data.translations') as $key => $row) {
        $form->set(sprintf('data.translations.%s.title', $key), (int) $row['language_id'] === $german->id ? 'Winterzeiten' : 'Winter hours');
    }

    $form->callAction('saveDraft');

    // Publishing a workspace puts its own copy of each language on the page.
    $this->travel(5)->minutes();
    $this->page->translations()->get()->each(function (Translation $row): void {
        $copy = $row->replicate();
        $row->forceDelete();
        $copy->save();
    });
    $this->page->update(['name' => 'Name from the workspace']);
    $rows = $this->page->translations()->pluck('id')->sort()->values()->all();

    ($this->open)()->call('save')->callMountedAction()->assertHasNoErrors();

    $stored = $this->page->translations()->withTrashed()->get();
    expect($stored->where('language_id', $german->id)->pluck('title')->all())->toBe(['Winterzeiten'])
        ->and($stored->where('language_id', '!=', $german->id)->pluck('title')->all())->toBe(['Winter hours'])
        ->and($stored->pluck('id')->sort()->values()->all())->toBe($rows)
        ->and(PageDraft::query()->count())->toBe(0);
});

it('keeps nothing when the text editor fills in the paragraph of an empty text after a publish', function (): void {
    $this->page->translations()->sole()->update(['content' => '']);
    $form = ($this->open)()->set('data.name', 'Winter hours')->call('saveAndPublish')->assertHasNoErrors();
    $content = sprintf('data.translations.%s.content', array_key_first($form->get('data.translations')));
    expect(EditorScratchDraft::query()->count())->toBe(0);

    $form->set($content . '.content.0', ['type' => 'paragraph', 'attrs' => ['textAlign' => 'start']]);
    expect(EditorScratchDraft::query()->count())->toBe(0);

    $form->set($content . '.content.0', ['type' => 'paragraph', 'attrs' => ['textAlign' => 'start'], 'content' => [['type' => 'text', 'text' => 'Typed']]]);
    expect(EditorScratchDraft::query()->count())->toBe(1);

    $form->set($content . '.content.0', ['type' => 'paragraph', 'attrs' => ['textAlign' => 'start']]);
    // The form is what the page holds again, so the word that was taken back is not offered to anybody.
    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('keeps the words of a refused publish as they were typed, and not as the undone save left it', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    $german = Language::factory()->createOne(['code' => 'de']);
    $this->layout->before = fn () => throw new PageDraftNotPublishedException('Not now');
    SavePageDraftAction::run($page, $this->editor, ['meta' => ['from' => $page->meta, 'to' => ['note' => 'draft']]], null);
    $form = ($this->open)($page);
    $form->set('data.translations', [...$form->get('data.translations'), 'new-language' => ['language_id' => $german->id, 'title' => 'Neue Seite', 'content' => null, 'meta' => ['slug' => 'neue-seite']]]);

    $typed = array_keys($form->get('data.translations'));

    $form->call('saveAndPublish')->assertHasNoErrors()->assertNotified('Not now');

    expect($page->translations()->count())->toBe(1)
        ->and(array_keys(EditorScratchDraft::query()->sole()->payload['translations']))->toBe($typed);
});

it('reads a file of a shared draft only from where draft files are kept', function (): void {
    Storage::fake('tmp-for-tests');
    $path = 'editor-draft-uploads/' . $this->editor->id . '/' . str_repeat('a', 40);
    Storage::disk('tmp-for-tests')->put($path, 'photo');
    $uploads = resolve(EditorDraftUploads::class);

    expect($uploads->bringBack($path, 'photo.jpg', $this->colleague))->toBeNull()
        ->and($uploads->bringBack($path, 'photo.jpg', $this->colleague, isShared: true)?->getClientOriginalName())->toBe('photo.jpg')
        ->and($uploads->bringBack('editor-draft-uploads/../' . $path, 'photo.jpg', $this->colleague, isShared: true))->toBeNull();
});

it('opens a colleague’s photo in the shared draft, to publish it or to drop it and leave it with who added it', function (string $end): void {
    ($this->open)()->set('data.image.' . fake()->uuid(), UploadedFile::fake()->image('harbour.jpg', 40, 30))->set('data.name', 'Winter hours')->callAction('saveDraft');
    // Livewire deletes its own upload after a day; the draft keeps a copy under the name of who added it.
    FileUploadConfiguration::storage()->deleteDirectory(FileUploadConfiguration::directory());
    $photos = static fn (Testable $form): array => array_map(static fn (mixed $file): mixed => $file instanceof TemporaryUploadedFile ? $file->getClientOriginalName() : $file, array_values($form->instance()->data['image']));

    $this->desk->signIn($this->colleague);
    ContentLock::query()->delete();
    $form = ($this->open)()->assertSet('data.name', 'Winter hours');
    expect($photos($form))->toBe(['harbour.jpg']);

    if ($end === 'publish') {
        $form->call('saveAndPublish')->assertHasNoErrors();
        expect($this->page->refresh()->getMedia('image'))->toHaveCount(1);

        return;
    }

    $form->callAction('discardPageDraft');
    $this->desk->signIn($this->editor);
    ContentLock::query()->delete();
    $kept = EditorScratchDraft::query()->sole();
    $again = ($this->open)()->call('restoreEditorScratchDraft', $this->page->id, $kept->payload, $kept->id, $kept->revision, $kept->content_hash);

    expect($photos($again->assertSet('data.name', 'Winter hours')))->toBe(['harbour.jpg'])
        ->and($this->page->refresh()->getMedia('image'))->toHaveCount(0);
})->with(['publish', 'drop']);

it('never stores a list of files that came from the browser', function (): void {
    ($this->open)()->set('data._capell_draft_uploads', ['x' => ['path' => 'editor-draft-uploads/1/' . str_repeat('a', 40), 'name' => 'x']])->set('data.name', 'Winter hours')->callAction('saveDraft');

    expect(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY))->not->toHaveKey('_capell_draft_uploads');
});

it('lets another editor publish the form’s words only when the form itself could save them', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $draft = PageDraft::of($this->page);
    $before = $this->desk->liveRows($this->page);

    // Somebody else has the page open.
    ContentLock::query()->update(['user_id' => $this->colleague->id]);
    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, $draft?->revision))
        ->toThrow(PageDraftNotPublishedException::class, 'Cleo Colleague')
        ->and($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::of($this->page)?->revision)->toBe($draft?->revision);
});

it('keeps the draft of a page in the bin for when the page is restored', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $this->page->delete();
    expect(PageDraft::query()->count())->toBe(1);

    $this->page->restore();
    ($this->open)()->assertSet('data.name', 'Winter hours');
    expect(DB::table($this->page->getTable())->where('id', $this->page->id)->value('name'))->toBe('Opening hours');
});
