<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Capell\Admin\Actions\Pages\SchedulePageAction;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Lang;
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
        ->assertSee('You have unsaved work from today 14:10');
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

it('changes a date from the line above the form, for a draft and for a page that waits for its date', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null])
        ->callAction('schedulePage', ['goes_live' => '2027-01-05 09:00:00', 'comes_down' => null])
        ->assertHasNoActionErrors()
        ->assertSee('Goes live 5 January 2027, 09:00');
    expect(PageDraft::of($this->page)?->goes_live_at?->toDateTimeString())->toBe('2027-01-05 09:00:00');

    $page = $this->desk->pageNamed('Sale', ['visible_from' => '2027-01-03 09:00:00']);
    ($this->open)($page)->callAction('schedulePage', ['goes_live' => '2027-01-06 09:00:00', 'comes_down' => null])->assertHasNoActionErrors();
    expect($page->refresh()->visible_from?->toDateTimeString())->toBe('2027-01-06 09:00:00');
});

it('saves a change to what has a date for that date, and publishes it now only when asked to', function (): void {
    $sale = $this->desk->pageNamed('Sale', ['visible_from' => '2027-01-03 09:00:00']);

    $form = ($this->open)($sale)
        ->assertActionHasLabel('saveDraft', 'Save')
        ->assertActionHasLabel('save', 'Publish now')
        ->set('data.name', 'Winter sale')
        ->callAction('saveDraft')
        ->assertNotified('Saved. Goes live 3 January 2027, 09:00.');

    expect($sale->refresh()->name)->toBe('Winter sale')
        ->and($sale->visible_from?->toDateTimeString())->toBe('2027-01-03 09:00:00')
        ->and($sale->publishVisibilityState())->toBe(PublishVisibilityStateEnum::scheduled);

    // The first button in the bar is Save, and Publish now is in the menu of its arrow.
    $bar = $form->instance()->getCachedHeaderActions();
    expect($bar[0]->getName())->toBe('saveDraft')
        ->and(array_keys($bar[1]->getFlatActions()))->toContain('save');

    $form->callAction('save');
    expect($sale->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('offers Publish again for a draft that missed its date', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null]);
    Date::setTestNow('2027-01-03 09:10:00');

    ($this->open)()->assertActionHasLabel('save', 'Publish')->assertActionHasLabel('saveDraft', 'Save draft');
});

it('offers what was typed after an older version was restored', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->call('reloadAfterVersionRestore', $this->page->id)->assertRedirect();

    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Winter hours');
});

it('dates only the draft somebody saw, and only for who may publish the page', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('saveDraft');
    $seen = PageDraft::of($this->page)?->revision;
    ($this->as)($this->colleague);
    ($this->open)()->set('data.name', 'Cleo’s words')->callAction('saveDraft');
    $newest = PageDraft::of($this->page)?->revision;
    $new = $this->desk->pageNamed('New page', ['visible_from' => PagePublishSentinel::draftValue()]);
    $date = CarbonImmutable::parse('2027-01-03 09:00:00');

    expect(function () use ($date, $seen): void {
        SchedulePageAction::run($this->page, $this->editor, $date, null, $seen);
    })->toThrow(PageDraftSavedMeanwhileException::class)
        ->and(function () use ($date, $newest): void {
            SchedulePageAction::run($this->page, $this->author, $date, null, $newest);
        })->toThrow(AuthorizationException::class)
        ->and(function () use ($new, $date): void {
            SchedulePageAction::run($new, $this->author, $date, null, null);
        })->toThrow(AuthorizationException::class)
        ->and(PageDraft::of($this->page)?->goes_live_at)->toBeNull();
});

it('drops the date of a draft whose page is in the bin, so that it does not go live when the page comes back', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null]);
    $this->page->refresh()->delete();
    Date::setTestNow('2027-01-03 09:00:30');

    expect(PublishDuePageDraftsAction::run())->toBe(0)
        ->and(($this->draftName)())->toBe('Winter hours')
        ->and(PageDraft::of($this->page)?->goes_live_at)->toBeNull();
});

it('says before a draft gets a date that timed tasks do not run, and afterwards that it is late', function (): void {
    $description = fn (): string => (string) ($this->open)()->mountAction('schedulePage')->instance()->getMountedAction()?->getModalDescription();
    expect($description())->toContain('has not run its timed tasks lately');

    resolve(SchedulerHeartbeat::class)->record();
    expect($description())->toBe('');

    ($this->open)()->set('data.name', 'Winter hours')->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null]);
    Date::setTestNow('2027-01-03 09:10:00');
    ($this->open)()->assertSee('Was to go live today 09:00, and has not');
});

it('says that a dated draft goes live at its date when it is saved, and what its two links change', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null])
        ->assertSeeHtml('aria-label="Change the dates"')
        ->assertSeeHtml('aria-label="Cancel the dates"')
        ->set('data.name', 'Winter opening hours')
        ->callAction('saveDraft')
        ->assertNotified('Saved. Goes live 3 January 2027, 09:00.');

    // An author may not publish it: the date is dropped, and nothing says that it goes live.
    ($this->as)($this->author);
    ($this->open)()->set('data.name', 'Ada’s words')->callAction('saveDraft')->assertNotified('Draft saved. Visitors do not see it.');
});

it('has the time zone in the window for the dates and in the one that cancels them', function (): void {
    ($this->open)()->set('data.name', 'Winter hours')
        ->mountAction('schedulePage')
        ->assertMountedActionModalSee('Times are in the UTC time zone.')
        ->unmountAction()
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null])
        ->mountAction('cancelPageSchedule')
        ->assertMountedActionModalSee('09:00 (UTC)');
});

it('lets Change wait for a file that is still on its way, as Schedule in the menu does', function (): void {
    $html = ($this->open)()->set('data.name', 'Winter hours')
        ->callAction('schedulePage', ['goes_live' => '2027-01-03 09:00:00', 'comes_down' => null])
        ->html();
    $change = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-page-saving-line] [aria-label="Change the dates"]');

    expect($change?->getAttribute('data-capell-waits-for-uploads'))->toBe(__('capell-admin::message.wait_for_upload'))
        ->and($change?->getAttribute('data-capell-upload-failed'))->toBe(__('capell-admin::message.upload_failed'));
});

it('says in German why a photo or file stops a save or a restore', function (string $key): void {
    expect(Lang::hasForLocale('capell-admin::scratch_drafts.' . $key, 'de'))->toBeTrue();
})->with(['images_lost', 'image_without_description', 'uploads_lost', 'upload_without_name', 'restore_incompatible']);
