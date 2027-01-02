<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Filament\Components\Forms\PictureFromMediaSelect;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('site');

beforeEach(function (): void {
    $this->actingAsAdmin();
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->withTranslations()->createOne(['name' => 'Harbour Café', 'meta' => ['business_name' => 'Harbour']]);
    $this->picture = siteFile($this->site, 'Crest');
});

function siteFile(Site $site, string $name, string $collection = 'uploads'): Media
{
    $added = $site->addMedia(UploadedFile::fake()->image('file.png', 400, 300))->usingName($name)->toMediaCollection($collection, 'public');

    return Media::query()->whereKey($added->getKey())->firstOrFail();
}

function siteForm(): Testable
{
    return Livewire::test(EditSite::class, ['record' => test()->site->getRouteKey()]);
}

function chooseForSite(string $place, Media $picture): Testable
{
    $screen = siteForm()->fillForm(['meta.' . $place . '_source_choosing' => true]);
    $field = $screen->instance()->getSchema('form')?->getFlatFields(withHidden: true)['meta.' . $place . '_media_id'] ?? null;
    throw_unless($field instanceof PictureFromMediaSelect, RuntimeException::class, 'The site offers no picture from Media.');

    return $screen->callAction(TestAction::make('select')->schemaComponent(Str::after((string) $field->getKey(), 'form.')), ['selection' => $picture->id]);
}

function takeOffFromSite(string $place): Testable
{
    $screen = siteForm();
    $field = $screen->instance()->getSchema('form')?->getFlatFields(withHidden: true)['meta.' . $place . '_media_id'];

    return $screen->callAction(TestAction::make('takeOff')->schemaComponent(Str::after((string) $field?->getKey(), 'form.')));
}

it('puts a picture of Media on the site, keeps it on the next save, and keeps the other settings', function (string $place, string $relation): void {
    chooseForSite($place, $this->picture)->assertHasNoActionErrors()->call('save')->assertHasNoFormErrors();
    expect(Site::query()->whereKey($this->site->id)->sole()->getRelationValue($relation)?->getKey())->toBe($this->picture->id);

    siteForm()->assertSee('Crest')->call('save')->assertHasNoFormErrors();
    $site = Site::query()->whereKey($this->site->id)->sole();
    expect($site->getRelationValue($relation)?->getKey())->toBe($this->picture->id)
        ->and(data_get($site->meta, 'business_name'))->toBe('Harbour');
})->with([
    'logo' => ['logo', 'logo'],
    'logo for dark backgrounds' => ['logo_inverted', 'logoInverted'],
    'share picture' => ['image', 'image'],
]);

it('refuses another site’s picture as the logo, in the window and when the number is sent', function (): void {
    $theirs = siteFile(Site::factory()->createOne(), 'Theirs');

    chooseForSite('logo', $theirs)->assertHasActionErrors(['selection']);
    siteForm()->set('data.meta.logo_source_choosing', true)->set('data.meta.logo_media_id', $theirs->id)->call('save')->assertHasErrors(['data.meta.logo_media_id']);
    siteForm()->set('data.meta.logo_media_id', $theirs->id)->call('save');

    expect(Site::query()->findOrFail($this->site->id)->logo)->toBeNull();
});

it('keeps an older uploaded logo when the form is saved, and behind a chosen one', function (): void {
    $upload = siteFile($this->site, 'Older logo', 'logo');

    siteForm()->call('save')->assertHasNoFormErrors();
    expect(Site::query()->findOrFail($this->site->id)->logo?->id)->toBe($upload->id);

    chooseForSite('logo', $this->picture)->call('save')->assertHasNoFormErrors();
    expect(Site::query()->findOrFail($this->site->id)->logo?->id)->toBe($this->picture->id)
        ->and(Media::query()->whereKey($upload->id)->exists())->toBeTrue();

    // Nobody saw the older one while the chosen one was in front of it, so Remove does not delete it.
    takeOffFromSite('logo')->call('save')->assertHasNoFormErrors();
    expect(Site::query()->findOrFail($this->site->id)->logo?->id)->toBe($upload->id);

    takeOffFromSite('logo')->call('save')->assertHasNoFormErrors();
    expect(Site::query()->findOrFail($this->site->id)->logo)->toBeNull();
});

it('says in Media that the site uses its logo, refuses to delete it, and lets it go once it is taken off', function (): void {
    chooseForSite('logo', $this->picture)->call('save')->assertHasNoFormErrors();
    defer()->invoke();

    Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])->assertActionDisabled('delete-media')->assertSee('Harbour Café');
    expect(DeleteMediaAction::run($this->picture)?->preventsDeletion())->toBeTrue()
        ->and($this->picture->refresh()->trashed())->toBeFalse();

    takeOffFromSite('logo')->call('save')->assertHasNoFormErrors();
    defer()->invoke();

    expect(Site::query()->findOrFail($this->site->id)->logo)->toBeNull()
        ->and(DeleteMediaAction::run($this->picture->refresh()))->toBeNull();
});
