<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageSubclass;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageWithPluginEditor;
use Capell\Core\Actions\EditorScratchDrafts\PruneEditorScratchDraftsAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentLock;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftImages;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    test()->actingAsAdmin();
    Filament::getDefaultPanel()->unsavedChangesAlerts();
    Filament::bootCurrentPanel();
});

/** @return array{Page, Translation} */
function draftImagePage(ContentStructure $structure = ContentStructure::Html): array
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure($structure)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['visible_from' => now()->subDay()]);
    $content = $structure === ContentStructure::Html
        ? '<p>Published text</p>'
        : [['type' => 'content', 'data' => ['content' => '<p>Published text</p>']]];
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => $content])->create();

    return [$page, $translation];
}

/** Adds an image to the text as the editor's own upload does, and returns its key. */
function addImageToText(Testable $editor, string $path, string $alt = 'A red door'): string
{
    $key = (string) Str::uuid();
    $editor->set(sprintf('componentFileAttachments.%s.%s', $path, $key), UploadedFile::fake()->image('door.jpg', 20, 20));

    $document = data_get($editor->instance(), $path);
    $document['content'][] = ['type' => 'image', 'attrs' => [
        'id' => $key,
        'src' => 'https://example.test/livewire/preview-file/door.jpg?expires=1',
        'alt' => $alt,
    ]];
    $editor->set($path, $document);

    return $key;
}

/** @return list<array{id: string, src: string}> */
function imagesInText(mixed $content): array
{
    preg_match_all('/<img\b[^>]*>/', is_string($content) ? $content : (string) json_encode($content, JSON_UNESCAPED_SLASHES), $tags);

    return array_map(static fn (string $tag): array => [
        'id' => preg_match('/data-id=\\\\?"([^"\\\\]*)/', $tag, $id) === 1 ? $id[1] : '',
        'src' => preg_match('/ src=\\\\?"([^"\\\\]*)/', $tag, $src) === 1 ? $src[1] : '',
    ], $tags[0]);
}

/** @return list<array<string, mixed>> */
function imagesInDocument(mixed $state): array
{
    $images = [];
    $walk = static function (mixed $value) use (&$walk, &$images): void {
        if (! is_array($value)) {
            return;
        }

        if (($value['type'] ?? null) === 'image') {
            $images[] = $value['attrs'];
        }

        array_map($walk, $value);
    };
    $walk($state);

    return $images;
}

function contentPath(Translation $translation): string
{
    return sprintf('data.translations.record-%d.content', $translation->getKey());
}

it('autosaves, warns before leaving and reopens on the draft in an editor that extends the page editor', function (): void {
    [$page] = draftImagePage();

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])
        ->assertSeeHtml('data-page-editor-autosave')
        ->assertSeeHtml('setUpFilamentUnsavedDataChangesAlert')
        ->set('data.name', 'Typed in a subclass')
        ->call('autosave');

    expect($page->refresh()->name)->not->toBe('Typed in a subclass');

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Typed in a subclass')
        ->assertSeeHtml('capell-admin-page-scratch-draft-panel');
});

it('asks about an older draft of a record that records no versions when its text was saved since', function (): void {
    // Articles and events record none, so the draft would quietly replace a colleague's newer text.
    [$page, $translation] = draftImagePage();
    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->set('data.name', 'My draft')
        ->assertSet('pageVersionOpen', 0);

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', false);

    $this->travel(5)->minutes();
    DB::table($translation->getTable())->where('id', $translation->getKey())->update(['title' => 'Text a colleague saved', 'updated_at' => now(), 'updated_by' => User::factory()->createOne()->getKey()]);

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
});

it('asks about a draft typed after someone else saved the record it was opened on', function (): void {
    // The editor was left open, so what is typed is newer than the save but starts from the older text.
    [$page, $translation] = draftImagePage();
    $leftOpen = Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()]);

    $this->travel(5)->minutes();
    $me = auth()->user();
    assert($me instanceof User);
    test()->actingAs(User::factory()->createOne());
    $translation->update(['content' => '<p>Text a colleague saved</p>']);
    test()->actingAs($me);

    $this->travel(5)->minutes();
    $leftOpen->set('data.name', 'Typed later')->assertSet('pageVersionOpen', 0);

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', true)
        ->assertNotSet('data.name', 'Typed later');

    expect($translation->refresh()->content)->toContain('Text a colleague saved');
});

it('prints the autosave timer once in the page editor itself', function (): void {
    [$page] = draftImagePage();

    expect(substr_count(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html(), 'data-page-editor-autosave'))->toBe(1);
});

it('says that a draft was saved in the badge beside the name, never among the buttons, so that Publish keeps its place', function (): void {
    [$page] = draftImagePage();
    $html = str(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html());
    $buttons = $html->after('fi-header-actions-ctn')->before('</header>')->toString();

    expect($html->after('fi-header-heading')->before('fi-header-actions-ctn')->toString())->toContain('data-page-editor-autosave')
        ->and($buttons)->toContain(__('capell-admin::button.publish'), __('capell-admin::button.more'))
        ->not->toContain('data-page-editor-autosave');
});

it('shows the notice above the form for a draft that was there, not for the one somebody is typing', function (): void {
    [$page] = draftImagePage();
    $typing = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Typed now')
        ->call('autosave')
        ->assertDontSee(__('capell-admin::page_drafts.notice_title'));

    expect($typing->get('autosavedAt'))->not->toBeNull();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Typed now')
        ->assertSee(__('capell-admin::page_drafts.notice_title'))
        ->set('data.name', 'Typed after opening it')
        ->call('autosave')
        ->assertSee(__('capell-admin::page_drafts.notice_title'));
});

it('keeps an image added to the text through the draft, publishes it at a permanent address and leaves no copy behind', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $key = addImageToText($editor, $path);
    $editor->call('autosave');

    // The open form still holds the upload, so the cursor does not move while someone types.
    expect(imagesInDocument(data_get($editor->instance(), $path))[0]['id'])->toBe($key);

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $image = imagesInDocument(data_get($reopened->instance(), $path))[0];
    $copy = $image['id'];

    expect($copy)->toStartWith(EditorDraftImages::DIRECTORY . '/' . auth()->id() . '/')
        ->and($image['src'])->toBe(Storage::disk('public')->url($copy))
        ->and($image['alt'])->toBe('A red door');
    Storage::disk('public')->assertExists($copy);

    $reopened->call('saveAndPublish')->assertHasNoErrors();

    $published = imagesInText($translation->refresh()->content);

    expect($published)->toHaveCount(1)
        ->and($published[0]['id'])->not->toStartWith(EditorDraftImages::DIRECTORY)
        ->and($published[0]['src'])->toBe(Storage::disk('public')->url($published[0]['id']));
    Storage::disk('public')->assertExists($published[0]['id']);

    $this->travel(2)->days();
    PruneEditorScratchDraftsAction::run();

    Storage::disk('public')->assertMissing($copy);
    Storage::disk('public')->assertExists($published[0]['id']);
});

it('starts no draft when the text editor sends an image back unchanged, and does when its description changes', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<p>Text</p><img src="https://example.test/door.jpg" alt="A red door">']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $path = contentPath($translation) . '.content.1.content.0.attrs';
    $attributes = data_get($editor->instance(), $path);
    expect($attributes['alt'])->toBe('A red door');

    $editor->set($path, ['title' => null, 'width' => null, 'height' => null, ...array_reverse($attributes)]);
    expect(PageDraft::query()->count())->toBe(0);

    $editor->set($path, [...$attributes, 'alt' => 'A blue door']);
    expect(PageDraft::query()->count())->toBe(1);
});

it('starts no draft when the text editor sends an imported table and list back with their usual settings', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<table><tbody><tr><td>Bun</td></tr></tbody></table><ul><li>One</li></ul><ol><li>Two</li></ol>']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $path = contentPath($translation);
    $empty = ['stored' => null, 'bareIn' => null];

    foreach ([
        '.content.0.attrs' => $empty,
        '.content.0.content.0.content.0.attrs' => ['colspan' => 1, 'rowspan' => 1, 'colwidth' => null],
        '.content.0.content.0.content.0.content.0.attrs' => ['bareIn' => 'tableCell', 'stored' => null, 'textAlign' => 'start'],
        '.content.1.attrs' => $empty,
        '.content.1.content.0.attrs' => $empty,
        '.content.2.attrs' => ['start' => 1, 'type' => null, ...$empty],
    ] as $block => $settings) {
        $editor->set($path . $block, $settings);
        expect(PageDraft::query()->count())->toBe(0, $block);
    }

    $editor->set($path . '.content.0.content.0.content.0.content.0.content.0.text', 'Roll');
    expect(PageDraft::query()->count())->toBe(1);
});

it('starts no draft when the text editor sends an empty cell back without its empty list of words', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<table><tbody><tr><td></td><td>Bun</td></tr></tbody></table>']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $paragraph = contentPath($translation) . '.content.0.content.0.content.0.content.0';
    expect(data_get($editor->instance(), $paragraph . '.content'))->toBe([]);

    // What the browser sends for a key its own copy of the text no longer has.
    $editor->set($paragraph . '.content', '__rm__');
    expect(PageDraft::query()->count())->toBe(0);

    $editor->set($paragraph . '.content', [['type' => 'text', 'text' => 'Roll']]);
    expect(PageDraft::query()->count())->toBe(1);
});

it('keeps an edit that reaches the server together with an image sent back unchanged', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<p>Text</p><img src="https://example.test/door.jpg" alt="A red door">']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $path = contentPath($translation) . '.content.1.content.0.attrs';

    $editor->update(updates: [
        'data.name' => 'Typed name',
        $path => ['title' => null, ...data_get($editor->instance(), $path)],
    ]);

    expect(data_get(PageDraft::query()->sole()->part('form'), 'name'))->toBe('Typed name');
});

it('keeps an image inside a content block through the draft', function (): void {
    [$page, $translation] = draftImagePage(ContentStructure::Blocks);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $block = array_key_first(data_get($editor->instance(), contentPath($translation)));
    addImageToText($editor, sprintf('%s.%s.data.content', contentPath($translation), $block));
    $editor->call('autosave');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('saveAndPublish')->assertHasNoErrors();

    $published = imagesInText($translation->refresh()->content);

    expect($published)->toHaveCount(1)
        ->and($published[0]['id'])->not->toStartWith(EditorDraftImages::DIRECTORY);
    Storage::disk('public')->assertExists($published[0]['id']);
});

it('stores one copy of an image however many times the draft is saved', function (): void {
    [$page, $translation] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, contentPath($translation));

    $editor->call('autosave')->call('autosave')->set('data.name', 'Another change')->call('autosave');

    expect(Storage::disk('public')->allFiles(EditorDraftImages::DIRECTORY))->toHaveCount(1);
});

it('uses the draft copy when the browser puts back its own recovery', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, $path);
    $editor->call('autosave');
    $browserCopy = $editor->instance()->data;

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data', $browserCopy);

    expect(imagesInDocument(data_get($reopened->instance(), $path))[0]['id'])->toStartWith(EditorDraftImages::DIRECTORY);
});

it('deletes the copies of a discarded draft, and keeps those a draft still uses', function (): void {
    [$page, $translation] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, contentPath($translation));
    $editor->call('autosave');
    [$copy] = Storage::disk('public')->allFiles(EditorDraftImages::DIRECTORY);

    $this->travel(2)->days();
    PruneEditorScratchDraftsAction::run();
    Storage::disk('public')->assertExists($copy);

    PageDraft::query()->delete();
    PruneEditorScratchDraftsAction::run();
    Storage::disk('public')->assertMissing($copy);
});

it('refuses to publish an image it no longer has, and names it', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, $path);
    $editor->call('autosave');
    Storage::disk('public')->deleteDirectory(EditorDraftImages::DIRECTORY);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->call('saveAndPublish')
        ->assertHasErrors([$path])
        ->assertSee('This image was not kept: A red door. Add it again or delete it, then save.');

    expect($translation->refresh()->content)->toBe('<p>Published text</p>');
});

it('publishes a picture that a colleague added to the shared draft', function (): void {
    [$page, $translation] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, contentPath($translation));
    $editor->call('autosave');

    ContentLock::query()->delete();
    test()->actingAs(test()->createUserWithRole('super_admin', ['name' => 'Sam']));
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('saveAndPublish')->assertHasNoErrors();

    $published = imagesInText($translation->refresh()->content);
    expect($published)->toHaveCount(1)->and($published[0]['id'])->not->toStartWith(EditorDraftImages::DIRECTORY);
    Storage::disk('public')->assertExists($published[0]['id']);
});

it('never publishes a draft image another person added', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);
    $theirs = EditorDraftImages::DIRECTORY . '/someone-else/' . Str::random(40) . '.jpg';
    Storage::disk('public')->put($theirs, 'theirs');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $document = data_get($editor->instance(), $path);
    $document['content'][] = ['type' => 'image', 'attrs' => ['id' => $theirs, 'src' => null, 'alt' => 'Theirs']];

    $editor->set($path, $document)->call('saveAndPublish')->assertHasErrors([$path]);

    expect(imagesInText($translation->refresh()->content))->toBe([])
        ->and(Storage::disk('public')->allFiles(EditorDraftImages::DIRECTORY))->toBe([$theirs]);
});

it('takes no file from a recovery that names one outside the person’s own draft images', function (string $named): void {
    [$page] = draftImagePage();
    Storage::disk('public')->put('private/report.jpg', 'secret');
    $key = (string) Str::uuid();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: [
            'name' => 'Restored',
            '_capell_draft_images' => [$key => str_replace('{user}', (string) auth()->id(), $named)],
        ])
        ->assertSet('draftImages', []);
})->with(['private/report.jpg', EditorDraftImages::DIRECTORY . '/{user}/../../private/report.jpg']);

it('keeps no copy for an editor that could not publish it', function (): void {
    [$page] = draftImagePage();
    $editor = Livewire::test(EditPageWithPluginEditor::class, ['record' => $page->getRouteKey()]);
    $editor->set('data.meta.plugin_text', ['type' => 'doc', 'content' => [['type' => 'paragraph']]]);

    $key = addImageToText($editor, 'data.meta.plugin_text');

    $payload = PageDraft::query()->sole()->part('form');

    expect(imagesInDocument($payload)[0]['id'])->toBe($key)
        ->and($payload)->not->toHaveKey('_capell_draft_images')
        ->and(Storage::disk('public')->allFiles(EditorDraftImages::DIRECTORY))->toBe([]);
});

it('does not keep an upload its editor would refuse', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);
    $key = (string) Str::uuid();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set(sprintf('componentFileAttachments.%s.%s', $path, $key), UploadedFile::fake()->create('page.html', 4, 'text/html'));
    $document = data_get($editor->instance(), $path);
    $document['content'][] = ['type' => 'image', 'attrs' => ['id' => $key, 'src' => null, 'alt' => null]];

    $editor->set($path, $document)->call('autosave');

    expect(Storage::disk('public')->allFiles(EditorDraftImages::DIRECTORY))->toBe([])
        ->and(PageDraft::query()->count())->toBe(1);
});

it('saves text with a stored image whose file is missing, as it did before', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<p>Text</p><img src="https://example.test/gone.jpg" data-id="gone.jpg" alt="Gone">']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('saveAndPublish')->assertHasNoErrors();
});

it('keeps an image in the recovery of a page that is not created yet', function (): void {
    [$page] = draftImagePage();
    $editor = Livewire::test(CreatePage::class)->set('data.site_id', $page->site_id);
    $row = array_key_first(data_get($editor->instance(), 'data.translations', []));
    addImageToText($editor, sprintf('data.translations.%s.content', $row));

    $payload = EditorScratchDraft::query()->where('record_id', 0)->latest('id')->firstOrFail()->payload;

    expect(imagesInDocument($payload)[0]['id'])->toStartWith(EditorDraftImages::DIRECTORY);
});
