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

it('gives the advice about pictures only in a box that takes every kind of them', function (): void {
    $field = resolve(AdminMediaFieldFactory::class)->make('image');
    assert($field instanceof SpatieMediaLibraryFileUpload);

    expect($field->getValidationMessages())->toHaveKey('mimetypes')
        ->and($field->acceptedFileTypes(['video/mp4'])->getValidationMessages())->not->toHaveKey('mimetypes');
});

it('stores a drawing, which has no size of its own to read', function (string $svg): void {
    test()->actingAsAdmin();
    $page = Page::factory()->withTranslations()->createOne();
    $drawing = UploadedFile::fake()->createWithContent('logo.svg', $svg);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.meta.image_source.type', 'media')
        ->set('data.image', [$drawing])
        ->call('save')
        ->assertHasNoErrors();

    expect($page->refresh()->getMedia('image'))->toHaveCount(1);
})->with([
    'a simple logo' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20"/></svg>'],
    'a logo from a drawing program' => [<<<'SVG_WRAP'
    <?xml version="1.0" encoding="UTF-8"?>
    <svg id="Layer_1" data-name="Layer 1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 120 40">
      <defs>
        <style>.cls-1{fill:url(#linear-gradient);}.cls-2{fill:none;stroke:#134e4a;clip-path:url("#clip-path");}</style>
        <linearGradient id="linear-gradient" x1="0" y1="20" x2="120" y2="20" gradientUnits="userSpaceOnUse" gradientTransform="matrix(1 0 0 1 0 0)"><stop offset="0" stop-color="#0f766e"/><stop offset="1" stop-color="#134e4a"/></linearGradient>
        <radialGradient id="radial-gradient" xlink:href="#linear-gradient"/>
        <clipPath id="clip-path"><rect width="120" height="40"/></clipPath>
      </defs>
      <g style="fill:url(#radial-gradient)" transform="translate(2 2) rotate(4)"><path class="cls-1" d="M2 2h40v30H2z"/></g>
      <circle class="cls-2" cx="80" cy="20" r="12" fill="url(#radial-gradient)"/>
    </svg>
    SVG_WRAP],
]);

it('draws one picture as wide as its box, so its buttons do not lie over each other', function (): void {
    $field = resolve(AdminMediaFieldFactory::class)->make('image');
    assert($field instanceof SpatieMediaLibraryFileUpload);

    expect($field->getPanelLayout())->toBe('compact')
        ->and($field->multiple()->getPanelLayout())->toBe('grid');
});
