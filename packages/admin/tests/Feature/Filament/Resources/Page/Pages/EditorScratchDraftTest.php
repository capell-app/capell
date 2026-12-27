<?php

declare(strict_types=1);

use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('shows and controls only the current editor recovery draft', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $editor = auth()->user();

    SaveEditorScratchDraftAction::run(
        record: $page,
        user: $editor,
        locale: app()->getLocale(),
        context: 'page-editor',
        payload: ['name' => 'Recovered name'],
    );

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->assertSuccessful()
        ->assertSee('You have unsaved changes from')
        ->assertSee('Restore')
        ->call('discard')
        ->assertDontSee('Restore');

    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('keeps the editor form actions in the normal flow at the end of the form', function (): void {
    expect(EditPage::$formActionsAreSticky)->toBeFalse();
});

it('shows no recovery card when there is nothing to restore', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(PageScratchDraftPanel::class, ['pageId' => $page->getKey()])
        ->assertSuccessful()
        ->assertDontSee('You have unsaved changes from');
});

it('says nothing about keeping words while somebody types, and has no buttons under the form', function (): void {
    $page = Page::factory()->withTranslations()->createOne();

    $component = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertDontSee('Your changes are saved as a draft');

    $editor = $component->instance();

    expect(new ReflectionMethod($editor, 'getFormActions')->invoke($editor))->toBe([]);
});
