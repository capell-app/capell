<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageSubclass;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageThatCountsReads;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageWithPluginEditor;
use Capell\Admin\Tests\Support\KeptPageForms;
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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Resources\Events\RecordSaved;
use Filament\Support\Exceptions\Halt;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

    KeptPageForms::reopen(EditPageSubclass::class, $page)
        ->assertSet('data.name', 'Typed in a subclass');
    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->assertSeeHtml('capell-admin-page-scratch-draft-panel');
});

it('warns whoever restores older words of a record that records no versions when its text was saved since', function (): void {
    // Articles and events record none, so the draft would quietly replace a colleague's newer text.
    [$page, $translation] = draftImagePage();
    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->set('data.name', 'My draft')
        ->assertSet('pageVersionOpen', 0);

    KeptPageForms::reopen(EditPageSubclass::class, $page)->assertNotNotified(__('capell-admin::scratch_drafts.restored_older'));

    $this->travel(5)->minutes();
    DB::table($translation->getTable())->where('id', $translation->getKey())->update(['title' => 'Text a colleague saved', 'updated_at' => now(), 'updated_by' => User::factory()->createOne()->getKey()]);

    KeptPageForms::reopen(EditPageSubclass::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));
});

it('warns whoever restores words typed after someone else saved the record they were opened on', function (): void {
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

    Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()])->assertNotSet('data.name', 'Typed later');
    KeptPageForms::reopen(EditPageSubclass::class, $page)->assertNotified(__('capell-admin::scratch_drafts.restored_older'));

    expect($translation->refresh()->content)->toContain('Text a colleague saved');
});

it('prints the autosave timer once in the page editor itself', function (): void {
    [$page] = draftImagePage();

    expect(substr_count(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html(), 'data-page-editor-autosave'))->toBe(1);
});

it('says where the page stands beside its name, never among the buttons, so that Save keeps its place', function (): void {
    [$page] = draftImagePage();
    $html = str(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->html());
    $buttons = $html->after('fi-header-actions-ctn')->before('</header>')->toString();

    expect($html->after('fi-header-heading')->before('fi-header-actions-ctn')->toString())->toContain('data-page-editor-autosave')
        ->and($buttons)->toContain('Save')
        ->not->toContain('data-page-editor-autosave');
});

it('says nothing about words that are kept while somebody types, and never calls them a draft', function (): void {
    [$page] = draftImagePage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Typed now')
        ->call('autosave')
        ->assertDontSee('You have changes that are not live');

    KeptPageForms::reopen(EditPage::class, $page)
        ->assertSet('data.name', 'Typed now')
        ->assertDontSee('You have changes that are not live');
});

it('keeps an image added to the text through the draft, publishes it at a permanent address and leaves no copy behind', function (): void {
    [$page, $translation] = draftImagePage();
    $path = contentPath($translation);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $key = addImageToText($editor, $path);
    $editor->call('autosave');

    // The open form still holds the upload, so the cursor does not move while someone types.
    expect(imagesInDocument(data_get($editor->instance(), $path))[0]['id'])->toBe($key);

    $reopened = KeptPageForms::reopen(EditPage::class, $page);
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
    expect(EditorScratchDraft::query()->count())->toBe(0);

    $editor->set($path, [...$attributes, 'alt' => 'A blue door']);
    expect(EditorScratchDraft::query()->count())->toBe(1);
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
        expect(EditorScratchDraft::query()->count())->toBe(0, $block);
    }

    $editor->set($path . '.content.0.content.0.content.0.content.0.content.0.text', 'Roll');
    expect(EditorScratchDraft::query()->count())->toBe(1);
});

it('starts no draft when the text editor sends an empty cell back without its empty list of words', function (): void {
    [$page, $translation] = draftImagePage();
    $translation->update(['content' => '<table><tbody><tr><td></td><td>Bun</td></tr></tbody></table>']);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $paragraph = contentPath($translation) . '.content.0.content.0.content.0.content.0';
    expect(data_get($editor->instance(), $paragraph . '.content'))->toBe([]);

    // What the browser sends for a key its own copy of the text no longer has.
    $editor->set($paragraph . '.content', '__rm__');
    expect(EditorScratchDraft::query()->count())->toBe(0);

    $editor->set($paragraph . '.content', [['type' => 'text', 'text' => 'Roll']]);
    expect(EditorScratchDraft::query()->count())->toBe(1);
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

    expect(data_get(KeptPageForms::sole(), 'name'))->toBe('Typed name');
});

it('keeps an image inside a content block through the draft', function (): void {
    [$page, $translation] = draftImagePage(ContentStructure::Blocks);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $block = array_key_first(data_get($editor->instance(), contentPath($translation)));
    addImageToText($editor, sprintf('%s.%s.data.content', contentPath($translation), $block));
    $editor->call('autosave');

    KeptPageForms::reopen(EditPage::class, $page)->call('saveAndPublish')->assertHasNoErrors();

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

    EditorScratchDraft::query()->delete();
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

    KeptPageForms::reopen(EditPage::class, $page)
        ->call('saveAndPublish')
        ->assertHasErrors([$path])
        ->assertSee('This image was not kept: A red door. Add it again or delete it, then save.');

    expect($translation->refresh()->content)->toBe('<p>Published text</p>');
});

it('publishes a picture that a colleague added to the shared draft', function (): void {
    [$page, $translation] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addImageToText($editor, contentPath($translation));
    $editor->callAction('saveDraft');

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

    $payload = KeptPageForms::sole();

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
        ->and(EditorScratchDraft::query()->count())->toBe(1);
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

/**
 * Sends the calls in one request, as the browser does when they come right after each other.
 *
 * @param  array<int, string>  $methods
 */
function callTogether(Testable $editor, array $methods): Testable
{
    return $editor->update(calls: array_values(array_map(static fn (string $method): array => ['method' => $method, 'params' => [], 'path' => ''], $methods)));
}

it('keeps nothing beside a page that was just saved, whichever of the save and the autosave runs first', function (string $save, array $order, bool $isLive): void {
    /** @var list<string> $order */
    [$page] = draftImagePage();

    if (! $isLive) {
        $page->update(['visible_from' => now()->addCentury()]);
    }

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Typed and saved');
    expect(EditorScratchDraft::query()->count())->toBe(1);

    callTogether($editor, array_map(static fn (string $call): string => $call === 'save' ? $save : $call, $order))->assertHasNoErrors();

    expect(EditorScratchDraft::query()->count())->toBe(0);

    // What is typed after the save is newer, so it is kept.
    $editor->set('data.name', 'Typed after the save')->call('autosave');
    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Typed after the save');
})->with([
    'saved as a draft' => 'saveFormOnly',
    'published' => 'saveAndPublish',
])->with([
    'autosave behind the save' => [['save', 'autosave']],
    'autosave before the save' => [['autosave', 'save']],
])->with(['live' => true, 'not live' => false]);

it('keeps nothing beside the draft of a live page that was just saved', function (): void {
    [$page] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Typed and saved');

    $editor->update(calls: [
        ['method' => 'mountAction', 'params' => ['saveDraft'], 'path' => ''],
        ['method' => 'autosave', 'params' => [], 'path' => ''],
    ]);

    expect(PageDraft::of($page)?->part('form')['name'] ?? null)->toBe('Typed and saved')
        ->and(EditorScratchDraft::query()->count())->toBe(0);
});

it('lets go of what was kept once it is typed back to what is stored', function (): void {
    [$page] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $editor->call('autosave');

    expect(EditorScratchDraft::query()->count())->toBe(0);

    $editor->set('data.name', 'Typed')->call('autosave');
    expect(EditorScratchDraft::query()->count())->toBe(1);

    $editor->set('data.name', $page->name)->call('autosave');
    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('keeps blocks that only changed places', function (): void {
    [$page, $translation] = draftImagePage(ContentStructure::Blocks);
    $translation->update(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
        ['type' => 'content', 'data' => ['content' => '<p>Second</p>']],
    ]]);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $blocks = data_get($editor->instance(), contentPath($translation));
    expect($blocks)->toHaveCount(2);

    $editor->set(contentPath($translation), array_reverse($blocks, preserve_keys: true))->call('autosave');

    expect(array_keys(data_get(KeptPageForms::sole(), Str::after(contentPath($translation), 'data.'))))->toBe(array_reverse(array_keys($blocks)));
});

it('keeps pictures that only changed places', function (): void {
    [$page] = draftImagePage();
    $pictures = ['f3c1a010-4f0e-4a53-9d0f-0b6f6a523f1f' => 'a.jpg', '0b6f6a52-4f0e-4a53-9d0f-3f1f5f3c1a01' => 'b.jpg'];
    $turned = array_reverse($pictures, preserve_keys: true);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.gallery', $pictures)
        ->assertSet('isFormKept', true)
        ->set('data.gallery', $turned)
        ->assertSet('isFormKept', false)
        ->call('autosave')
        ->assertSet('isFormKept', true);

    expect(array_keys(KeptPageForms::sole()['gallery']))->toBe(array_keys($turned));
});

it('keeps the form of a page that was saved elsewhere since, also when it was typed back', function (): void {
    [$page] = draftImagePage();
    $name = $page->name;
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Typed');

    $this->travel(5)->minutes();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Saved in another tab')->call('saveAndPublish')->assertHasNoErrors();

    $editor->set('data.name', $name)->call('autosave');

    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe($name);
});

it('asks before leaving only when something is unsaved, not when a text editor filled in empty settings', function (): void {
    [$page, $translation] = draftImagePage();
    $attributes = contentPath($translation) . '.content.0.attrs';
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    // As the browser compares it, in Filament's own script.
    $asks = static fn (): bool => md5(str_replace('\\', '', (string) json_encode($editor->instance()->data, JSON_UNESCAPED_UNICODE))) !== $editor->instance()->savedDataHash;
    $fillIn = static fn (string $setting): Testable => $editor->set($attributes, [...data_get($editor->instance(), $attributes, []), $setting => null]);

    $editor->set('data.name', 'Saved')->call('saveAndPublish')->assertHasNoErrors();
    $fillIn('bareIn');
    expect(data_get($editor->instance(), $attributes))->toHaveKey('bareIn')
        ->and($asks())->toBeFalse();

    $editor->set('data.name', 'Not saved');
    $fillIn('stored');
    expect($asks())->toBeTrue();
});

it('keeps the form when the save in front of the autosave was undone', function (string $save): void {
    [$page] = draftImagePage();
    $name = $page->name;
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Typed and not saved');
    Event::listen(RecordSaved::class, static fn () => throw (new Halt)->rollBackDatabaseTransaction());

    callTogether($editor, [$save, 'autosave']);
    $editor->call('autosave');

    expect($page->refresh()->name)->toBe($name)
        ->and(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Typed and not saved');
})->with(['saveFormOnly', 'saveAndPublish']);

it('says that a block changed by a button is not kept yet, and keeps it', function (string $button): void {
    [$page, $translation] = draftImagePage(ContentStructure::Blocks);
    $translation->update(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
        ['type' => 'content', 'data' => ['content' => '<p>Second</p>']],
    ]]);
    $path = contentPath($translation);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('isFormKept', true)
        ->set('data.name', 'Typed')
        ->call('autosave')
        ->assertSet('isFormKept', true);
    [$first, $second] = array_keys(data_get($editor->instance(), $path));

    $editor->callAction(TestAction::make($button)->schemaComponent(Str::after($path, 'data.'))->arguments($button === 'add' ? ['block' => 'content'] : ['item' => $first]))
        ->assertHasNoErrors();
    $blocks = array_keys(data_get($editor->instance(), $path));
    expect($blocks)->not->toBe([$first, $second]);
    $editor->assertSet('isFormKept', false);

    $editor->call('autosave')->assertSet('isFormKept', true);
    expect(array_keys(data_get(KeptPageForms::sole(), Str::after($path, 'data.'))))->toBe($blocks);
})->with(['delete', 'moveDown', 'add']);

it('says what is kept after a save that was undone, and after one that was not', function (): void {
    [$page] = draftImagePage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Kept');
    $isUndone = true;
    Event::listen(RecordSaved::class, static function () use (&$isUndone): void {
        throw_if($isUndone, (new Halt)->rollBackDatabaseTransaction());
    });

    // The words are still kept, so nothing has to be kept again, and what is typed next is.
    $editor->call('saveFormOnly')->assertSet('isFormKept', true);
    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Kept');
    $editor->set('data.name', 'Typed next')->assertSet('isFormKept', true);
    expect(EditorScratchDraft::query()->sole()->payload['name'])->toBe('Typed next');

    $isUndone = false;
    $editor->call('saveFormOnly')->assertHasNoErrors()->assertSet('isFormKept', true);
    expect(EditorScratchDraft::query()->count())->toBe(0);
});

it('reads the whole form once for a request, however many settings a text editor fills in', function (): void {
    [$page, $translation] = draftImagePage();
    $attributes = contentPath($translation) . '.content.0.attrs.';
    $editor = Livewire::test(EditPageThatCountsReads::class, ['record' => $page->getRouteKey()]);

    EditPageThatCountsReads::$reads = 0;
    $editor->update(updates: array_fill_keys(array_map(static fn (int $number): string => $attributes . 'setting' . $number, range(1, 40)), null));

    expect(EditPageThatCountsReads::$reads)->toBe(1);
});

it('says that a page nobody touched is kept, also once the browser has sent its numbers back', function (): void {
    [$page] = draftImagePage();
    $page->update(['order' => 3]);
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('isFormKept', true);

    $editor->call('$refresh')->assertSet('isFormKept', true)
        ->call('autosave');
    expect(EditorScratchDraft::query()->count())->toBe(0);
});
