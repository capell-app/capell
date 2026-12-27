<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageSubclass;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Blueprint;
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

it('restores the changes after "Edit with blocks" without a warning', function (): void {
    [$page, $translation] = ownSavePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Before the switch');
    $opened = $editor->get('pageVersionOpen');

    $editor->dispatch('page-type-content-structure-updated', contentStructure: ContentStructure::Blocks);

    // The tab saved the page itself, so it goes on from the version it made.
    expect($editor->get('pageVersionOpen'))->toBe($opened + 1);

    $draft = KeptPageForms::sole();
    expect($draft['_capell_page_version'])->toBe($opened + 1)
        ->and(Arr::first($draft['translations']['record-' . $translation->getKey()]['content'])['type'])->toBe('content');

    $editor->set('data.name', 'After the switch');

    KeptPageForms::reopen(EditPage::class, $page)
        ->assertNotNotified(__('capell-admin::scratch_drafts.restored_older'))
        ->assertSet('data.name', 'After the switch')
        ->assertActionEnabled('save');
});

it('refuses to save over one’s own save in another tab, says when it was made, and warns whoever restores the words', function (string $editorClass, bool $hasVersions): void {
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

    Livewire::test($editorClass, ['record' => $page->getRouteKey()])->assertSet('data.name', 'From the second tab');
    $reloaded = KeptPageForms::reopen($editorClass, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'))->assertSet('data.name', 'Typed on in the first tab');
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

    KeptPageForms::reopen(EditPage::class, $page)
        ->assertNotNotified(__('capell-admin::scratch_drafts.restored_older'))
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
    KeptPageForms::reopen(EditPage::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));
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
        ->assertNotSet('data.name', 'My changes');
    KeptPageForms::reopen($editorClass, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));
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

it('warns about a save nobody was signed in for', function (): void {
    [$page] = ownSavePage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'My changes');

    $me = auth()->user();
    assert($me instanceof User);
    auth()->logout();
    $page->update(['name' => 'Imported']);
    test()->actingAs($me);

    KeptPageForms::reopen(EditPage::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));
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
