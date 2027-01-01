<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    $this->actingAsAdmin();
});

/** The page's words, read afresh. */
function words(Page $page): Translation
{
    return $page->translations()->firstOrFail();
}

/** A page whose editor has been chosen for it before, as every page that was changed once has. */
function pageEditedAs(ContentStructure $structure, mixed $content): Page
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Html)->create();
    $page = Page::factory()->recycle($language)->type($type)->withTranslations()->create([
        'content_structure_override' => $structure,
        'visible_from' => now()->subDay(),
    ]);
    words($page)->forceFill(['content' => $content])->save();

    return $page->refresh();
}

it('saves in the same screen after the editor is changed to blocks', function (): void {
    $page = pageEditedAs(ContentStructure::Html, '<p>Typed words</p>');
    $path = sprintf('translations.record-%d.content', words($page)->getKey());

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callFormComponentAction($path, 'convertContentToBlocks')
        ->callAction('save')
        ->assertHasNoErrors();

    expect($page->fresh()?->content_structure)->toBe(ContentStructure::Blocks)
        ->and(json_encode(words($page)->content))->toContain('Typed words');
});

it('saves in the same screen after blocks are changed to HTML and back, with their words and pictures', function (): void {
    $page = pageEditedAs(ContentStructure::Blocks, json_encode([['type' => 'content', 'data' => ['content' => '<p>Typed words</p>']]]));
    $path = sprintf('data.translations.record-%d.content', words($page)->getKey());
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $block = array_key_first((array) $editor->get($path));
    $editor->set(sprintf('%s.%s.data.media.%s', $path, $block, Str::uuid()), UploadedFile::fake()->image('in-block.jpg', 40, 30))
        ->callAction('save')
        ->assertHasNoErrors();
    $picture = function () use ($page): Media {
        $found = words($page)->getFirstMedia('media');
        assert($found instanceof Media);

        return $found;
    };
    $file = $picture()->getPath();

    $editor->callAction('convertContentToHtml')
        ->callAction('save')
        ->assertHasNoErrors();

    expect($page->fresh()?->content_structure)->toBe(ContentStructure::Html)
        ->and(json_encode(words($page)->content))->toContain('Typed words')
        ->and($picture()->getPath())->toBe($file);

    // Going back on another day: the screen is opened again on the HTML page.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callFormComponentAction(sprintf('translations.record-%d.content', words($page)->getKey()), 'convertContentToBlocks')
        ->callAction('save')
        ->assertHasNoErrors();

    $shown = (array) Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->get($path);
    $first = array_values($shown)[0]['data'];

    expect($page->fresh()?->content_structure)->toBe(ContentStructure::Blocks)
        ->and(json_encode(words($page)->content))->toContain('Typed words')
        ->and(array_values($first['media'] ?? []))->toBe([$picture()->uuid])
        ->and(file_exists($file))->toBeTrue();
});
