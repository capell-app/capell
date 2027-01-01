<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Tests\Fixtures\KeepsTypedWorkEditUser;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Date;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Filament::bootCurrentPanel();
    Language::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();
});

/** Words typed by the signed-in person, and saved over by a colleague an hour later. */
function continuedWorkPage(): Page
{
    $author = test()->authenticatedUser();
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Mine')->call('autosave');

    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    Date::setTestNow(now()->addHour());
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Theirs')->call('save')->assertHasNoErrors();

    test()->actingAs($author);
    Date::setTestNow(now()->addHour());

    return $page->refresh();
}

function continueWork(Page $page): Testable
{
    $draft = EditorScratchDraft::query()->sole();

    return Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->call('restoreEditorScratchDraft', $page->getKey(), $draft->payload, $draft->id, $draft->revision, $draft->content_hash);
}

it('still says that a colleague saved the page when continued work is left again', function (): void {
    $page = continuedWorkPage();
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->assertSee('Ada Colleague has saved this since.');

    continueWork($page)->assertSet('data.name', 'Mine')->set('data.name', 'Mine, and more')->call('autosave');
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->assertSee('You have unsaved work from')->assertSee('Ada Colleague has saved this since.');

    continueWork($page)->assertSet('data.name', 'Mine, and more')->call('autosave');
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->assertSee('Ada Colleague has saved this since.');
});

it('asks once, by name, before a save of continued work replaces what a colleague saved', function (string $save): void {
    $page = continuedWorkPage();

    $editor = continueWork($page)->call($save)
        ->assertActionMounted('replaceNewerSave')
        ->assertMountedActionModalSee('Replace what Ada Colleague saved?');
    expect($page->refresh()->name)->toBe('Theirs')->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Mine');

    $editor->callMountedAction()->assertHasNoErrors();
    expect($page->refresh()->name)->toBe('Mine')->and(EditorScratchDraft::query()->count())->toBe(0);

    // Answered and saved: the next save of this tab is an ordinary one.
    $editor->set('data.name', 'Mine again')->call($save)->assertActionNotMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Mine again');
})->with(['save', 'saveAndPublish', 'saveFormOnly']);

it('leaves the page alone when the question is closed, and asks again at the next save', function (): void {
    $page = continuedWorkPage();

    continueWork($page)->call('save')->unmountAction()->call('save')->assertActionMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Theirs');
});

it('asks nothing when nobody else saved the page since', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Mine')->call('autosave');

    continueWork($page)->call('save')->assertActionNotMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Mine');
});

it('asks before the copy in the browser replaces what a colleague saved', function (): void {
    $author = test()->authenticatedUser();
    $page = Page::factory()->withTranslations()->createOne();
    $opened = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    $version = $opened->get('pageVersionOpen');
    $data = [...$opened->get('data'), 'name' => 'Last words'];
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    $this->travel(1)->hours();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Theirs')->call('save');
    test()->actingAs($author);
    $this->travel(1)->hours();

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->call('restoreBrowserCopy', $data, $version)
        ->call('save')->assertActionMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Theirs');
});

it("drops the earlier words of a tab once the last ones in the browser were answered for, and only the person's own", function (string $answer): void {
    $page = Page::factory()->withTranslations()->createOne();
    $left = Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Earlier words')->call('autosave', 'abc-1');
    $tab = $left->get('scratchDraftContext');
    $data = [...$left->get('data'), 'name' => 'Last words'];
    $author = test()->authenticatedUser();

    test()->actingAs(test()->createUserWithRole('super_admin'));
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->call('discardBrowserCopy', $tab);
    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Earlier words');

    test()->actingAs($author);
    $back = Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSet('wordsLeftPrint', 'abc-1')->assertSet('wordsLeftTab', $tab);
    $answer === 'continue' ? $back->call('restoreBrowserCopy', $data, null, $tab) : $back->call('discardBrowserCopy', $tab);

    expect(EditorScratchDraft::query()->get()->pluck('payload.name')->all())->toBe($answer === 'continue' ? ['Last words'] : []);
})->with(['continue', 'discard']);

it("asks whose is right when continued work on another record would replace a colleague's", function (): void {
    Site::factory()->withTranslations()->createOne();
    $author = test()->authenticatedUser();
    $person = test()->createUserWithRole('super_admin', ['name' => 'Before']);
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $person->getKey()])->set('data.name', 'Mine')->call('keepTypedWork');
    $this->travel(5)->minutes();
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $person->getKey()])->set('data.name', 'Theirs')->call('save')->assertHasNoErrors();
    test()->actingAs($author);

    $continue = function () use ($person): Testable {
        $work = EditorScratchDraft::query()->sole();

        return Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $person->getKey()])
            ->assertSee('has saved this since.')
            ->call('continueTypedWork', $work->id, $work->revision);
    };

    // Left again, it is still said.
    $continue()->set('data.name', 'Mine, and more')->call('keepTypedWork');
    $editor = $continue()->assertSet('data.name', 'Mine, and more')->call('save');
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    $messages = array_values($mailbox->pull());
    expect($person->refresh()->getAttribute('name'))->toBe('Theirs')
        ->and(json_encode($messages))->toContain('Ada Colleague');

    $editor->dispatch('capell-save-mine-anyway', form: $editor->id())->assertHasNoErrors();
    expect($person->refresh()->getAttribute('name'))->toBe('Mine, and more')->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('stores no mark of a password with the words', function (): void {
    Site::factory()->withTranslations()->createOne();
    $person = test()->createUserWithRole('super_admin', ['name' => 'Before']);
    Livewire::test(KeepsTypedWorkEditUser::class, ['record' => $person->getKey()])
        ->set('data.password', 'typed-secret')->set('data.name', 'Mine')->call('keepTypedWork');

    expect(json_encode(EditorScratchDraft::query()->sole()->payload))->not->toContain('password');
});

it('has nobody asked about the words of a page that was deleted, and keeps them for when it is back', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Mine')->call('autosave');
    $draft = EditorScratchDraft::query()->sole();

    $page->delete();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->call('restoreEditorScratchDraft', $page->getKey(), $draft->payload, $draft->id, $draft->revision, $draft->content_hash)
        ->call('save')->call('autosave');
    expect(Page::withTrashed()->findOrFail($page->getKey())->name)->toBe($page->name)->and($draft->fresh())->not->toBeNull();

    $page->restore();
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->assertSee('You have unsaved work from');
    continueWork($page)->assertSet('data.name', 'Mine')->call('save')->assertHasNoErrors();
    expect($page->refresh()->name)->toBe('Mine');
});

it('asks before continued work replaces an older version a colleague has brought back', function (): void {
    $author = test()->authenticatedUser();
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'First')->call('save');
    $first = RecordSaves::version($page->refresh());
    $this->travel(1)->minutes();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Second')->call('save');
    $this->travel(1)->minutes();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Mine')->call('autosave');

    $this->travel(1)->hours();
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    ApplyRollbackAction::run($page->refresh(), $first, acceptPartial: true);
    expect($page->refresh()->name)->toBe('First');

    test()->actingAs($author);
    $this->travel(1)->hours();
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->assertSee('Ada Colleague has saved this since.');
    continueWork($page)->assertSet('data.name', 'Mine')->call('save')->assertActionMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('First');
});

it('asks before continued work takes a page back to the type it had', function (ContentStructure $structure): void {
    $page = continuedWorkPage();
    $type = Blueprint::factory()->page()->contentStructure($structure)->createOne(['name' => 'Another type']);
    $page->forceFill(['blueprint_id' => $type->getKey()])->save();

    continueWork($page->refresh())->assertSet('data.name', 'Mine')->call('save')->assertActionMounted('replaceNewerSave');

    expect($page->refresh()->name)->toBe('Theirs')->and($page->blueprint_id)->toBe($type->getKey())
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Mine');
})->with([ContentStructure::Html, ContentStructure::Blocks]);

it('brings blocks back as they were typed, and stores exactly those after the question', function (): void {
    $author = test()->authenticatedUser();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->createOne();
    $page = Page::factory()->withTranslations()->createOne(['blueprint_id' => $type->getKey()]);
    $translation = $page->translations()->sole();
    $translation->update(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
        ['type' => 'content', 'data' => ['content' => '<p>Second</p>']],
    ]]);
    $path = sprintf('data.translations.record-%d.content', $translation->getKey());
    $words = static fn (): string => strip_tags((string) json_encode($translation->refresh()->getAttribute('content'), JSON_UNESCAPED_SLASHES));

    $editor = Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    $blocks = data_get($editor->instance(), $path);
    expect($blocks)->toHaveCount(2);
    // The first is taken away, the other copied in front of itself.
    $editor->set($path, ['11111111-1111-4111-8111-111111111111' => end($blocks), ...array_slice($blocks, 1)])->call('autosave');

    $this->travel(1)->hours();
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Theirs')->call('save')->assertHasNoErrors();
    test()->actingAs($author);
    $this->travel(1)->hours();

    $continued = continueWork($page);
    $brought = (string) json_encode(data_get($continued->instance(), $path));
    expect(substr_count($brought, 'Second'))->toBe(2)->and($brought)->not->toContain('First');
    expect($words())->toContain('First');

    $continued->call('save')->assertActionMounted('replaceNewerSave')->callMountedAction()->assertHasNoErrors();
    expect(substr_count($words(), 'Second'))->toBe(2)->and($words())->not->toContain('First');
});

it('still asks when continued work went into the draft of a live page first', function (): void {
    $page = continuedWorkPage();
    $page->forceFill(['visible_from' => now()->subDay()])->saveQuietly();

    $editor = continueWork($page->refresh())->callAction('saveDraft')->assertHasNoErrors();
    expect($page->refresh()->name)->toBe('Theirs')->and(EditorScratchDraft::query()->count())->toBe(0);

    $editor->call('save')->assertActionMounted('publishOverLiveChanges');
    expect($page->refresh()->name)->toBe('Theirs');
});

it('sets the chosen date once the question about a colleague is answered', function (): void {
    $page = continuedWorkPage();
    $page->forceFill(['visible_from' => PagePublishSentinel::draftValue()])->saveQuietly();
    $goesLive = now()->addDays(2)->startOfMinute();

    $editor = continueWork($page->refresh())
        ->callAction('schedulePage', ['goes_live' => $goesLive->toDateTimeString()])
        ->assertActionMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Theirs')->and($page->visible_from?->toDateTimeString())->not->toBe($goesLive->toDateTimeString());

    $editor->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Mine')->and($page->visible_from?->toDateTimeString())->toBe($goesLive->toDateTimeString());
});

it('asks about the copy in the browser of a record that records no versions, such as an article', function (): void {
    $author = test()->authenticatedUser();
    $page = Page::factory()->withTranslations()->createOne();
    EloquentStoredEvent::query()->delete();
    $opened = Livewire::test(EditPage::class, ['record' => $page->getKey()])->assertSet('wordsBeganOn', 0);
    $data = [...$opened->get('data'), 'name' => 'Last words'];
    $savedAt = $opened->get('wordsBeganAfterSaveAt');

    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']));
    $this->travel(1)->hours();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Theirs')->call('save');
    EloquentStoredEvent::query()->delete();
    test()->actingAs($author);
    $this->travel(1)->hours();

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->call('restoreBrowserCopy', $data, 0, null, $savedAt)
        ->call('save')->assertActionMounted('replaceNewerSave');
    expect($page->refresh()->name)->toBe('Theirs');
});
