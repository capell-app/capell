<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\BuildMediaUsageItemsAction;
use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Actions\Media\RepairMediaHealthAction;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Support\Media\MediaUse;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    config()->set('capell.media.model', Media::class);
    config()->set('media-library.media_model', Media::class);
    Storage::fake('public');
    test()->actingAsAdmin();

    $this->site = Site::factory()->createOne();
    $this->picture = Media::factory()->model($this->site)->createOne(['collection_name' => 'uploads', 'name' => 'Harbour', 'file_name' => 'harbour.jpg']);
});

/** @return list<Page> */
function putOnPages(Media $picture, Site $site, string ...$names): array
{
    return array_values(array_map(static function (string $name) use ($picture, $site): Page {
        $page = Page::factory()->for($site)->createOne(['name' => $name]);
        AssetAttachment::query()->create([
            'related_type' => $page->getMorphClass(), 'related_id' => $page->getKey(),
            'asset_type' => $picture->getMorphClass(), 'asset_id' => (string) $picture->getKey(), 'order' => 1,
        ]);

        return $page;
    }, $names));
}

it('deletes a picture nothing uses, from the list and from its own page', function (): void {
    $second = Media::factory()->model($this->site)->createOne(['collection_name' => 'uploads', 'file_name' => 'second.jpg']);

    Livewire::test(ListMedia::class)->assertTableActionEnabled('delete-media', $this->picture)->callTableAction('delete-media', $this->picture);
    Livewire::test(EditMedia::class, ['record' => $second->getKey()])->assertActionEnabled('delete-media')->callAction('delete-media');

    expect($this->picture->refresh()->trashed())->toBeTrue()
        ->and($second->refresh()->trashed())->toBeTrue();
});

it('says why a picture in use cannot be deleted, lists the places and offers Replace', function (): void {
    $pages = putOnPages($this->picture, $this->site, 'About us', 'Visit', 'Opening times');
    $reason = 'Used on 3 pages, so it cannot be deleted. Replace it, or take it off these pages first.';

    Livewire::test(ListMedia::class)
        ->assertTableActionDisabled('delete-media', $this->picture)
        ->assertTableActionEnabled('replace-file', $this->picture)
        ->assertSee($reason);

    $editor = Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])
        ->assertActionDisabled('delete-media')
        ->assertActionEnabled('replace-file')
        ->assertSee($reason)
        ->assertSee(['About us', 'Visit', 'Opening times']);

    expect($editor->html())->toContain('/pages/' . $pages[0]->getKey() . '/edit')
        // The site keeps the file in its library, which is not a fourth place.
        ->and(collect(BuildMediaUsageItemsAction::run($this->picture))->pluck('title')->all())->toBe(['About us', 'Visit', 'Opening times']);
});

it('counts a picture pasted into text as in use, and lists where', function (): void {
    $page = Page::factory()->for($this->site)->withTranslations()->createOne(['name' => 'Story']);
    $page->translations()->firstOrFail()->forceFill(['content' => '<p><img src="' . $this->picture->getUrl() . '"></p>'])->save();

    Livewire::test(ListMedia::class)
        ->filterTable('tracked_use', 'unused')->assertCanNotSeeTableRecords([$this->picture])
        ->filterTable('tracked_use', 'used')->assertCanSeeTableRecords([$this->picture]);

    Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])
        ->assertActionDisabled('delete-media')
        ->assertSee('Used on 1 page, so it cannot be deleted.')
        ->assertSee('Story');

    expect(DeleteMediaAction::run($this->picture)?->total())->toBe(1)
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('counts a picture a package records that it shows', function (): void {
    ContentGraphEdge::query()->create([
        'source_type' => 'a-switched-off-widget', 'source_id' => 7,
        'target_type' => $this->picture->getMorphClass(), 'target_id' => $this->picture->getKey(),
        'kind' => 'uses_media', 'strength' => 'strong', 'source_package' => 'vendor/widgets',
    ]);

    expect(MediaUse::isUsed($this->picture))->toBeTrue()
        ->and(DeleteMediaAction::run($this->picture))->not->toBeNull()
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('lists a term that holds the picture, which has no morph name', function (): void {
    $term = Term::factory()->createOne(['name' => 'Linen']);
    TermPropertyValue::factory()->create(['term_id' => $term->id, 'value_text' => null, 'media_id' => $this->picture->id]);

    expect(resolve(MediaUseFinder::class)->for($this->picture)->total())->toBe(1);
});

it('looks again at the moment of deleting, after the screen has said the picture was free', function (): void {
    expect(resolve(MediaUseFinder::class)->for($this->picture)->preventsDeletion())->toBeFalse();

    putOnPages($this->picture, $this->site, 'Added meanwhile');

    expect(DeleteMediaAction::run($this->picture)?->summary())->toBe('Used on 1 page')
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('only counts the places a person may not see, and never names them', function (): void {
    putOnPages($this->picture, $this->site, 'Ours');
    putOnPages($this->picture, Site::factory()->createOne(), 'Secret plans', 'Secret budget');

    $editor = User::factory()->createOne();
    $editor->assignedSiteIds = collect([(int) $this->site->getKey()]);

    foreach (['View:Media', 'ViewAny:Media', 'Update:Media', 'Delete:Media', 'View:Page', 'ViewAny:Page', 'Update:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $editor->givePermissionTo($permission);
    }

    test()->actingAs($editor);

    Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])
        ->assertSee('Used on 3 pages, so it cannot be deleted.')
        ->assertSee('2 more places that you cannot open use it.')
        ->assertSee('Ours')
        ->assertDontSee(['Secret plans', 'Secret budget']);
});

it('keeps the pictures in use when several are deleted, and says which and why', function (): void {
    putOnPages($this->picture, $this->site, 'About us', 'Visit');
    $free = Media::factory()->model($this->site)->createOne(['collection_name' => 'uploads', 'file_name' => 'free.jpg']);

    Livewire::test(ListMedia::class)
        ->callTableBulkAction('delete-unused-media', [$this->picture, $free]);

    $body = (string) FilamentNotificationSnapshots::pull()->first()?->getBody();

    expect($body)->toContain('Harbour: Used on 2 pages')
        ->and($free->refresh()->trashed())->toBeTrue()
        ->and($this->picture->refresh()->trashed())->toBeFalse();

    expect(RepairMediaHealthAction::run(Media::query()->whereKey($this->picture->getKey())->get(), test()->authenticatedUser(), MediaHealthRepairEnum::DeleteUnused)->repaired)->toBe(0);
});

it('does not remove for good a picture in the trash that something still uses', function (): void {
    putOnPages($this->picture, $this->site, 'About us');
    $this->picture->delete();

    Livewire::test(ListMedia::class)
        ->filterTable('trashed', false)
        ->assertTableActionDisabled('forceDelete', $this->picture);

    expect(Media::onlyTrashed()->find($this->picture->getKey()))->not->toBeNull();
});
