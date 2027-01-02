<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\BuildMediaHealthIndexAction;
use Capell\Admin\Actions\Media\BuildMediaHealthStateAction;
use Capell\Admin\Actions\Media\RepairMediaHealthAction;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Site;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();

    Storage::fake('public');
    Storage::fake('local');
    config()->set('capell.media.model', Media::class);
    config()->set('media-library.media_model', Media::class);
});

it('builds combined alt rights duplicate and usage health state', function (): void {
    $owner = Page::factory()->createOne();
    $language = Language::factory()->english()->createOne();

    $missingMetadata = mediaHealthTestMedia($owner, $language, [
        'alt' => '',
        'credit' => '',
    ]);
    $usedMedia = mediaHealthTestMedia($owner, $language, [
        'alt' => 'A useful description',
        'credit' => 'Capell Studio',
    ]);

    AssetAttachment::query()->create([
        'related_type' => $owner->getMorphClass(),
        'related_id' => $owner->getKey(),
        'asset_type' => $usedMedia->getMorphClass(),
        'asset_id' => $usedMedia->getKey(),
        'order' => 1,
    ]);

    $duplicateA = mediaHealthTestMedia($owner, $language, [
        'alt' => 'Duplicate A',
        'credit' => 'Capell Studio',
    ], size: 11);
    $duplicateB = mediaHealthTestMedia($owner, $language, [
        'alt' => 'Duplicate B',
        'credit' => 'Capell Studio',
    ], size: 11);

    Storage::disk('public')->put($duplicateA->getPathRelativeToRoot(), 'same bytes');
    Storage::disk('public')->put($duplicateB->getPathRelativeToRoot(), 'same bytes');

    $missingState = BuildMediaHealthStateAction::run($missingMetadata);
    $usedState = BuildMediaHealthStateAction::run($usedMedia);
    $duplicateState = BuildMediaHealthStateAction::run($duplicateA);

    expect($missingState->issues())
        ->toContain('missing_alt', 'missing_rights')
        // The page the file was added to uses it.
        ->not->toContain('unused')
        ->and($missingState->usageCount)->toBe(1)
        ->and($usedState->issues())->toBe(['healthy'])
        ->and($usedState->usageCount)->toBe(1)
        ->and($duplicateState->issues())->toContain('duplicate')
        ->and(BuildMediaHealthIndexAction::run())
        ->toHaveKey($duplicateB->getKey(), 'duplicate');
});

it('does not read a file again for the duplicate check until the file changes', function (): void {
    $owner = Page::factory()->createOne();
    $language = Language::factory()->english()->createOne();
    $first = mediaHealthTestMedia($owner, $language, ['alt' => 'First'], size: 10);
    $second = mediaHealthTestMedia($owner, $language, ['alt' => 'Second'], size: 10);

    $fake = Storage::disk('public');
    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        /** @var list<string> */
        public array $read = [];

        public function readStream($path)
        {
            $this->read[] = $path;

            return parent::readStream($path);
        }
    };
    Storage::set('public', $disk);

    $write = static function (Media $media, string $bytes, int $changedAt) use ($disk): void {
        $disk->put($media->getPathRelativeToRoot(), $bytes);
        touch($disk->path($media->getPathRelativeToRoot()), $changedAt);
        clearstatcache();
    };
    $isDuplicate = static function () use ($disk, $first): bool {
        // Every request starts with an index of its own.
        app()->forgetScopedInstances();
        $disk->read = [];

        return in_array('duplicate', BuildMediaHealthStateAction::run($first)->issues(), true);
    };

    $write($first, 'same bytes', now()->subDays(2)->getTimestamp());
    $write($second, 'same bytes', now()->subDays(2)->getTimestamp());

    expect($isDuplicate())->toBeTrue()
        ->and($disk->read)->toHaveCount(2)
        ->and($isDuplicate())->toBeTrue()
        ->and($disk->read)->toBe([]);

    $write($second, 'other byte', now()->subDay()->getTimestamp());

    expect($isDuplicate())->toBeFalse()
        ->and($disk->read)->toBe([$second->getPathRelativeToRoot()]);

    // A file written this very moment can be written again within the same second.
    $write($second, 'same bytes', now()->getTimestamp());
    expect($isDuplicate())->toBeTrue();

    $write($second, 'third byte', now()->getTimestamp());
    expect($isDuplicate())->toBeFalse();
});

it('repairs only safe selected records and rechecks unused media before trashing', function (): void {
    $owner = Page::factory()->createOne();
    $language = Language::factory()->english()->createOne();
    $missingAlt = mediaHealthTestMedia($owner, $language, ['alt' => '', 'credit' => 'Credit']);
    $alreadyDescribed = mediaHealthTestMedia($owner, $language, ['alt' => 'Description', 'credit' => 'Credit']);
    $library = Site::factory()->createOne();
    $unused = Media::factory()->model($library)->createOne(['collection_name' => 'uploads']);
    $used = Media::factory()->model($library)->createOne(['collection_name' => 'uploads']);

    AssetAttachment::query()->create([
        'related_type' => $owner->getMorphClass(),
        'related_id' => $owner->getKey(),
        'asset_type' => $used->getMorphClass(),
        'asset_id' => $used->getKey(),
        'order' => 1,
    ]);

    $markResult = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$missingAlt, $alreadyDescribed]),
        actor: test()->authenticatedUser(),
        repair: MediaHealthRepairEnum::MarkDecorative,
    );

    $missingAlt->load('translations');
    $markedMeta = $missingAlt->translations->firstOrFail()->meta;

    expect($markResult->repaired)->toBe(1)
        ->and($markResult->skipped)->toContain(['id' => $alreadyDescribed->getKey(), 'reason' => 'not_missing_alt'])
        ->and($markedMeta)->toMatchArray(['decorative' => true])
        ->and($markedMeta)->not->toHaveKey('alt');

    $deleteResult = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$unused, $used]),
        actor: test()->authenticatedUser(),
        repair: MediaHealthRepairEnum::DeleteUnused,
    );

    expect($deleteResult->repaired)->toBe(1)
        ->and($deleteResult->skipped)->toContain(['id' => $used->getKey(), 'reason' => 'in_use'])
        ->and($unused->refresh()->trashed())->toBeTrue()
        ->and($used->refresh()->trashed())->toBeFalse();
});

it('does not trash an image attached directly to a page', function (): void {
    $page = Page::factory()->createOne();
    $media = Media::factory()->model($page)->createOne();

    $result = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$media]),
        actor: test()->authenticatedUser(),
        repair: MediaHealthRepairEnum::DeleteUnused,
    );

    expect($result->repaired)->toBe(0)
        ->and($result->skipped)->toContain(['id' => $media->getKey(), 'reason' => 'in_use'])
        ->and($media->refresh()->trashed())->toBeFalse();
});

it('never trashes a file that something still uses', function (Closure $use): void {
    $page = Page::factory()->withTranslations()->createOne();
    $media = Media::factory()->model($page->site)->createOne([
        'collection_name' => 'uploads', 'name' => 'Harbour', 'file_name' => 'harbour.jpg',
    ]);
    $use($media, $page);

    $result = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$media]),
        actor: test()->authenticatedUser(),
        repair: MediaHealthRepairEnum::DeleteUnused,
    );

    expect($result->repaired)->toBe(0)
        ->and($result->skipped)->toBe([['id' => $media->getKey(), 'reason' => 'in_use']])
        ->and($media->refresh()->trashed())->toBeFalse();
})->with([
    'a page property' => [function (Media $media, Page $page): void {
        PagePropertyValue::factory()->create([
            'site_id' => $page->site_id, 'page_id' => $page->id, 'property_definition_id' => PropertyDefinition::factory()->create()->id,
            'translation_id' => null, 'value_text' => null, 'media_id' => $media->id,
        ]);
    }],
    'a term property' => [fn (Media $media): TermPropertyValue => TermPropertyValue::factory()->create(['value_text' => null, 'media_id' => $media->id])],
    'a page in the bin' => [function (Media $media, Page $page): void {
        $media->forceFill(['model_type' => $page->getMorphClass(), 'model_id' => $page->id, 'collection_name' => 'image'])->save();
        $page->delete();
    }],
    'the words of a page in the bin' => [function (Media $media, Page $page): void {
        $translation = $page->translations()->firstOrFail();
        $media->forceFill(['model_type' => $translation->getMorphClass(), 'model_id' => $translation->id, 'collection_name' => 'image'])->save();
        $page->delete();
    }],
    'a layout in the bin' => [function (Media $media): void {
        $layout = Layout::factory()->createOne();
        $media->forceFill(['model_type' => $layout->getMorphClass(), 'model_id' => $layout->id, 'collection_name' => 'image'])->save();
        $layout->delete();
    }],
    'its address in a page' => [fn (Media $media, Page $page): int => $page->translations()->update(['content' => '<p><img src="' . $media->getUrl() . '" alt=""></p>'])],
    'a smaller copy of it in a page' => [fn (Media $media, Page $page): int => $page->translations()->update(['content' => sprintf('<img src="/storage/%d/conversions/harbour-thumb.webp?v=2">', $media->id)])],
    'its address in a setting of a theme' => [fn (Media $media): Theme => Theme::factory()->createOne(['meta_extra' => ['footer' => ['links' => [['url' => $media->getUrl()]]]]])],
    'its address in the blocks of a layout' => [fn (Media $media): Layout => Layout::factory()->createOne(['containers' => ['main' => ['widgets' => [['image' => $media->getUrl()]]]]])],
]);

it('leaves alone a file whose record cannot be loaded, and still moves the others', function (Closure $lose): void {
    $site = Site::factory()->createOne();
    [$unknown, $spare] = Media::factory()->model($site)->count(2)->create(['collection_name' => 'uploads'])->all();
    $morphMap = Relation::morphMap();
    $lose();
    Media::query()->whereKey($unknown->id)->toBase()->update(['model_type' => 'removed_package_record']);

    try {
        $result = RepairMediaHealthAction::run(new Collection([$unknown, $spare]), test()->authenticatedUser(), MediaHealthRepairEnum::DeleteUnused);
    } finally {
        Relation::morphMap($morphMap, merge: false);
    }

    expect($result->repaired)->toBe(1)
        ->and($result->skipped)->toHaveCount(1)
        ->and(Media::query()->whereKey($unknown->id)->exists())->toBeTrue()
        ->and($spare->refresh()->trashed())->toBeTrue();
})->with([
    'its package is no longer installed' => [fn (): null => null],
    'its table does not exist' => [function (): void {
        $record = new class extends Model
        {
            /** @use HasFactory<Factory<Model>> */
            use HasFactory;

            protected $table = 'table_of_a_removed_package';
        };
        Relation::morphMap(['removed_package_record' => $record::class]);
    }],
    'it is a kind of page whose table does not exist' => [function (): void {
        $record = new class extends Page
        {
            protected $table = 'table_of_a_removed_package';
        };
        CapellCore::registerPageVariation(new PageVariationData(name: 'removed_package_record', model: $record::class));
        Relation::morphMap(['removed_package_record' => $record::class]);
    }],
]);

it('is not fooled by another file with a similar address', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $media = Media::factory()->model($page->site)->createOne(['collection_name' => 'uploads', 'file_name' => 'harbour.jpg']);
    $page->translations()->update(['content' => sprintf(
        '<img src="/storage/9%d/harbour.jpg"><a href="/news/%d/opening-times">News</a>',
        $media->id,
        $media->id,
    )]);

    RepairMediaHealthAction::run(new Collection([$media]), test()->authenticatedUser(), MediaHealthRepairEnum::DeleteUnused);

    expect($media->refresh()->trashed())->toBeTrue();
});

it('reads stored text once however many files are moved', function (): void {
    $site = Site::factory()->createOne();
    Media::factory()->model($site)->count(12)->create(['collection_name' => 'uploads']);
    $queries = function (int $files): int {
        DB::flushQueryLog();
        MediaLinkedInText::keysAmong(Media::query()->limit($files)->get());

        return count(DB::getQueryLog());
    };
    $queries(1);
    DB::enableQueryLog();

    expect($queries(1))->toBeGreaterThan(1)->toBe($queries(12));
});

it('can trash an unreferenced shared site upload', function (): void {
    $site = Site::factory()->createOne();
    $media = Media::factory()->model($site)->createOne(['collection_name' => 'uploads']);

    $result = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$media]),
        actor: test()->authenticatedUser(),
        repair: MediaHealthRepairEnum::DeleteUnused,
    );

    expect($result->repaired)->toBe(1)
        ->and($media->refresh()->trashed())->toBeTrue();
});

it('rechecks per-record permissions for bulk health repairs', function (): void {
    $owner = Page::factory()->createOne();
    $language = Language::factory()->english()->createOne();
    $media = mediaHealthTestMedia($owner, $language, ['alt' => 'Unused', 'credit' => 'Credit']);
    $actor = test()->createUser();

    $result = RepairMediaHealthAction::run(
        selectedMedia: new Collection([$media]),
        actor: $actor,
        repair: MediaHealthRepairEnum::DeleteUnused,
    );

    expect($result->repaired)->toBe(0)
        ->and($result->skipped)->toContain(['id' => $media->getKey(), 'reason' => 'unauthorized'])
        ->and($media->refresh()->trashed())->toBeFalse();
});

/** @param array<string, mixed> $meta */
function mediaHealthTestMedia(
    Page $owner,
    Language $language,
    array $meta,
    int $size = 100,
): Media {
    $media = Media::factory()->model($owner)->createOne([
        'size' => $size,
    ]);

    Translation::query()->create([
        'language_id' => $language->getKey(),
        'translatable_type' => $media->getMorphClass(),
        'translatable_id' => $media->getKey(),
        'title' => $media->name,
        'meta' => $meta,
    ]);

    return $media->load(['translations.language']);
}
