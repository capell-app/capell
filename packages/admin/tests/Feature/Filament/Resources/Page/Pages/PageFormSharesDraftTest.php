<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\RecordSaves;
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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The page form and every other editor of a page work on the same draft. What somebody types must never reach the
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

    $this->layoutPart = ['from' => $this->page->meta, 'to' => ['note' => 'draft']];
});

afterEach(function (): void {
    $this->desk->close();
});

/**
 * What an earlier Capell kept for each person.
 *
 * @param  array<string, mixed>  $form
 */
function autosaveFrom(int|string $user, Page $page, string $name, int $minutesAgo, array $form = []): EditorScratchDraft
{
    return EditorScratchDraft::query()->create([
        'site_id' => $page->site_id, 'user_id' => $user, 'locale' => 'en', 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'context' => 'page-editor', 'revision' => fake()->uuid(), 'content_hash' => 'hash-' . $name,
        'payload' => [...$form, 'name' => $name, '_capell_page_version' => RecordSaves::version($page), '_capell_record_saved_at' => RecordSaves::savedAt($page)?->getTimestamp()],
        'saved_at' => now('UTC')->subMinutes($minutesAgo), 'expires_at' => now('UTC')->addYear(),
    ]);
}

it('keeps what one person types for the next, says whose it is, and leaves the live page as it was', function (): void {
    $before = $this->desk->liveRows($this->page);
    ($this->open)()->assertDontSee('This is a draft, not the live page')->set('data.name', 'Winter hours')->assertSee('This is a draft, not the live page');

    expect($this->desk->liveRows($this->page))->toBe($before)->and(EditorScratchDraft::query()->count())->toBe(0);

    $this->desk->signIn($this->colleague);
    $second = ($this->open)()->assertSet('data.name', 'Winter hours')->assertSee('Ed Editor saved it');
    // Ed has left the page, so their hold on it is over.
    ContentLock::query()->delete();
    $second->set('data.name', 'Christmas hours')->assertSee('Ed Editor started it. Cleo Colleague saved it');

    expect(PageDraft::query()->count())->toBe(1)->and($this->desk->liveRows($this->page))->toBe($before);
});

it('keeps both people’s words when they change the same draft at the same time, and publishes neither unseen', function (): void {
    $second = ($this->open)();
    $this->desk->signIn($this->colleague);
    ContentLock::query()->delete();
    $first = ($this->open)();
    $this->desk->signIn($this->editor);
    ContentLock::query()->delete();
    $second->set('data.name', 'Second words');
    $this->desk->signIn($this->colleague);
    ContentLock::query()->delete();

    $first->set('data.name', 'Newer first words')->assertNotified('Ed Editor changed this draft after you opened it');
    $first->call('save');

    expect(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Second words')
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Newer first words')
        ->and($this->page->refresh()->name)->toBe('Opening hours');

    $this->desk->signIn($this->editor);
    ContentLock::query()->delete();
    $second->call('save');
    expect($this->page->refresh()->name)->toBe('Second words')->and(PageDraft::query()->count())->toBe(0);
});

it('publishes the form with what other editors keep in the draft, and can go back to the page before it', function (): void {
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);

    // Saving another part does not get in the way of the form.
    $form->set('data.name', 'Winter hours')->assertSee('It also has changes made elsewhere: The meta.')->call('save')->assertHasNoErrors();

    expect($this->page->refresh()->name)->toBe('Winter hours')
        ->and($this->page->meta['note'])->toBe('draft')
        ->and(PageDraft::query()->count() + EditorScratchDraft::query()->count())->toBe(0);
    $form->assertDontSee('This is a draft, not the live page');

    $history = resolve(RollbackService::class);
    $history->apply($this->page, $history->currentVersion($this->page->uuid) - 1);

    expect($this->page->refresh()->name)->toBe('Opening hours');
});

it('publishes nothing and keeps the draft when a field is wrong or another part cannot be written', function (): void {
    $before = $this->desk->liveRows($this->page);
    $form = ($this->open)();
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);

    $form->set('data.name', '')->call('save')->assertHasErrors('data.name');
    expect($this->desk->liveRows($this->page))->toBe($before);

    DB::table($this->page->getTable())->where('id', $this->page->id)->update(['meta' => json_encode(['note' => 'changed elsewhere'])]);
    $before = $this->desk->liveRows($this->page);
    $form->set('data.name', 'Winter hours')->call('save')->assertActionMounted('publishOverLiveChanges')->assertMountedActionModalSee('Somebody changed: The meta');
    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Winter hours');

    $form->callMountedAction();
    expect($this->page->refresh()->name)->toBe('Winter hours')->and($this->page->meta['note'])->toBe('draft');
});

it('names the other pages that change with the draft before it goes live', function (): void {
    $this->layout->otherPages = ['Home', 'About us'];
    $draft = SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], null);

    $form = ($this->open)()->mountAction('save')->assertMountedActionModalSee('This also changes what visitors see on other pages: Home, About us.');
    expect(PageDraft::of($this->page)?->revision)->toBe($draft->revision)->and($this->page->refresh()->meta['note'])->toBe('live');

    $form->callMountedAction();
    expect($this->page->refresh()->meta['note'])->toBe('draft');
});

it('asks before an older draft replaces a newer live page, and keeps the rest of the draft either way', function (): void {
    ($this->open)()->set('data.name', 'Older words');
    $draft = PageDraft::of($this->page);
    SavePageDraftAction::run($this->page, $this->editor, ['meta' => $this->layoutPart], $draft?->revision);
    $this->travel(5)->minutes();
    $this->desk->signIn($this->colleague);
    $this->page->update(['name' => 'Newer live words']);

    ($this->open)()->assertSet('autosaveIsStale', true)->assertSet('data.name', 'Newer live words')
        ->call('save')->assertNotified('Choose Keep mine or Use the published version first')
        ->mountAction('resolveStaleAutosave')->callMountedAction()->assertSet('data.name', 'Older words')->assertSet('autosaveIsStale', false);
    expect(array_keys(PageDraft::of($this->page)->parts ?? []))->toEqualCanonicalizing(['form', 'meta'])
        ->and($this->page->refresh()->name)->toBe('Newer live words');

    // The answer is kept with the draft, for everybody: nobody is asked about the same save again.
    ($this->open)()->assertSet('autosaveIsStale', false)->assertSet('data.name', 'Older words');

    $this->travel(5)->minutes();
    $this->page->update(['name' => 'Newest live words']);
    ($this->open)()->callAction([TestAction::make('resolveStaleAutosave'), TestAction::make('useSavedPage')])->assertSet('data.name', 'Newest live words');
    expect(array_keys(PageDraft::of($this->page)->parts ?? []))->toBe(['meta']);
});

it('makes a page nobody sees yet visible with its draft, and saves a version of a scheduled page without moving its date', function (): void {
    $draft = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    ($this->open)($draft)->set('data.name', 'Ready page')->call('saveAndPublish');
    expect($draft->refresh()->name)->toBe('Ready page')->and($draft->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);

    $date = now()->addWeek()->startOfMinute();
    $scheduled = $this->desk->pageNamed('Sale', ['visible_from' => $date]);
    ($this->open)($scheduled)->set('data.name', 'Winter sale');
    expect($scheduled->refresh()->name)->toBe('Sale');

    ($this->open)($scheduled)->assertSet('data.name', 'Winter sale')->call('saveFormOnly');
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
        ->set(sprintf('data.translations.record-%d.title', $english->getKey()), 'Winter hours');
    expect($words->refresh()->title)->toBe('Öffnungszeiten');

    ($this->open)()->call('save')->assertHasNoErrors();
    expect($words->refresh()->title)->toBe('Winterzeiten')->and($english->refresh()->title)->toBe('Winter hours');
});

it('lets another editor publish the form’s words, with the rules of the form', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    $publish = fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, PageDraft::of($this->page)?->revision);

    $publish();
    expect($this->page->refresh()->name)->toBe('Winter hours')->and(PageDraft::query()->count())->toBe(0);

    ($this->open)()->set('data.name', '');
    $before = $this->desk->liveRows($this->page);
    expect($publish)->toThrow(ValidationException::class)
        ->and($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::query()->count())->toBe(1);
});

it('throws the whole draft away only when it is still the one this person sees', function (): void {
    $before = $this->desk->liveRows($this->page);
    $form = ($this->open)()->set('data.name', 'Winter hours');
    $draft = SavePageDraftAction::run($this->page, $this->colleague, ['meta' => $this->layoutPart], PageDraft::of($this->page)?->revision);

    $form->callAction('discardMyChanges')->assertNotified('Cleo Colleague changed this draft after you opened it');
    expect(PageDraft::of($this->page)?->revision)->toBe($draft->revision);

    ($this->open)()->callAction('discardMyChanges');
    expect(PageDraft::query()->count())->toBe(0)->and($this->desk->liveRows($this->page))->toBe($before);
});

it('makes the newest words of an updated site the page’s draft, and leaves everybody else theirs', function (): void {
    autosaveFrom($this->editor->id, $this->page, 'Editor’s older words', 60);
    autosaveFrom($this->colleague->id, $this->page, 'Colleague’s words', 30);
    autosaveFrom($this->author->id, $this->page, 'Author’s words', 5);

    // Somebody who may not publish the live page keeps their own words, however new they are.
    ($this->open)()->assertSet('data.name', 'Colleague’s words')->assertSee('Cleo Colleague saved it');

    expect(PageDraft::query()->sole()->started_by)->toEqual($this->colleague->id)
        ->and(EditorScratchDraft::query()->orderBy('id')->pluck('user_id')->map(intval(...))->all())->toBe([$this->editor->id, $this->author->id])
        ->and($this->page->refresh()->name)->toBe('Opening hours');

    ($this->open)();
    expect(EditorScratchDraft::query()->count())->toBe(2);
});

it('takes old words over once for each page, so that a second person’s stay theirs', function (string $end): void {
    $form = ($this->open)()->get('data');
    autosaveFrom($this->colleague->id, $this->page, 'Colleague’s words', 60, $form);
    autosaveFrom($this->editor->id, $this->page, 'Editor’s words', 5, $form);

    $form = ($this->open)()->assertSet('data.name', 'Editor’s words');
    $end === 'publish' ? $form->call('save')->assertHasNoErrors() : $form->callAction('discardMyChanges');
    ($this->open)()->assertSet('defaultAction', null);

    expect(PageDraft::query()->count())->toBe(0)
        ->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->colleague->id);
})->with(['publish', 'discard']);

it('never takes over words that were private when the page was on the site', function (): void {
    autosaveFrom($this->author->id, $this->page, 'Author’s words', 5);
    ($this->open)();

    $this->page->update(['visible_from' => now()->addCentury()]);
    ($this->open)()->assertDontSee('This is a draft, not the live page');

    expect(PageDraft::query()->count())->toBe(0)->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->author->id);
});

it('shows an author the words they typed after sending a page that somebody else then published', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    $this->desk->signIn($this->author);
    ($this->open)($page)->set('data.name', 'Words after sending');
    ContentLock::query()->delete();

    // The author has closed the page, and an editor publishes it from the list.
    $this->desk->signIn($this->editor);
    PublishRecordAction::run($page->refresh(), $this->editor);
    $this->desk->signIn($this->author);
    ($this->open)($page)->assertSet('openedForReading', true)->assertSee('Words you typed that are not on this page')->assertSee('Words after sending');

    // Nobody else can drop them without giving them back.
    $this->desk->signIn($this->editor);
    ($this->open)($page)->mountAction('resolveStaleAutosave')->assertMountedActionModalSee('this deletes the draft of Ada Author for everybody');
    ($this->open)($page)->callAction([TestAction::make('resolveStaleAutosave'), TestAction::make('useSavedPage')]);
    expect(PageDraft::query()->count())->toBe(0)->and(EditorScratchDraft::query()->sole()->user_id)->toEqual($this->author->id);

    $this->desk->signIn($this->author);
    ($this->open)($page)->assertSee('Words after sending')->assertActionVisible('deleteKeptWords');
});

it('keeps a draft that two people wrote when one of them goes back to an older version', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    ContentLock::query()->delete();
    $this->desk->signIn($this->colleague);

    ($this->open)()->set('data.name', 'Winter hours,')->call('reloadAfterVersionRestore', $this->page->id);

    expect(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Winter hours,');
});

it('stores the draft of a refused publish as it was typed, and not as the undone save left it', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => now()->addCentury()]);
    $german = Language::factory()->createOne(['code' => 'de']);
    $this->layout->before = fn () => throw new PageDraftNotPublishedException('Not now');
    SavePageDraftAction::run($page, $this->editor, ['meta' => ['from' => $page->meta, 'to' => ['note' => 'draft']]], null);
    $form = ($this->open)($page);
    $form->set('data.translations', [...$form->get('data.translations'), 'new-language' => ['language_id' => $german->id, 'title' => 'Neue Seite', 'slug' => 'neue-seite', 'content' => null, 'meta' => []]]);

    $typed = array_keys($form->get('data.translations'));

    $form->call('saveAndPublish');

    expect($page->translations()->count())->toBe(1)
        ->and(array_keys(data_get(PageDraft::of($page)?->part(PageFormDraftPart::KEY), 'translations')))->toBe($typed);
});

it('gives a photo in the draft to everybody who may use it, and keeps it when the draft is dropped', function (): void {
    Storage::fake('tmp-for-tests');
    $path = 'editor-draft-uploads/' . $this->editor->id . '/' . str_repeat('a', 40);
    Storage::disk('tmp-for-tests')->put($path, 'photo');
    $uploads = resolve(EditorDraftUploads::class);

    expect($uploads->bringBack($path, 'photo.jpg', $this->colleague))->toBeNull()
        ->and($uploads->bringBack($path, 'photo.jpg', $this->colleague, isShared: true)?->getClientOriginalName())->toBe('photo.jpg')
        ->and($uploads->bringBack('editor-draft-uploads/../' . $path, 'photo.jpg', $this->colleague, isShared: true))->toBeNull();
});

it('never stores a list of files that came from the browser', function (): void {
    ($this->open)()->set('data._capell_draft_uploads', ['x' => ['path' => 'editor-draft-uploads/1/' . str_repeat('a', 40), 'name' => 'x']])->set('data.name', 'Winter hours');

    expect(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY))->not->toHaveKey('_capell_draft_uploads');
});

it('lets another editor publish the form’s words only when the form itself could save them', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    $draft = PageDraft::of($this->page);
    $before = $this->desk->liveRows($this->page);

    // Somebody else has the page open.
    ContentLock::query()->update(['user_id' => $this->colleague->id]);
    expect(fn (): mixed => PublishPageDraftAction::run($this->page, $this->editor, $draft?->revision))
        ->toThrow(PageDraftNotPublishedException::class, 'Cleo Colleague')
        ->and($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::of($this->page)?->revision)->toBe($draft?->revision);
});

it('never puts the words of somebody who may not publish into the shared draft', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    $revision = PageDraft::of($this->page)?->revision;
    $this->desk->signIn($this->author);

    ($this->open)()->assertDontSee('Winter hours')->assertDontSee('This is a draft, not the live page')->set('data.name', 'Author’s words')->call('save');

    expect(PageDraft::of($this->page)?->revision)->toBe($revision)->and($this->page->refresh()->name)->toBe('Opening hours');
});

it('keeps the draft of a page in the bin for when the page is restored', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    $this->page->delete();
    expect(PageDraft::query()->count())->toBe(1);

    // Coming back from the bin counts as a change to the page, so the form asks before it puts the words back.
    $this->page->restore();
    ($this->open)()->mountAction('resolveStaleAutosave')->callMountedAction()->assertSet('data.name', 'Winter hours');
    expect(DB::table($this->page->getTable())->where('id', $this->page->id)->value('name'))->toBe('Opening hours');
});
