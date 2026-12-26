<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Core\Models\Page;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Illuminate\Http\UploadedFile;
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

it('refuses a phone photo in HEIC in every picture box, and names what it takes', function (string $box): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();
    // The bytes every HEIC file starts with, so PHP knows the file for what it is.
    $heic = UploadedFile::fake()->createWithContent('IMG_0042.HEIC', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic" . str_repeat("\0", 64));

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.meta.image_source.type', $box === 'data.image' ? 'media' : 'upload')
        ->set($box, [$heic])
        ->call('save')
        ->assertHasErrors([$box]);

    expect($editor->errors()->first($box))->toBe('This is not a picture that every browser shows. Save it as a JPG or PNG, then choose it again. WebP, GIF, AVIF and SVG work too.')
        ->and($page->refresh()->getMedia('image'))->toBeEmpty();
})->with(['a picture from Media' => 'data.image', 'a picture for this page alone' => 'data.meta.image_source.path']);

it('keeps the picture types when a form asks for "any image"', function (): void {
    $field = resolve(AdminMediaFieldFactory::class)->make('image');
    assert($field instanceof SpatieMediaLibraryFileUpload);

    expect($field->image()->getAcceptedFileTypes())->toBe(LibraryUploadRule::PICTURE_TYPES)
        ->and($field->getAcceptedFileTypes())->not->toContain('image/*')
        ->and($field->getAcceptedFileTypes())->not->toContain('image/heic');
});

it('stores a drawing, which has no size of its own to read', function (): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();
    $drawing = UploadedFile::fake()->createWithContent('logo.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20"/></svg>');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.meta.image_source.type', 'media')
        ->set('data.image', [$drawing])
        ->call('save')
        ->assertHasNoErrors();

    expect($page->refresh()->getMedia('image'))->toHaveCount(1);
});

it('draws one picture as wide as its box, so its buttons do not lie over each other', function (): void {
    $field = resolve(AdminMediaFieldFactory::class)->make('image');
    assert($field instanceof SpatieMediaLibraryFileUpload);

    expect($field->getPanelLayout())->toBe('compact')
        ->and($field->multiple()->getPanelLayout())->toBe('grid');
});
