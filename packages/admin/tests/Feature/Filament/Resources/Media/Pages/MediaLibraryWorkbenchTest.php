<?php

declare(strict_types=1);

use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Preferences\AdminUserPreferenceStore;
use Capell\Admin\Tests\Fixtures\ListKit\RenderedListKitTiles;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Tests\Support\StandInPackageContent;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();
    // Uploads must commit independently of the test harness rollback.
    DB::commit();

    Storage::fake('local');
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

it('opens the media library as cards and remembers each person’s layout', function (): void {
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Campaign hero', 'file_name' => 'campaign-hero.png']);
    $first = test()->authenticatedUser();

    $component = Livewire::test(ListMedia::class)->assertCanSeeTableRecords([$media]);
    expect($component->instance()->tableLayout())->toBe(TableLayoutEnum::Grid)
        ->and($component->instance()->getTable()->getContentGrid())->not->toBeNull()
        ->and(collect($component->instance()->getTable()->getColumnsLayout())->first())->toBeInstanceOf(Stack::class);

    // Cards show the file name as the title and the readable owner line.
    $component->assertSee('Campaign hero')->assertSee(__('capell-admin::media.attached_to'));

    $component->callTableAction('switch-layout')
        ->assertTableColumnExists('usage_count');

    expect(resolve(AdminUserPreferenceStore::class)->get($first, 'media.table_layout'))->toBe('list');

    // A new page load for the same person keeps rows; someone else still gets cards.
    expect(Livewire::test(ListMedia::class)->instance()->tableLayout())->toBe(TableLayoutEnum::List);

    test()->actingAsAdmin();
    expect(Livewire::test(ListMedia::class)->instance()->tableLayout())->toBe(TableLayoutEnum::Grid);
});

it('starts with the filters collapsed and offers type and size filters', function (): void {
    $component = Livewire::test(ListMedia::class)
        ->assertTableFilterExists('size_band')
        ->assertTableFilterExists('mime_group');

    expect($component->instance()->getTable()->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible);
});

it('lists only small, medium or large files with the size filter', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $site = Site::factory()->createOne();
    $small = CapellMedia::factory()->model($site)->createOne(['collection_name' => 'uploads', 'size' => 2048]);
    $large = CapellMedia::factory()->model($site)->createOne(['collection_name' => 'uploads', 'size' => 20 * 1024 * 1024]);

    Livewire::test(ListMedia::class)
        ->filterTable('size_band', 'small')
        ->assertCanSeeTableRecords([$small])
        ->assertCanNotSeeTableRecords([$large])
        ->filterTable('size_band', 'large')
        ->assertCanSeeTableRecords([$large])
        ->assertCanNotSeeTableRecords([$small]);
});

it('keeps Edit and the other record actions on each card', function (): void {
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);

    Livewire::test(ListMedia::class)
        ->assertTableActionVisible('edit', $media)
        ->assertTableActionVisible('replace-file', $media);
});

it('says how large a replacement can be, and refuses one that is too large or not a photo', function (): void {
    config()->set('files.max_upload_mb', 1);
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);
    $refused = [
        '"notes.jpg" was not uploaded: it is damaged or is not a photo. Open it on your computer, save it again as a JPG or PNG and upload that.' => UploadedFile::fake()->createWithContent('notes.jpg', 'only words'),
        '"large.pdf" was not uploaded: it is over 1 MB. Make it smaller and upload it again.' => UploadedFile::fake()->create('large.pdf', 1500, 'application/pdf'),
    ];

    foreach ($refused as $message => $file) {
        $component = Livewire::test(ListMedia::class)
            ->mountTableAction('replace-file', $media)
            ->assertMountedActionModalSee('Up to 1 MB.')
            ->setTableActionData(['replacement' => [$file]])
            ->callMountedTableAction()
            ->assertNotNotified(__('capell-admin::media.replace_file_success'));

        expect($component->errors()->all())->toBe([$message]);
    }
});

it("shows a person limited to one site only that site's cards", function (): void {
    $own = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $ownMedia = CapellMedia::factory()->model($own)->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Own site card', 'file_name' => 'own-site-card.png']);
    $otherMedia = CapellMedia::factory()->model($other)->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Other site card', 'file_name' => 'other-site-card.png']);

    test()->actingAs(ScopedAdminUser::make(collect([$own->getKey()])));

    $component = Livewire::test(ListMedia::class);

    expect($component->instance()->tableLayout())->toBe(TableLayoutEnum::Grid);

    $component
        ->assertCanSeeTableRecords([$ownMedia])
        ->assertCanNotSeeTableRecords([$otherMedia])
        ->assertSee('Own site card')
        ->assertDontSee('Other site card');
});

it('counts each tile in SQL and opening the tile shows exactly the files it counted', function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    config()->set('capell-admin.media_library.default_layout', 'list');
    Language::factory()->english()->createOne();
    $site = Site::factory()->createOne();
    $owner = Page::factory()->createOne();
    $credited = CapellMedia::factory()->model($site)->createOne(['collection_name' => 'uploads', 'size' => 2048]);
    $uncreditedLarge = CapellMedia::factory()->model($site)->createOne(['collection_name' => 'uploads', 'size' => 20 * 1024 * 1024]);
    Translation::query()->create([
        'language_id' => Language::query()->value('id'),
        'translatable_type' => $credited->getMorphClass(),
        'translatable_id' => $credited->getKey(),
        'title' => 'Credited',
        'meta' => ['credit' => 'Capell Studio'],
    ]);
    AssetAttachment::query()->create([
        'related_type' => $owner->getMorphClass(),
        'related_id' => $owner->getKey(),
        'asset_type' => $credited->getMorphClass(),
        'asset_id' => $credited->getKey(),
        'order' => 1,
    ]);

    $html = Livewire::test(ListMedia::class)->assertSuccessful()->html();
    $counts = RenderedListKitTiles::counts($html);

    expect($counts)->toMatchArray([
        __('capell-admin::media.stats_total') => '2',
        __('capell-admin::media.stats_unused') => '1',
        __('capell-admin::media.stats_needs_credit') => '1',
        __('capell-admin::media.stats_large') => '1',
    ]);

    // Open every tile the way the list kit links it: its own filter state on the list.
    $expectedRecords = [
        'total' => [$credited, $uncreditedLarge],
        'unused' => [$uncreditedLarge],
        'needs_credit' => [$uncreditedLarge],
        'large' => [$uncreditedLarge],
    ];

    foreach (MediaResource::listKitTiles() as $tile) {
        $component = Livewire::test(ListMedia::class)->set('tableFilters', $tile->getFilters());

        $component->assertCanSeeTableRecords($expectedRecords[$tile->key], inOrder: false)
            ->assertCountTableRecords(count($expectedRecords[$tile->key]));
    }
});

it('leaves other sites out of the tile counts', function (): void {
    Cache::flush();
    Livewire::withoutLazyLoading();
    config()->set('capell-admin.media_library.default_layout', 'list');
    $own = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    CapellMedia::factory()->model($own)->createOne(['collection_name' => 'uploads', 'size' => 2048]);
    CapellMedia::factory()->model($other)->createOne(['collection_name' => 'uploads', 'size' => 20 * 1024 * 1024]);
    CapellMedia::factory()->model($other)->createOne(['collection_name' => 'uploads', 'size' => 2048]);

    test()->actingAs(ScopedAdminUser::make(collect([$own->getKey()])));

    $counts = RenderedListKitTiles::counts(Livewire::test(ListMedia::class)->html());

    expect($counts[__('capell-admin::media.stats_total')])->toBe('1')
        ->and($counts[__('capell-admin::media.stats_large')])->toBe('0');
});

it('sets alt text and rights credit on the selected media in one go', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    Language::factory()->english()->createOne();
    $site = Site::factory()->createOne();
    $image = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);
    $untouched = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);

    Livewire::test(ListMedia::class)
        ->assertTableBulkActionExists('set-media-details')
        ->callTableBulkAction('set-media-details', [$image], ['alt' => 'A red door', 'credit' => 'Capell Studio']);

    $meta = Translation::query()->where('translatable_id', $image->getKey())->where('translatable_type', $image->getMorphClass())->value('meta');

    expect($meta)->toMatchArray(['alt' => 'A red door', 'credit' => 'Capell Studio'])
        ->and(Translation::query()->where('translatable_id', $untouched->getKey())->where('translatable_type', $untouched->getMorphClass())->exists())->toBeFalse();
});

it('changes only media on the person’s own sites in the bulk action', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    Language::factory()->english()->createOne();
    $own = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $foreign = CapellMedia::factory()->model($other)->fileType('png')->createOne(['collection_name' => 'uploads']);
    $mine = CapellMedia::factory()->model($own)->fileType('png')->createOne(['collection_name' => 'uploads']);

    foreach (['ViewAny:Media', 'View:Media', 'Update:Media'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $editor = test()->createUserWithPermission(['ViewAny:Media', 'View:Media', 'Update:Media']);
    $editor->assignedSiteIds = collect([$own->getKey()]);

    test()->actingAs($editor);

    Livewire::test(ListMedia::class)
        ->callTableBulkAction('set-media-details', [$mine, $foreign], ['credit' => 'Capell Studio']);

    expect(mediaCredit($mine))->toBe('Capell Studio')
        ->and(mediaCredit($foreign))->toBeNull();
});

it('changes nothing for a person without permission to update media', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    Language::factory()->english()->createOne();
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);

    foreach (['ViewAny:Media', 'View:Media', 'Update:Media'] as $permission) {
        Permission::findOrCreate($permission);
    }

    $viewer = test()->createUserWithPermission(['ViewAny:Media', 'View:Media']);
    $viewer->assignedSiteIds = collect([$site->getKey()]);

    test()->actingAs($viewer);

    Livewire::test(ListMedia::class)
        ->callTableBulkAction('set-media-details', [$media], ['credit' => 'Capell Studio']);

    expect(mediaCredit($media))->toBeNull();
});

function mediaCredit(CapellMedia $media): ?string
{
    return Translation::query()
        ->where('translatable_type', $media->getMorphClass())
        ->where('translatable_id', $media->getKey())
        ->get()
        ->map(fn (Translation $translation): ?string => $translation->meta['credit'] ?? null)
        ->filter()
        ->first();
}

it('opens a side panel with the details of a file from its row', function (): void {
    config()->set('capell-admin.media_library.default_layout', 'list');
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Side panel hero', 'file_name' => 'side-panel-hero.png']);

    Livewire::test(ListMedia::class)
        ->mountTableAction('preview', $media)
        ->assertSee('Side panel hero');

    expect(view('capell-admin::filament.resources.media.preview', ['previewUrl' => null, 'name' => 'Side panel hero', 'details' => ['Size' => '1 KB']])->render())
        ->toContain('Size')
        ->toContain('1 KB');
});

it('names a table that cannot be read, and moves nothing', function (): void {
    Exceptions::fake();
    $spare = CapellMedia::factory()->model(Site::factory()->create())->createOne(['collection_name' => 'uploads']);
    config()->set('database.connections.stand_in', ['driver' => 'sqlite', 'database' => '/nowhere/at/all.sqlite', 'prefix' => '']);
    $morphMap = Relation::morphMap();
    Relation::morphMap(['noticeboard' => StandInPackageContent::class]);

    try {
        Livewire::test(ListMedia::class)->callTableBulkAction('delete-unused-media', [$spare]);
    } finally {
        Relation::morphMap($morphMap, merge: false);
    }

    $body = (string) FilamentNotificationSnapshots::pull()->last()?->getBody();
    expect($body)->toContain('noticeboards')->and($spare->refresh()->trashed())->toBeFalse();
});
