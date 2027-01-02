<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Filament\Components\Forms\PictureFromMediaSelect;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    $this->actingAsAdmin();
    Storage::fake('public');
    LibraryPicture::install();
    // A package that brings a library of its own puts the number of a picture there beside the settings.
    app()->bind(AdminMediaFieldFactory::class, static fn (): AdminMediaFieldFactory => new class implements AdminMediaFieldFactory
    {
        #[Override]
        public function make(string $name): TextInput
        {
            return TextInput::make($name . '_id')->extraInputAttributes(['data-other-library' => $name])->dehydrated(static fn (mixed $state): bool => filled($state));
        }
    });
    $this->site = Site::factory()->withTranslations()->createOne();
    $this->page = Page::factory()->site($this->site)->withTranslations()->createOne();
    $added = $this->site->addMedia(UploadedFile::fake()->image('file.png', 400, 300))->usingName('Harbour')->toMediaCollection('uploads', 'public');
    $this->picture = Media::query()->whereKey($added->getKey())->sole();
    // The same number in both libraries.
    $this->older = LibraryPicture::query()->forceCreate(['id' => $this->picture->id, 'path' => 'older.jpg']);
});

/** @param  array<string, mixed>  $meta */
function recordWith(string $record, array $meta): Model
{
    $model = $record === 'page' ? test()->page : test()->site;
    $model->update(['meta' => [...(array) $model->getAttribute('meta'), ...$meta]]);

    return $model->refresh();
}

function editorBesideAnotherLibrary(Model $record): Testable
{
    return Livewire::test($record instanceof Page ? EditPage::class : EditSite::class, ['record' => $record->getRouteKey()]);
}

/** @param  array<string, mixed>  $data */
function pressOn(Testable $screen, string $place, string $button, array $data = []): Testable
{
    $field = $screen->instance()->getSchema('form')?->getFlatFields(withHidden: true)['meta.' . $place . '_media_id'] ?? null;
    throw_unless($field instanceof PictureFromMediaSelect, RuntimeException::class, 'No picture from Media is offered.');

    return $screen->callAction(TestAction::make($button)->schemaComponent(Str::after((string) $field->getKey(), 'form.')), $data);
}

function pictureShownBy(Model $record, string $place): ?Model
{
    return $record::query()->whereKey($record->getKey())->sole()->getRelationValue($place);
}

it('offers both libraries, keeps an older choice, and shows the picture of Media once one is chosen', function (string $record, string $place): void {
    $model = recordWith($record, [$place . '_id' => $this->older->id]);

    editorBesideAnotherLibrary($model)
        ->assertSeeHtml('data-other-library="' . $place . '"')
        ->assertFormFieldVisible('meta.' . $place . '_media_id')
        ->call('save')->assertHasNoFormErrors();
    expect(pictureShownBy($model, $place))->toBeInstanceOf(LibraryPicture::class);

    $screen = pressOn(editorBesideAnotherLibrary($model), $place, 'select', ['selection' => $this->picture->id])
        ->assertHasNoActionErrors()
        ->assertDontSeeHtml('data-other-library="' . $place . '"');
    $screen->call('save')->assertHasNoFormErrors();
    expect(pictureShownBy($model, $place))->toBeInstanceOf(Media::class)
        ->and(data_get($model->refresh()->getAttribute('meta'), $place . '_id'))->toEqual($this->older->id);

    // The older one was out of sight, so it is not taken off with it.
    pressOn(editorBesideAnotherLibrary($model), $place, 'takeOff')->call('save')->assertHasNoFormErrors();
    expect(pictureShownBy($model, $place))->toBeInstanceOf(LibraryPicture::class);

    pressOn(editorBesideAnotherLibrary($model), $place, 'takeOff')->call('save')->assertHasNoFormErrors();
    expect(pictureShownBy($model, $place))->toBeNull()
        ->and(Media::query()->whereKey($this->picture->id)->exists())->toBeTrue()
        ->and(LibraryPicture::query()->whereKey($this->older->id)->exists())->toBeTrue();
})->with([
    'the picture of a page' => ['page', 'image'],
    'the logo of a site' => ['site', 'logo'],
]);

it('still shows a picture that the record uploaded before there was another library', function (string $record, string $place): void {
    $model = $record === 'page' ? $this->page : $this->site;
    $upload = $model->addMedia(UploadedFile::fake()->image('own.png', 90, 60))->toMediaCollection($place, 'public');

    editorBesideAnotherLibrary($model)
        ->assertFormFieldVisible(($record === 'page' ? '' : 'meta.') . $place)
        ->call('save')->assertHasNoFormErrors();

    expect(pictureShownBy($model, $place)?->getKey())->toBe($upload->getKey());
})->with([
    'the picture of a page' => ['page', 'image'],
    'the logo of a site' => ['site', 'logo'],
]);
