<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Core\Models\Page;
use Livewire\Livewire;

it('can list child pages', function (): void {
    test()->actingAsAdmin();

    $parentPage = Page::factory()->children(5)->create();

    expect($parentPage->children)->toHaveCount(5);

    Livewire::test(ChildrenRelationManager::class, [
        'ownerRecord' => $parentPage,
        'pageClass' => EditPage::class,
    ])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.page_children_description'))
        ->assertCountTableRecords(5)
        ->assertCanSeeTableRecords($parentPage->children);
});

it('can search child pages', function (): void {
    test()->actingAsAdmin();

    $parentPage = Page::factory()->children(5)->create();

    $childPage = $parentPage->children->random();

    Livewire::test(ChildrenRelationManager::class, [
        'ownerRecord' => $parentPage,
        'pageClass' => EditPage::class,
    ])
        ->assertSuccessful()
        ->searchTable($childPage->name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([$childPage]);
});

it('offers to clear a search that hides every child page, even with its own empty-state button', function (): void {
    // Catches: a list that sets its own empty-state action losing Clear search and filters.
    test()->actingAsAdmin();

    $parentPage = Page::factory()->children(2)->create();

    Livewire::test(ChildrenRelationManager::class, [
        'ownerRecord' => $parentPage,
        'pageClass' => EditPage::class,
    ])
        ->searchTable('nothing-is-called-this')
        ->assertCountTableRecords(0)
        ->assertSee(__('capell-admin::generic.empty_list_narrowed'))
        ->assertSee(__('capell-admin::button.clear_search_and_filters'))
        ->assertSeeHtml('wire:click="removeTableFilters"')
        ->call('removeTableFilters')
        ->assertCountTableRecords(2);
});
