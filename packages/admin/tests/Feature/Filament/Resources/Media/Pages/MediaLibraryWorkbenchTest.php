<?php

declare(strict_types=1);

use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Preferences\AdminUserPreferenceStore;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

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
    $component->assertSee('campaign-hero.png')->assertSee(__('capell-admin::media.attached_to'));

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

it("shows a person limited to one site only that site's cards", function (): void {
    $own = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $ownMedia = CapellMedia::factory()->model($own)->fileType('png')->createOne(['collection_name' => 'uploads', 'file_name' => 'own-site-card.png']);
    $otherMedia = CapellMedia::factory()->model($other)->fileType('png')->createOne(['collection_name' => 'uploads', 'file_name' => 'other-site-card.png']);

    test()->actingAs(ScopedAdminUser::make(collect([$own->getKey()])));

    $component = Livewire::test(ListMedia::class);

    expect($component->instance()->tableLayout())->toBe(TableLayoutEnum::Grid);

    $component
        ->assertCanSeeTableRecords([$ownMedia])
        ->assertCanNotSeeTableRecords([$otherMedia])
        ->assertSee('own-site-card.png')
        ->assertDontSee('other-site-card.png');
});
