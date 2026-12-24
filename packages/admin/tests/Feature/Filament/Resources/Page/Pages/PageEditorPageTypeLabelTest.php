<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Page\BlueprintSelect;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('page');

it('labels the page blueprint field as Page type in the page editor, the glossary word', function (): void {
    test()->actingAsAdmin();

    $page = Page::factory()->withTranslations()->createOne();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldExists('blueprint_id', fn (Field $field): bool => $field->getLabel() === 'Page type');
});

it('names the type of a page that a package made, and saves the page with it', function (string $group): void {
    test()->actingAsAdmin();

    $type = Blueprint::factory()->page()->createOne(['name' => 'Article list', 'group' => $group]);
    $page = Page::factory()->type($type)->withTranslations()->createOne(['name' => 'Blog', 'visible_from' => now()->subDay()]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertFormFieldExists('blueprint_id', fn (BlueprintSelect $field): bool => $field->getOptionLabel() === 'Article list')
        ->set('data.name', 'News')
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('News')
        ->and($page->blueprint_id)->toBe($type->getKey());

    // Another page is still not offered it.
    Livewire::test(EditPage::class, ['record' => Page::factory()->withTranslations()->createOne()->getRouteKey()])
        ->assertFormFieldExists('blueprint_id', fn (BlueprintSelect $field): bool => ! array_key_exists($type->getKey(), $field->getOptions()));
})->with([BlueprintGroupEnum::Results->value, 'event']);
