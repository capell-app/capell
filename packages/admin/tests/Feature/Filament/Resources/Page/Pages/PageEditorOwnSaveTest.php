<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageSubclass;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Arr;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @return array{Page, Translation} */
function ownSavePage(): array
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Live name', 'visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => '<p>Live words</p>'])->create();

    return [$page, $translation];
}

function saveAsColleague(Closure $save): void
{
    $me = auth()->user();
    assert($me instanceof User);
    test()->actingAs(User::factory()->createOne());
    $save();
    test()->actingAs($me);
}

it('reopens on the changes after "Edit with blocks" and asks nothing', function (): void {
    [$page, $translation] = ownSavePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Before the switch');
    $opened = $editor->get('pageVersionOpen');

    $editor->dispatch('page-type-content-structure-updated', contentStructure: ContentStructure::Blocks);

    // The tab saved the page itself, so it goes on from the version it made.
    expect($editor->get('pageVersionOpen'))->toBe($opened + 1);

    $draft = EditorScratchDraft::query()->sole()->payload;
    expect($draft['_capell_page_version'])->toBe($opened + 1)
        ->and(Arr::first($draft['translations']['record-' . $translation->getKey()]['content'])['type'])->toBe('content');

    $editor->set('data.name', 'After the switch');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', false)
        ->assertSet('defaultAction', null)
        ->assertSet('data.name', 'After the switch')
        ->assertActionEnabled('save');
});

it('asks about one’s own save in another tab, says when it was made, and asks nothing after an answer', function (string $editorClass, bool $hasVersions): void {
    $this->travelTo(now()->setTime(9, 0));
    [$page] = ownSavePage();

    if (! $hasVersions) {
        StoredEvent::query()->toBase()->delete();
    }

    $first = Livewire::test($editorClass, ['record' => $page->getRouteKey()]);
    $second = Livewire::test($editorClass, ['record' => $page->getRouteKey()]);
    $first->set('data.name', 'From the first tab');

    $this->travel(5)->minutes();
    $second->set('data.name', 'From the second tab')->call('save')->assertHasNoErrors();

    if (! $hasVersions) {
        StoredEvent::query()->toBase()->delete();
    }

    $this->travel(5)->minutes();
    $time = DisplayDate::dateTime(now()->subMinutes(5), ScheduleTime::zoneFor($page));

    // Not reloaded, the first tab may not save over it.
    $first->set('data.name', 'Typed on in the first tab')
        ->call('save')
        ->assertNotified(__('capell-admin::message.newer_save_blocked_own', ['time' => $time]))
        ->assertSet('newerSaveBy', null)
        ->assertSet('newerOwnSaveAt', $time);
    expect($page->refresh()->name)->toBe('From the second tab');

    $reloaded = Livewire::test($editorClass, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', true)
        ->assertSet('data.name', 'From the second tab');
    expect((string) $reloaded->instance()->resolveStaleAutosaveAction()->getModalDescription())
        ->toContain('You saved this page in another tab at ' . $time);

    $reloaded->callAction('resolveStaleAutosave')->assertSet('data.name', 'Typed on in the first tab');
    Livewire::test($editorClass, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', false);
    $reloaded->call('save')->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('Typed on in the first tab');
})->with([
    'a page' => [EditPage::class, true],
    'a record without versions' => [EditPageSubclass::class, false],
]);

it('never takes what this tab saved for a newer version', function (): void {
    [$page] = ownSavePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');

    // Buttons of the editor, then the Publish panel beside the form, each save the page and leave the words alone.
    $editor->callAction('unpublishPage');

    $opened = $editor->get('pageVersionOpen');
    $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])->callAction('publishNow');
    $sent = collect(data_get($panel->effects, 'dispatches'))->firstWhere('name', 'editor-record-changed-here');
    expect($sent['params'] ?? null)->toMatchArray(['recordId' => $page->getKey(), 'before' => $opened]);
    $editor->dispatch('editor-record-changed-here', ...$sent['params'])->assertSet('pageVersionOpen', $sent['params']['after']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', 'My changes');

    $editor->call('save')->assertHasNoErrors()->assertNotNotified(__('capell-admin::message.newer_save_blocked_body'));
    $editor->set('data.name', 'Saved twice')->call('save')->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('Saved twice');
});

it('does not let a change made here hide a save made elsewhere before it', function (Closure $changeHere): void {
    [$page] = ownSavePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'From another tab')->call('save')->assertHasNoErrors();
    $editor->set('data.name', 'My later changes');

    $changeHere($editor, $page);

    $editor->call('save')->assertSet('newerOwnSaveAt', fn (?string $time): bool => $time !== null);
    expect($page->refresh()->name)->toBe('From another tab');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
})->with([
    'a button of the editor' => [fn (): Closure => fn (Testable $editor): Testable => $editor->callAction('unpublishPage')],
    'the Publish panel' => [fn (): Closure => function (Testable $editor, Page $page): void {
        $panel = Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])->callAction('unpublish');
        $sent = collect(data_get($panel->effects, 'dispatches'))->firstWhere('name', 'editor-record-changed-here');
        $editor->dispatch('editor-record-changed-here', ...$sent['params']);
    }],
]);

it('still notices a colleague’s save when one’s own came after it', function (string $editorClass): void {
    [$page, $translation] = ownSavePage();
    Livewire::test($editorClass, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');

    $this->travel(5)->minutes();
    saveAsColleague(function () use ($translation, $page): void {
        $translation->update(['title' => 'Saved by a colleague']);
        $page->refresh()->update(['name' => 'Saved by a colleague']);
    });
    $this->travel(5)->minutes();
    $page->refresh()->update(['name' => 'Saved by me']);

    Livewire::test($editorClass, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', true)
        ->assertNotSet('data.name', 'My changes');
})->with(['a page' => EditPage::class, 'a record without versions' => EditPageSubclass::class]);

it('refuses to save over text only a colleague changed on a record without versions', function (): void {
    [$page, $translation] = ownSavePage();
    $editor = Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()]);

    $this->travel(5)->minutes();
    saveAsColleague(fn (): bool => $translation->update(['title' => 'Saved by a colleague']));

    $editor->set('data.name', 'My changes')->call('save');

    expect($editor->get('newerSaveBy'))->not->toBeNull()
        ->and($page->refresh()->name)->toBe('Live name');
});

it('asks about a save nobody was signed in for', function (): void {
    [$page] = ownSavePage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');

    $me = auth()->user();
    assert($me instanceof User);
    auth()->logout();
    $page->update(['name' => 'Imported']);
    test()->actingAs($me);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
});

it('frees the form at once and does not ask again after either answer', function (string $answer, string $name): void {
    [$page] = ownSavePage();
    $me = auth()->user();
    assert($me instanceof User);
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');
    saveAsColleague(fn (): bool => $page->update(['name' => 'Saved by a colleague']));

    // The colleague is still on the page, so nothing autosaves for anybody else.
    ContentLock::query()->delete();
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Sam']));
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    test()->actingAs($me);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
    $answer === 'mine'
        ? $editor->callAction('resolveStaleAutosave')
        : $editor->callAction(['resolveStaleAutosave', 'useSavedPage']);

    $editor->assertSet('autosaveIsStale', false)->assertSet('data.name', $name);
    expect($editor->instance()->getSchema('form')->isDisabled())->toBeFalse()
        ->and($page->refresh()->name)->toBe('Saved by a colleague');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', false)
        ->assertSet('defaultAction', null)
        ->assertSet('data.name', $name);
})->with([
    'Keep mine' => ['mine', 'My changes'],
    'Use the published version' => ['published', 'Saved by a colleague'],
]);

it('shows the newest version when it was saved again while the question was open', function (bool $byColleague): void {
    [$page] = ownSavePage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');
    saveAsColleague(fn (): bool => $page->update(['name' => 'Saved by a colleague']));

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
    $again = fn (): bool => $page->update(['name' => 'Saved once more']);
    $byColleague ? saveAsColleague($again) : $again();

    $editor->callAction(['resolveStaleAutosave', 'useSavedPage'])
        ->assertSet('data.name', 'Saved once more')
        ->call('save')
        ->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('Saved once more');
})->with(['by a colleague' => true, 'by the same person in another tab' => false]);

it('asks again when the page was saved once more before Keep mine', function (): void {
    [$page] = ownSavePage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');
    $page->update(['name' => 'Saved in another tab']);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
    $page->update(['name' => 'Saved there once more']);
    $editor->callAction('resolveStaleAutosave')->assertSet('data.name', 'My changes')->call('save');

    expect($page->refresh()->name)->toBe('Saved there once more');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
});

it('tells the browser which versions somebody else saved', function (): void {
    [$page] = ownSavePage();
    saveAsColleague(fn (): bool => $page->update(['name' => 'Saved by a colleague']));

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $theirs = $editor->get('pageVersionOpen');
    expect($theirs)->toBeGreaterThan(0)
        ->and($editor->get('otherVersionOpen'))->toBe($theirs);

    $editor->set('data.name', 'Published by me')->call('saveAndPublish')->assertHasNoErrors();

    expect($editor->get('pageVersionOpen'))->toBe($theirs + 1)
        ->and($editor->get('otherVersionOpen'))->toBe($theirs);
});
