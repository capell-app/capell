<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\BuildMediaHealthStateAction;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\MediaUse;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

it('shows a photo by its own name on the cards', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'grid');
    // As on a real site, where the picture's own address holds the file name.
    config()->set('filesystems.disks.public.url', 'https://example.test/storage');
    Storage::forgetDisk('public');

    CapellMedia::factory()->model(Page::factory()->createOne())->createOne([
        'name' => 'Lemon drizzle cake',
        'file_name' => 'j8Kq2vXcT0b7RzLwN5aYdQeHsUfGmPiO1x3VnB9rMkEtJhCgWlSuZyAoDpFI4K6R.jpg',
    ]);

    $words = strip_tags(Livewire::test(ListMedia::class)->assertSuccessful()->html());

    expect($words)->toContain('Lemon drizzle cake')
        ->not->toContain('j8Kq2vXcT0b7RzLwN5aYdQeHsUfGmPiO1x3VnB9rMkEtJhCgWlSuZyAoDpFI4K6R');
});

it('counts a photo put on a page as used and leaves it out of the unused filter', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $onPage = CapellMedia::factory()->model(Page::factory()->createOne())->createOne(['name' => 'On a page']);
    $inLibrary = CapellMedia::factory()->model(Site::factory()->createOne())->createOne(['name' => 'Only in Media', 'collection_name' => 'uploads']);
    $linkedVideo = CapellMedia::factory()->model(Site::factory()->createOne())->createOne(['name' => 'Linked video', 'collection_name' => 'video']);

    Livewire::test(ListMedia::class)
        ->assertTableColumnFormattedStateSet('usage_count', 'Used on 1 page', $onPage)
        ->assertTableColumnStateSet('usage_count', 0, $inLibrary)
        ->filterTable('tracked_use', 'unused')
        ->assertCanSeeTableRecords([$inLibrary, $linkedVideo])
        ->assertCanNotSeeTableRecords([$onPage])
        ->filterTable('tracked_use', 'used')
        ->assertCanSeeTableRecords([$onPage])
        ->assertCanNotSeeTableRecords([$inLibrary, $linkedVideo]);

    $unusedTile = collect(MediaResource::listKitTiles())->firstWhere('key', 'unused');

    expect(BuildMediaHealthStateAction::run($onPage)->unused)->toBeFalse()
        ->and(BuildMediaHealthStateAction::run($inLibrary)->unused)->toBeTrue()
        ->and($unusedTile)->not->toBeNull();
});

it('counts a page once when the photo is also attached to it or held by one of its properties', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $page = Page::factory()->createOne();
    $attached = CapellMedia::factory()->model($page)->createOne();
    $inProperty = CapellMedia::factory()->model($page)->createOne();

    AssetAttachment::query()->create([
        'related_type' => $page->getMorphClass(),
        'related_id' => $page->getKey(),
        'asset_type' => $attached->getMorphClass(),
        'asset_id' => $attached->getKey(),
        'order' => 1,
    ]);
    PagePropertyValue::factory()->create([
        'site_id' => $page->site_id,
        'page_id' => $page->id,
        'property_definition_id' => PropertyDefinition::factory()->create()->id,
        'translation_id' => null,
        'value_text' => null,
        'media_id' => $inProperty->id,
    ]);

    Livewire::test(ListMedia::class)
        ->assertTableColumnStateSet('usage_count', 1, $attached)
        ->assertTableColumnStateSet('usage_count', 1, $inProperty);
});

it('keeps the photo of a page in the bin out of the unused filter', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $page = Page::factory()->createOne();
    $photo = CapellMedia::factory()->model($page)->createOne();
    $page->delete();

    Livewire::test(ListMedia::class)
        ->assertTableColumnStateSet('usage_count', 1, $photo)
        ->filterTable('tracked_use', 'unused')
        ->assertCanNotSeeTableRecords([$photo]);

    expect(BuildMediaHealthStateAction::run($photo)->unused)->toBeFalse();
});

it('says a file is used when only a site the person cannot open uses it', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $ownSite = Site::factory()->createOne();
    $otherPage = Page::factory()->site(Site::factory()->createOne())->createOne();
    $shared = CapellMedia::factory()->model($ownSite)->createOne(['collection_name' => 'uploads']);
    $spare = CapellMedia::factory()->model($ownSite)->createOne(['collection_name' => 'uploads']);
    AssetAttachment::query()->create([
        'related_type' => $otherPage->getMorphClass(),
        'related_id' => $otherPage->getKey(),
        'asset_type' => $shared->getMorphClass(),
        'asset_id' => $shared->getKey(),
        'order' => 1,
    ]);
    test()->actingAs(ScopedAdminUser::make(collect([$ownSite->getKey()])));

    Livewire::test(ListMedia::class)
        ->assertTableColumnStateSet('usage_count', 0, $shared)
        ->assertTableColumnFormattedStateSet('usage_count', 'Used on a site you cannot open', $shared)
        ->filterTable('tracked_use', 'unused')
        ->assertCanSeeTableRecords([$spare])
        ->assertCanNotSeeTableRecords([$shared]);

    expect(BuildMediaHealthStateAction::run($shared)->unused)->toBeFalse()
        ->and(BuildMediaHealthStateAction::run($spare)->unused)->toBeTrue();
});

it('does not count a page that no longer exists', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $orphan = CapellMedia::factory()->createOne(['model_type' => Page::class, 'model_id' => 999999]);

    Livewire::test(ListMedia::class)->assertTableColumnStateSet('usage_count', 0, $orphan);

    expect(BuildMediaHealthStateAction::run($orphan)->usageCount)->toBe(0);
});

it('looks up attachments by index, so a large library filters quickly', function (): void {
    $query = MediaUse::whereUsed(CapellMedia::query());
    $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $query->toSql(), $query->getBindings()))->pluck('detail');

    expect($plan->first(fn (string $step): bool => str_contains($step, 'asset_attachments')))
        ->toContain('asset_type=? AND asset_id=?');
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'Reads the plan of SQLite.');
