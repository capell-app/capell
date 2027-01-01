<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\SavePageEditorScratchDraftAction;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Enums\PageEditorScratchDraftStatus;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\PageCreationRecovery;
use Capell\Core\Actions\EditorScratchDrafts\PruneEditorScratchDraftsAction;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Filament::bootCurrentPanel();
    config()->set('app.timezone', 'UTC');
    Language::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();
});

it('says when the words were kept, and takes it back once the page is saved', function (): void {
    $this->travelTo(now()->setTime(10, 42));
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertDontSee('Kept for you at')
        ->set('data.name', 'Half a thought')->call('autosave')
        ->assertSee('Kept for you at 10:42. Visitors do not see this yet.')
        ->call('save')
        ->assertDontSee('Kept for you at');

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('says plainly that words which are too many were not kept, and leaves the earlier ones', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Short')->call('autosave');

    $editor->set('data.name', str_repeat('a', SaveEditorScratchDraftAction::MAX_BYTES + 1))->call('autosave')
        ->assertSee('Not kept: there is too much on this page.')
        ->assertDontSee('Kept for you at');

    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Short');
    $editor->set('data.name', 'Short again')->call('autosave')->assertDontSee('Not kept: there');
});

it('refuses a form above the limit for everybody who keeps one', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $result = SavePageEditorScratchDraftAction::run(new PageEditorScratchDraftInputData(
        page: $page,
        user: test()->authenticatedUser(),
        locale: 'en',
        payload: ['name' => str_repeat('a', SaveEditorScratchDraftAction::MAX_BYTES)],
        context: 'page-editor',
    ));

    expect($result->status)->toBe(PageEditorScratchDraftStatus::TooLarge)->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('says before the choice that a colleague has saved the page since', function (): void {
    $author = test()->authenticatedUser();
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Mine')->call('autosave');

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])->assertDontSee('has saved this since');

    $colleague = test()->createUserWithRole('super_admin', ['name' => 'Ada Colleague']);
    $this->actingAs($colleague);
    // The author closed the tab, so their lock has run out.
    $this->travel(1)->hours();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Theirs')->call('save')->assertHasNoErrors();

    $this->actingAs($author);
    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->assertSee('You have unsaved work from')
        ->assertSee('Ada Colleague has saved this since.')
        ->assertSee('Continue');

    expect($page->refresh()->name)->toBe('Theirs');
});

it('says when a new page was kept, and offers it no more once it was continued and made', function (): void {
    $this->travelTo(now()->setTime(10, 42));
    $site = Site::factory()->withTranslations()->createOne();
    Livewire::test(CreatePage::class)->set('data.site_id', $site->id)->set('data.name', 'Unfinished')
        ->assertSee('Kept for you at 10:42. Visitors do not see this yet.');

    $draft = EditorScratchDraft::query()->sole();
    $second = Livewire::test(CreatePage::class)->set('data.site_id', $site->id)
        ->assertSee('You have unsaved work from today 10:42')
        ->call('restoreCreationRecovery', $draft->id, $draft->revision, $draft->content_hash)
        ->assertSet('data.name', 'Unfinished')
        ->assertDontSee('You have unsaved work from');

    expect(EditorScratchDraft::query()->sole()->is($draft))->toBeTrue();

    $second->set('data.layout_id', Layout::factory()->createOne()->getKey())->call('createAsDraft')->assertHasNoErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('does not offer a new record of another kind where somebody makes a page', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $user = test()->authenticatedUser();
    resolve(PageCreationRecovery::class)->of(Site::class)->save($user, $site->id, 'en', 'page-create:other-kind', null, ['name' => 'An article']);

    expect(resolve(PageCreationRecovery::class)->find($user, $site->id, 'en', null))->toBeNull()
        ->and(resolve(PageCreationRecovery::class)->of(Site::class)->find($user, $site->id, 'en', null))->not->toBeNull();
});

it('clears words nobody came back for in ninety days', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->set('data.name', 'Forgotten')->call('autosave');

    $this->travel(89)->days();
    PruneEditorScratchDraftsAction::run();
    expect(EditorScratchDraft::query()->count())->toBe(1);

    $this->travel(2)->days();
    PruneEditorScratchDraftsAction::run();
    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('asks about work left behind once, above the form', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->assertSet('wordsLeftAt', null)->set('data.name', 'Left')->call('autosave');

    $html = Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertSet('wordsLeftAt', EditorScratchDraft::query()->sole()->saved_at->getTimestampMs())
        ->html();

    expect(substr_count($html, 'data-unsaved-changes'))->toBe(1)
        ->and(strpos($html, 'data-unsaved-changes'))->toBeLessThan((int) strpos($html, 'id="form"'));
});
