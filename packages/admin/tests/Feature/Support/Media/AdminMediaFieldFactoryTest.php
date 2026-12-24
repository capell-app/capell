<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('resolves the Admin-owned field adapter for first-party schemas', function (): void {
    expect(resolve(AdminMediaFieldFactory::class)->make('image'))->toBeInstanceOf(Field::class)
        ->and(MediaLibraryFileUpload::make('image'))->toBeInstanceOf(Field::class);
});

it('takes no picture larger than the site can store, and says how large one can be', function (): void {
    config()->set('files.max_upload_mb', 1);

    $field = resolve(AdminMediaFieldFactory::class)->make('image');
    assert($field instanceof SpatieMediaLibraryFileUpload);

    expect($field->getMaxSize())->toBe(1024);

    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertDontSee('Up to 1 MB.')
        ->set('data.meta.image_source_choosing', true);

    // Once under a picture from Media and once under one uploaded for this page alone.
    expect(substr_count($editor->html(), 'Up to 1 MB.'))->toBe(2);
});
