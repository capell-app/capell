<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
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
