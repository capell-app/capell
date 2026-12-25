<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->createOne();
    $this->pageOf = static fn (string $component): Page => Page::factory()->site($site)->withTranslations()->published()->createOne([
        'blueprint_id' => Blueprint::factory()->page()->createOne([
            'meta' => ['component' => $component, 'livewire' => true],
            'admin' => ['configurator' => 'RecipeOfAnAbsentExtension'],
        ])->getKey(),
        'meta' => null,
    ]);
});

it('says in the list which extension a page needs', function (string $component, string $expected): void {
    $page = ($this->pageOf)($component);

    Livewire::test(ListPages::class)->assertCanSeeTableRecords([$page])->assertSee($expected);
})->with([
    'named by its component' => ['capell-recipes::page.recipe', 'Needs Recipes'],
    'without a name' => ['recipes.page', 'Needs an extension'],
]);

it('says nothing about a page that can be shown', function (): void {
    $page = ($this->pageOf)('capell.page.default');

    Livewire::test(ListPages::class)->assertCanSeeTableRecords([$page])->assertDontSee('Needs an extension');
});

it('opens the form of a page whose own form went with its extension', function (): void {
    $page = ($this->pageOf)('capell-recipes::page.recipe');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertOk()->assertHasNoErrors();
});
