<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Date;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * How a page is saved: one main button, one draft that everybody who may edit the page shares, and typing that is kept
 * without a word for whoever typed it.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-12-26 14:10:00');
    $this->desk = new PageDraftDesk;
    [$this->page, $this->author, $this->editor, $this->colleague] = [$this->desk->page, $this->desk->author, $this->desk->editor, $this->desk->colleague];
    Filament::bootCurrentPanel();
    $this->open = fn (?Page $page = null): Testable => Livewire::test(EditPage::class, ['record' => ($page ?? $this->page)->getRouteKey()]);
    // Somebody else sits down, after the page was closed.
    $this->as = function (Person $person): void {
        $this->desk->signIn($person);
        ContentLock::query()->delete();
    };
    $this->draftName = fn (): mixed => data_get(PageDraft::of($this->page)?->part(PageFormDraftPart::KEY), 'name');
});

afterEach(function (): void {
    $this->desk->close();
});

it('keeps typing for the person who typed it, never in the draft that others see', function (): void {
    $before = $this->desk->liveRows($this->page);

    ($this->open)()->set('data.name', 'Winter hours');

    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and(PageDraft::of($this->page))->toBeNull()
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Winter hours');

    ($this->as)($this->colleague);
    ($this->open)()->assertSet('data.name', 'Opening hours')->assertDontSee('Winter hours');
});

it('offers unsaved work to whoever comes back, and takes it back or drops it', function (): void {
    ($this->open)()->set('data.name', 'Winter hours');
    $reopened = ($this->open)()->assertSet('data.name', 'Opening hours');
    $panel = Livewire::test(PageScratchDraftPanel::class, ['pageId' => $this->page->id, 'currentContext' => $reopened->get('scratchDraftContext')])
        ->assertSee('You have unsaved changes from today 14:10');
    $kept = EditorScratchDraft::query()->sole();

    $panel->call('restore', $kept->id, $kept->revision, $kept->content_hash)->assertDispatched('page-scratch-draft-restored');
    $reopened->dispatch('page-scratch-draft-restored', pageId: $this->page->id, data: $kept->payload, draftId: $kept->id, revision: $kept->revision, contentHash: $kept->content_hash)
        ->assertSet('data.name', 'Winter hours');

    // It is this tab's typing now, so nobody is asked about it twice.
    expect(EditorScratchDraft::query()->sole()->context)->toBe($reopened->get('scratchDraftContext'));

    $reopened->callAction('save');
    expect($this->page->refresh()->name)->toBe('Winter hours')->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('saves a live page at once, and says so', function (): void {
    ($this->open)()
        ->assertActionHasLabel('save', 'Save')
        ->assertActionVisible('saveDraft')->assertActionHasLabel('saveDraft', 'Save as draft')
        ->assertActionVisible('schedulePage')->assertActionVisible('unpublishPage')
        ->set('data.name', 'Winter hours')
        ->callAction('save')
        ->assertNotified('Saved. Visitors see your changes now.');

    expect($this->page->refresh()->name)->toBe('Winter hours')
        ->and(PageDraft::of($this->page))->toBeNull()
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('saves a draft of a live page that the next person opens on, and publishes it as one version', function (): void {
    $before = $this->desk->liveRows($this->page);

    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft')->assertNotified('Draft saved. Visitors do not see it.')
        ->assertSee('You have changes that are not live')
        ->assertActionHasLabel('save', 'Publish')
        ->assertActionHasLabel('saveDraft', 'Save draft');

    expect($this->desk->liveRows($this->page))->toBe($before)->and(EditorScratchDraft::query()->count())->toBe(0);

    ($this->as)($this->colleague);
    $versions = RecordSaves::version($this->page);
    ($this->open)()->assertSet('data.name', 'Winter hours')->assertSee('Draft by Ed Editor, today 14:10')->callAction('save');

    expect($this->page->refresh()->name)->toBe('Winter hours')->and(PageDraft::of($this->page))->toBeNull()
        ->and($this->page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published)
        ->and(RecordSaves::version($this->page))->toBeGreaterThan($versions);
});

it('discards the draft for everybody and leaves the live page', function (): void {
    $before = $this->desk->liveRows($this->page);
    $form = ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');

    $form->callAction('discardPageDraft')->assertRedirect();

    expect(PageDraft::of($this->page))->toBeNull()->and($this->desk->liveRows($this->page))->toBe($before);
});

it('gives somebody who may not publish only Save draft, on a live page and on a new one', function (): void {
    $before = $this->desk->liveRows($this->page);
    $new = $this->desk->pageNamed('New page', ['visible_from' => PagePublishSentinel::draftValue()]);
    ($this->as)($this->author);

    ($this->open)()->assertActionHidden('save')->assertActionHidden('sendForReview')->assertActionHidden('schedulePage')->assertActionHidden('unpublishPage')
        ->assertActionHasLabel('saveDraft', 'Save draft')
        ->set('data.name', 'Author words')->callAction('saveDraft');
    ($this->open)($new)->assertActionHidden('save')->set('data.name', 'Newer page')->callAction('saveDraft');

    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and(($this->draftName)())->toBe('Author words')
        ->and($new->refresh()->name)->toBe('Newer page')
        ->and($new->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    // Pressing a button that is not there does nothing either.
    ($this->open)()->call('save');
    ($this->open)()->call('saveAndPublish');
    expect($this->desk->liveRows($this->page))->toBe($before);

    ($this->as)($this->editor);
    ($this->open)()->assertSet('data.name', 'Author words')->callAction('save');
    expect($this->page->refresh()->name)->toBe('Author words');
});

it('publishes a page that is not live, and saves it as a draft without doing so', function (): void {
    $page = $this->desk->pageNamed('New page', ['visible_from' => PagePublishSentinel::draftValue()]);

    ($this->open)($page)->assertActionHasLabel('save', 'Publish')->assertActionHidden('unpublishPage')
        ->set('data.name', 'Newer page')->callAction('saveDraft');
    expect($page->refresh()->name)->toBe('Newer page')->and($page->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    ($this->open)($page)->callAction('save')->assertActionHasLabel('save', 'Save');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('refuses to save over somebody else’s newer draft, and keeps the words', function (): void {
    $mine = ($this->open)();
    ($this->as)($this->colleague);
    ($this->open)()->set('data.name', 'Cleo’s words')->callAction('saveDraft');
    ($this->as)($this->editor);

    $mine->set('data.name', 'Ed’s words')->callAction('saveDraft')->assertNotified('Cleo Colleague changed this draft after you opened it')->assertSet('data.name', 'Ed’s words');

    expect(($this->draftName)())->toBe('Cleo’s words')->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Ed’s words');
});

it('asks before a draft replaces what somebody changed on the live page since', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $this->page->refresh()->update(['name' => 'Changed elsewhere']);

    $form = ($this->open)()->call('mountAction', 'save')->assertActionMounted('publishOverLiveChanges')->tap(fn ($form): mixed => expect((string) $form->instance()->getMountedAction()?->getModalDescription())->toContain('Somebody changed: Page details'));
    expect($this->page->refresh()->name)->toBe('Changed elsewhere');

    $form->callMountedAction();
    expect($this->page->refresh()->name)->toBe('Winter hours');
});

it('unpublishes a page after one question, and loses nothing', function (): void {
    ($this->open)()->mountAction('unpublishPage')->assertMountedActionModalSee('Visitors will no longer see this page.')->callMountedAction()->assertActionHasLabel('save', 'Publish');

    expect($this->page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)->and($this->page->name)->toBe('Opening hours');
});

it('schedules a new page with what was typed, changes nothing for visitors, and cancels it', function (): void {
    $page = $this->desk->pageNamed('Sale', ['visible_from' => PagePublishSentinel::draftValue()]);

    $form = ($this->open)($page)->set('data.name', 'Winter sale')
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => '2027-01-31 18:00:00'])
        ->assertHasNoActionErrors()
        ->assertSee('Goes live 3 January 2027, 09:00');

    expect($page->refresh()->name)->toBe('Winter sale')
        ->and($page->visible_from?->toDateTimeString())->toBe('2027-01-03 09:00:00')
        ->and($page->visible_until?->toDateTimeString())->toBe('2027-01-31 18:00:00');

    $form->callAction('cancelPageSchedule');
    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft)->and($page->visible_until)->toBeNull();
});

it('puts the scheduled draft of a live page live at its date, while somebody else has the page open', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null])
        ->assertHasNoActionErrors()
        ->assertSee('Goes live 3 January 2027, 09:00');

    expect($this->page->refresh()->name)->toBe('Opening hours')->and(PublishDuePageDraftsAction::run())->toBe(0);

    ($this->as)($this->colleague);
    ($this->open)();
    auth()->logout();
    Date::setTestNow('2027-01-03 09:00:30');

    expect(PublishDuePageDraftsAction::run())->toBe(1)
        ->and($this->page->refresh()->name)->toBe('Winter hours')
        ->and(PageDraft::of($this->page))->toBeNull()
        ->and(auth()->user())->toBeNull();
});

it('keeps a due draft and drops its date when it may not go live', function (Closure $change): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null]);
    $change($this->page->refresh(), $this->editor);
    Date::setTestNow('2027-01-03 09:00:30');

    expect(PublishDuePageDraftsAction::run())->toBe(0)
        ->and($this->page->refresh()->name)->not->toBe('Winter hours')
        ->and(($this->draftName)())->toBe('Winter hours')
        ->and(PageDraft::of($this->page)?->goes_live_at)->toBeNull();
})->with([
    'the live page changed since' => [fn (Page $page): mixed => $page->update(['name' => 'Changed elsewhere'])],
    'the person may not publish any more' => [fn (Page $page, Person $person): mixed => $person->roles()->detach()],
    'the page is not live' => [fn (Page $page): mixed => $page->update(['visible_until' => now()->subMinute()])],
]);
