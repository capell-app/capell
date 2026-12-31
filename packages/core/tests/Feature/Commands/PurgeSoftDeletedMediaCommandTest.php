<?php

declare(strict_types=1);

use Capell\Core\Contracts\Media\KeepsMediaInTrash;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Tests\Support\StandInPackageContent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

it('force-deletes media soft-deleted past the retention window', function (): void {
    $page = Page::factory()->create();
    $stale = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(40)]);
    $recent = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(5)]);
    $live = Media::factory()->model($page)->create();

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($stale->id)->exists())->toBeFalse()
        ->and(Media::withTrashed()->whereKey($recent->id)->exists())->toBeTrue()
        ->and(Media::query()->whereKey($live->id)->exists())->toBeTrue();
});

it('honours a custom --days window', function (): void {
    $sevenDaysOld = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(7)]);

    artisanCommand('capell:purge-soft-deleted-media', ['--days' => 3])->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($sevenDaysOld->id)->exists())->toBeFalse();
});

it('deletes nothing under --pretend', function (): void {
    $stale = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);

    artisanCommand('capell:purge-soft-deleted-media', ['--pretend' => true])
        ->expectsOutputToContain('Would purge')
        ->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($stale->id)->exists())->toBeTrue();
});

it('keeps a file that a package still needs', function (): void {
    // Bug caught: a version a person can still restore came back with an empty frame, because its picture had been purged.
    [$needed, $unused] = Media::factory()->count(2)->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);
    app()->instance('test.keeps-media', new readonly class($needed->id) implements KeepsMediaInTrash
    {
        public function __construct(private int $neededId) {}

        public function needsInTrash(Media $media): bool
        {
            return $media->id === $this->neededId;
        }
    });
    app()->tag(['test.keeps-media'], KeepsMediaInTrash::TAG);

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey([$needed->id, $unused->id])->pluck('id')->all())->toBe([$needed->id]);
});

it('keeps a file that a page property, the bin or stored text still needs', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $inBin = Page::factory()->create();
    $attributes = ['deleted_at' => now()->subDays(40), 'file_name' => 'harbour.jpg'];
    $inProperty = Media::factory()->model($page)->create($attributes);
    $ofPageInBin = Media::factory()->model($inBin)->create($attributes);
    $linked = Media::factory()->model($page)->create($attributes);
    $unused = Media::factory()->model($page)->create($attributes);
    PagePropertyValue::factory()->create([
        'site_id' => $page->site_id, 'page_id' => $page->id, 'property_definition_id' => PropertyDefinition::factory()->create()->id,
        'translation_id' => null, 'value_text' => null, 'media_id' => $inProperty->id,
    ]);
    $page->translations()->update(['content' => '<img src="' . $linked->getUrl() . '">']);
    $this->travel(-41)->days();
    $inBin->delete();
    $this->travelBack();

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey([$inProperty->id, $ofPageInBin->id, $linked->id, $unused->id])->pluck('id')->all())
        ->toBe([$inProperty->id, $ofPageInBin->id, $linked->id]);
});

it('brings back the photos of a page or layout that comes back, but not one removed before', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $layout = Layout::factory()->create();
    $removed = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(50)]);
    $photos = collect([$page, $page->translations()->firstOrFail(), $layout])
        ->map(fn (Page|Translation|Layout $owner): Media => Media::factory()->model($owner)->create());

    $this->travel(-45)->days();
    $page->delete();
    $layout->delete();
    $this->travel(5)->days();
    $photos->each(fn (Media $photo): ?bool => $photo->delete());
    $this->travelBack();

    $page->refresh()->restore();
    $layout->refresh()->restore();
    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::query()->whereKey($photos->pluck('id'))->count())->toBe(3)
        ->and(Media::withTrashed()->whereKey($removed->id)->exists())->toBeFalse();
});

it('keeps a file linked from a theme, and a file whose record belongs to a package that is gone', function (): void {
    $site = Page::factory()->create()->site;
    $attributes = ['deleted_at' => now()->subDays(40), 'collection_name' => 'uploads', 'file_name' => 'harbour.jpg'];
    [$linked, $ofUnknownRecord, $unused] = Media::factory()->model($site)->count(3)->create($attributes)->all();
    Theme::factory()->create(['meta_extra' => ['links' => [['url' => $linked->getUrl()]]]]);
    Media::withTrashed()->whereKey($ofUnknownRecord->id)->toBase()->update(['model_type' => 'removed_package_record']);

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey([$linked->id, $ofUnknownRecord->id, $unused->id])->pluck('id')->all())
        ->toBe([$linked->id, $ofUnknownRecord->id]);
});

it('keeps a file whose record is in a table that does not exist', function (): void {
    $morphMap = Relation::morphMap();
    $record = new class extends Model
    {
        use HasFactory;
        use SoftDeletes;

        protected $table = 'table_of_a_removed_package';
    };
    Relation::morphMap(['removed_package_record' => $record::class]);
    $media = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);
    Media::withTrashed()->whereKey($media->id)->toBase()->update(['model_type' => 'removed_package_record']);

    try {
        artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);
    } finally {
        Relation::morphMap($morphMap, merge: false);
    }

    expect(Media::withTrashed()->whereKey($media->id)->exists())->toBeTrue();
});

it('keeps every file and names the table when one cannot be read', function (): void {
    Exceptions::fake();
    $stale = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);
    config()->set('database.connections.stand_in', ['driver' => 'sqlite', 'database' => '/nowhere/at/all.sqlite', 'prefix' => '']);
    $morphMap = Relation::morphMap();
    Relation::morphMap(['noticeboard' => StandInPackageContent::class]);

    try {
        artisanCommand('capell:purge-soft-deleted-media')->expectsOutputToContain('noticeboards')->assertExitCode(0)->run();
    } finally {
        Relation::morphMap($morphMap, merge: false);
    }

    expect(Media::withTrashed()->whereKey($stale->id)->exists())->toBeTrue();
});

it('keeps a file somebody restored while the others were being purged', function (): void {
    [$first, $restored] = Media::factory()->count(2)->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);
    $first::deleting(static function (Media $media) use ($first, $restored): void {
        if ($media->is($first)) {
            DB::table($restored->getTable())->where('id', $restored->id)->update(['deleted_at' => null]);
        }
    });

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($first->id)->exists())->toBeFalse()
        ->and(Media::query()->whereKey($restored->id)->exists())->toBeTrue();
});
