<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\BuildMediaUsageItemsAction;
use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Actions\Media\RepairMediaHealthAction;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Admin\Filament\Resources\Media\Actions\DeleteMediaTableAction;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Admin\Tests\Fixtures\TestVersion;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Support\Media\MediaUse;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

it('keeps a picture when the tables to read cannot even be listed', function (): void {
    $page = Page::factory()->for($this->site)->withTranslations()->createOne(['name' => 'Story']);
    $page->translations()->firstOrFail()->forceFill(['content' => '<img src="' . $this->picture->getUrl() . '">'])->save();
    $halfRemoved = new class extends Model
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        public static bool $breaks = false;

        public function __construct(array $attributes = [])
        {
            throw_if(self::$breaks, RuntimeException::class, 'This package is half removed.');
            parent::__construct($attributes);
        }
    };
    Relation::morphMap(['half-removed' => $halfRemoved::class]);
    $halfRemoved::$breaks = true;

    try {
        $use = DeleteMediaAction::run($this->picture);
    } finally {
        $halfRemoved::$breaks = false;
    }

    expect($use?->certain)->toBeFalse()
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('names the page a draft or an open form is for, once', function (): void {
    $page = Page::factory()->for($this->site)->withTranslations()->createOne(['name' => 'Story']);
    $text = '<img src="' . $this->picture->getUrl() . '">';
    $record = ['site_id' => $this->site->id, 'record_type' => $page->getMorphClass(), 'record_id' => $page->id, 'saved_at' => now()];
    $page->translations()->firstOrFail()->forceFill(['content' => $text])->save();
    PageDraft::query()->create([...$record, 'revision' => 'first', 'parts' => ['form' => ['content' => $text]]]);
    EditorScratchDraft::query()->create([...$record, 'user_id' => auth()->id(), 'locale' => 'en', 'context' => 'edit', 'payload' => ['content' => $text], 'content_hash' => 'x', 'expires_at' => now()->addDay()]);

    $use = resolve(MediaUseFinder::class)->for($this->picture);

    expect(array_column($use->places, 'title'))->toBe(['Story'])
        ->and($use->hidden)->toBe(0);
});

it('lists every page, also when they have the same name, and says which is in the trash', function (): void {
    [$attached] = putOnPages($this->picture, $this->site, 'First');
    [$pasted, $trashed] = Page::factory()->count(2)->for($this->site)->withTranslations()->sequence(['name' => 'Second'], ['name' => 'Third'])->create()->all();

    foreach ([$pasted, $trashed] as $page) {
        $page->translations()->firstOrFail()->forceFill(['content' => '<img src="' . $this->picture->getUrl() . '">'])->save();
    }

    DB::table($attached->getTable())->update(['name' => 'Contact']);
    $trashed->delete();

    $html = Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])
        ->assertSee('Contact (in the trash)')
        ->html();

    expect($html)->toContain('/pages/' . $attached->getKey() . '/edit', '/pages/' . $pasted->getKey() . '/edit');
});

it('reads the text once for the list, not at each click', function (): void {
    $reads = 0;
    Page::factory()->for($this->site)->withTranslations()->createOne();
    Livewire::test(ListMedia::class);
    app()->forgetScopedInstances();
    DB::listen(function (object $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'translations') && str_ends_with($query->sql, 'limit 50') ? 1 : 0;
    });

    Livewire::test(ListMedia::class);

    expect($reads)->toBe(0);
});

it('says Replace only where Replace is offered, and keeps the card short', function (): void {
    putOnPages($this->picture, $this->site, 'About us');

    Livewire::test(ListMedia::class)
        ->assertTableColumnStateSet('card_usage', 'Used on 1 page', $this->picture)
        ->assertTableActionVisible('why-not-deleted', $this->picture);

    $reader = User::factory()->createOne();
    $reader->assignedSiteIds = collect([(int) $this->site->getKey()]);

    foreach (['View:Media', 'ViewAny:Media', 'Delete:Media', 'View:Page', 'ViewAny:Page'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $reader->givePermissionTo($permission);
    }

    test()->actingAs($reader);

    expect(DeleteMediaTableAction::offersReplace($this->picture))->toBeFalse()
        ->and(resolve(MediaUseFinder::class)->fresh($this->picture)->reason(false))->not->toContain('Replace');
});

it('says before deleting that earlier versions are not checked', function (): void {
    Livewire::test(ListMedia::class)
        ->mountTableAction('delete-media', $this->picture)
        ->assertMountedActionModalSee('Earlier versions of pages are not checked');
});

it('leads a use in publishing history to the page it is a version of', function (): void {
    Schema::create('test_versions', function (Blueprint $table): void {
        $table->id();
        $table->morphs('revisionable');
    });
    Relation::morphMap(['test-version' => TestVersion::class]);
    $page = Page::factory()->for($this->site)->createOne(['name' => 'Story']);
    $version = TestVersion::query()->create(['revisionable_type' => $page->getMorphClass(), 'revisionable_id' => $page->getKey()]);
    ContentGraphEdge::query()->create([
        'source_type' => 'test-version', 'source_id' => $version->getKey(),
        'target_type' => $this->picture->getMorphClass(), 'target_id' => $this->picture->getKey(),
        'kind' => 'uses_media', 'strength' => 'strong', 'source_package' => 'vendor/history',
    ]);

    $use = resolve(MediaUseFinder::class)->fresh($this->picture);

    expect($use->places)->toHaveCount(1)
        ->and($use->places[0]->title)->toBe('Story (in its publishing history)')
        ->and($use->places[0]->url)->toContain('/pages/' . $page->getKey() . '/edit')
        ->and($use->reason(false))->toContain('publishing history')->not->toContain('take it off');
});
