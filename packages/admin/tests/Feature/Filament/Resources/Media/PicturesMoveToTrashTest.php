<?php

declare(strict_types=1);

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');
    test()->actingAsAdmin();
    $this->site = Site::factory()->createOne();
    $this->picture = $this->site->addMedia(UploadedFile::fake()->image('harbour.jpg', 90, 60))->usingName('Harbour')->toMediaCollection('uploads', 'public');
});

/** @param  list<string>  $rights */
function signInToTrash(Site $site, array $rights): void
{
    $person = User::factory()->createOne();
    $person->assignedSiteIds = collect([(int) $site->getKey()]);

    foreach ($rights as $right) {
        $person->givePermissionTo(Permission::findOrCreate(ResourceEnum::Media->permission($right), 'web'));
    }

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->actingAs($person);
}

it('offers to move pictures to the trash to who may delete them, and to nobody else', function (): void {
    signInToTrash($this->site, ['view_any', 'view', 'create', 'update']);
    Livewire::test(ListMedia::class)->assertTableBulkActionHidden('delete-unused-media');

    signInToTrash($this->site, ['view_any', 'view', 'delete']);
    Livewire::test(ListMedia::class)->assertTableBulkActionVisible('delete-unused-media')
        ->callTableBulkAction('delete-unused-media', [$this->picture]);
    expect(Media::onlyTrashed()->whereKey($this->picture->getKey())->exists())->toBeTrue();
});

it('names a picture that stays and never says its number', function (): void {
    Media::deleting(static fn (): bool => false);
    Livewire::test(ListMedia::class)->callTableBulkAction('delete-unused-media', [$this->picture]);

    expect((string) FilamentNotificationSnapshots::pull()->first()?->getBody())
        ->toContain('Harbour')
        ->not->toContain('#' . $this->picture->getKey());
});

it('shows the new picture and its size as soon as the file is replaced', function (): void {
    $this->travel(1)->minutes();
    $before = MediaDisplay::pictureUrl($this->picture, $this->picture->getUrl());
    $screen = Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()]);

    $screen->callAction('replace-file', ['replacement' => UploadedFile::fake()->image('new.jpg', 640, 480)])->assertHasNoActionErrors();

    $shown = $screen->instance()->getRecord();
    $stored = Media::query()->findOrFail($this->picture->getKey());
    expect($shown->size)->toBe($stored->size)
        ->and($shown->getWidth())->toBe(640)
        // The file keeps its address, so the screen asks for it in a way the browser has no old copy of.
        ->and(MediaDisplay::pictureUrl($shown, $shown->getUrl()))->not->toBe($before);
    $screen->assertSee('640 × 480');
});
