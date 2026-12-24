<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\PageDrafts\PageSavedState;
use Capell\Admin\Tests\Fixtures\Publishing\HeldDraftPart;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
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

/** What an earlier Capell kept for each person. */
function autosaveFrom(int|string $user, Page $page, string $name, int $minutesAgo): EditorScratchDraft
{
    return EditorScratchDraft::query()->create([
        'site_id' => $page->site_id, 'user_id' => $user, 'locale' => 'en', 'record_type' => $page->getMorphClass(), 'record_id' => $page->id,
        'context' => 'page-editor', 'revision' => fake()->uuid(), 'content_hash' => 'hash-' . $name,
        'payload' => ['name' => $name, ...PageSavedState::of($page)->toPayload()],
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
    $first = ($this->open)()->set('data.name', 'First words');
    $second = ($this->open)()->set('data.name', 'Second words');

    $first->set('data.name', 'Newer first words')->assertNotified('Ed Editor changed this draft after you opened it');
    $first->call('save');

    expect(data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name'))->toBe('Second words')
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Newer first words')
        ->and($this->page->refresh()->name)->toBe('Opening hours');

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
        ->mountAction('resolveStaleAutosave')->callMountedAction(['useSavedPage' => true]);
    expect($this->page->refresh()->name)->toBe('Newer live words');

    ($this->open)()->mountAction('resolveStaleAutosave')->callMountedAction()->assertSet('data.name', 'Older words')->assertSet('autosaveIsStale', false);
    expect(array_keys(PageDraft::of($this->page)->parts ?? []))->toEqualCanonicalizing(['form', 'meta'])
        ->and($this->page->refresh()->name)->toBe('Newer live words');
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
