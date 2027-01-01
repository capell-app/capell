<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Table\ReplicatePageAction as RowReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('media');
    $this->actingAsAdmin();
    $this->english = Language::factory()->english()->createOne(['default' => true]);
    $this->german = Language::factory()->createOne(['name' => 'German', 'code' => 'de', 'default' => false]);
    $this->site = Site::factory()->language($this->english)->withTranslations([$this->english, $this->german])->createOne();
});

/** @param  array<string, mixed>  $attributes */
function pageWithWords(string $content, array $attributes = []): Page
{
    $page = Page::factory()->createOne(['site_id' => test()->site->id, 'name' => 'Prices', ...$attributes]);

    foreach ([test()->english, test()->german] as $language) {
        $page->translations()->create(['language_id' => $language->id, 'title' => 'Prices', 'content' => $content, 'meta' => ['slug' => 'prices']]);
    }

    return $page->refresh();
}

function copyFromList(Page $page): Page
{
    Livewire::test(ListPages::class)
        ->callAction(TestAction::make(RowReplicatePageAction::class)->table($page))
        ->assertHasNoActionErrors();

    return Page::query()->whereKeyNot($page->id)->latest('id')->firstOrFail();
}

/** @return array<string, string> the file and the words of every picture of the page, by its place */
function pictures(Page $page): array
{
    $page = Page::query()->findOrFail($page->id);
    $found = [];

    foreach (['image', 'social_image'] as $place) {
        $picture = $page->getFirstMedia($place);

        if ($picture instanceof Media) {
            $found[$place] = $picture->getPath();

            foreach ($picture->translations()->orderBy('language_id')->get() as $words) {
                $found[$place . ' ' . $words->language_id] = (string) $words->title;
            }
        }
    }

    return $found;
}

function pageWithPictures(): Page
{
    $page = pageWithWords('<p>Every day.</p>');

    foreach (['image', 'social_image'] as $place) {
        $added = $page->addMedia(UploadedFile::fake()->image($place . '.jpg', 60, 40))->toMediaCollection($place, 'public');
        $picture = Media::query()->whereKey($added->getKey())->firstOrFail();

        foreach ([test()->english, test()->german] as $language) {
            $picture->translations()->create(['language_id' => $language->id, 'title' => $place . ' ' . $language->code]);
        }
    }

    return $page;
}

it('gives the copy the pictures of the page as its own, with their words in every language', function (): void {
    $page = pageWithPictures();
    $before = pictures($page);

    $copy = copyFromList($page);
    $after = pictures($copy);

    expect(array_keys($after))->toBe(array_keys($before))
        ->and(Arr::except($after, ['image', 'social_image']))->toBe(Arr::except($before, ['image', 'social_image']))
        ->and($after['image'])->not->toBe($before['image'])
        ->and($after['social_image'])->not->toBe($before['social_image'])
        ->and(file_exists($after['image']))->toBeTrue()
        ->and(file_exists($after['social_image']))->toBeTrue()
        ->and(pictures($page))->toBe($before);
});

it('leaves the pictures of one page whole when the other is deleted or gets a new picture', function (string $changed, string $change): void {
    $page = pageWithPictures();
    $copy = copyFromList($page);
    [$one, $other] = $changed === 'the copy' ? [$copy, $page] : [$page, $copy];
    $kept = pictures($other);

    if ($change === 'deleted') {
        $one->forceDelete();
    } else {
        $one->addMedia(UploadedFile::fake()->image('new.jpg', 30, 30))->toMediaCollection('image', 'public');
    }

    expect(pictures($other))->toBe($kept)
        ->and(file_exists($kept['image']))->toBeTrue()
        ->and(file_exists($kept['social_image']))->toBeTrue();
})->with(['the copy', 'the original'])->with(['deleted', 'given a new picture']);

it('copies a page whose picture has lost its file', function (): void {
    $page = pageWithPictures();
    unlink($page->getFirstMedia('image')?->getPath() ?? '');

    $copy = copyFromList($page);

    expect(array_keys(pictures($copy)))->toContain('social_image')->not->toContain('image');
});

it('gives the copy the photos in the blocks of every language as its own', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['meta' => ['content_structure' => ContentStructure::Blocks]]);
    $page = pageWithWords(
        (string) json_encode([['type' => 'content', 'data' => ['content' => '<p>a</p>']]]),
        ['blueprint_id' => $blueprint->id, 'visible_from' => now()->subDay()],
    );
    $editor = Livewire::test(EditPage::class, ['record' => $page->id]);

    foreach (array_keys((array) $editor->get('data.translations')) as $key) {
        $block = array_key_first((array) $editor->get(sprintf('data.translations.%s.content', $key)));
        $editor->set(sprintf('data.translations.%s.content.%s.data.media.%s', $key, $block, Str::uuid()), UploadedFile::fake()->image('in-block.jpg', 40, 30));
    }

    $editor->call('saveAndPublish')->assertHasNoErrors();
    $files = fn (Page $of): array => $of->translations()->orderBy('language_id')->get()
        ->mapWithKeys(fn (Translation $translation): array => [$translation->language_id => $translation->getFirstMedia('media')?->getPath()])
        ->all();
    $before = $files($page);

    $copy = copyFromList($page);
    $after = $files($copy);

    expect(array_filter($before))->toHaveCount(2)
        ->and(array_keys($after))->toBe(array_keys($before))
        ->and(array_filter($after))->toHaveCount(2)
        ->and(array_intersect($after, $before))->toBe([]);

    $copy->forceDelete();

    expect($files($page))->toBe($before)
        ->and(array_filter($before, fn (?string $file): bool => is_string($file) && file_exists($file)))->toHaveCount(2);
});

/** Puts a new picture into one block of one language, as a person does: the old one out, the new one in. */
function chooseBlockPicture(Testable $editor, string $translation, int $block, string $name): void
{
    $key = array_keys((array) $editor->get(sprintf('data.translations.%s.content', $translation)))[$block];
    $path = sprintf('data.translations.%s.content.%s.data.media', $translation, $key);

    $editor->set($path, [])->set($path . '.' . Str::uuid(), UploadedFile::fake()->image($name . '.jpg', 40, 30));
}

/** @return list<string> the picture every block of every language shows in the editor, by name */
function blockPictures(Page $page): array
{
    $editor = Livewire::test(EditPage::class, ['record' => $page->id]);
    $names = Media::query()->pluck('name', 'uuid');
    $shown = [];

    foreach ((array) $editor->get('data.translations') as $translation) {
        foreach ($translation['content'] as $block) {
            $shown[] = (string) ($names[array_values($block['data']['media'] ?? [])[0] ?? ''] ?? '');
        }
    }

    sort($shown);

    return $shown;
}

/** @return array<string, string> every block picture file of the page and what is in it */
function blockFiles(Page $page): array
{
    return $page->translations()->get()
        ->flatMap(fn (Translation $translation): array => $translation->getMedia('media')->all())
        ->mapWithKeys(fn (SpatieMedia $picture): array => [$picture->getPath() => md5_file($picture->getPath()) ?: ''])
        ->all();
}

it('copies every block with its own picture, and a new one on one page leaves the other whole', function (string $changed): void {
    $blueprint = Blueprint::factory()->page()->createOne(['meta' => ['content_structure' => ContentStructure::Blocks]]);
    $page = pageWithWords(
        (string) json_encode([
            ['type' => 'content', 'data' => ['content' => '<p>a</p>']],
            ['type' => 'content', 'data' => ['content' => '<p>b</p>']],
        ]),
        ['blueprint_id' => $blueprint->id, 'visible_from' => now()->subDay()],
    );
    $editor = Livewire::test(EditPage::class, ['record' => $page->id]);

    foreach (array_keys((array) $editor->get('data.translations')) as $number => $translation) {
        foreach ([0, 1] as $block) {
            chooseBlockPicture($editor, $translation, $block, sprintf('picture-%d-%d', $number, $block));
        }
    }

    $editor->call('saveAndPublish')->assertHasNoErrors();
    $four = ['picture-0-0', 'picture-0-1', 'picture-1-0', 'picture-1-1'];

    $copy = copyFromList($page);

    expect(blockPictures($page))->toBe($four)
        ->and(blockPictures($copy))->toBe($four)
        ->and(array_intersect_key(blockFiles($copy), blockFiles($page)))->toBe([]);

    [$one, $other] = $changed === 'the copy' ? [$copy, $page] : [$page, $copy];
    $kept = blockFiles($other);

    $editor = Livewire::test(EditPage::class, ['record' => $one->id]);
    chooseBlockPicture($editor, array_keys((array) $editor->get('data.translations'))[0], 0, 'replaced');
    $editor->call('saveAndPublish')->assertHasNoErrors();

    $now = blockPictures($one);

    expect($now)->toContain('replaced')
        ->and(array_intersect($now, $four))->toHaveCount(3)
        ->and(blockPictures($other))->toBe($four)
        ->and(blockFiles($other))->toBe($kept);
})->with(['the copy', 'the original']);
