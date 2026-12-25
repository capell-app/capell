<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\KeptWords;
use Capell\Admin\Tests\Feature\Filament\Resources\Page\Pages\Fixtures\EditPageSubclass;
use Capell\Admin\Tests\Support\KeptPageForms;
use Capell\Core\Actions\EditorScratchDrafts\PruneEditorScratchDraftsAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Events\PageSaved;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Translation;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftUploads;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('media');
    test()->actingAsAdmin();
});

function draftPhotoPage(): Page
{
    return Page::factory()->withTranslations()->createOne(['name' => 'Harbour tour', 'visible_from' => now()->subDay()]);
}

/** Adds a photo to a photo box as its own upload does, and returns the key the box gives it. */
function addPhoto(Testable $editor, string $name = 'door.jpg', string $box = 'data.image'): string
{
    $key = (string) Str::uuid();
    $editor->set($box . '.' . $key, UploadedFile::fake()->image($name, 40, 30));

    return $key;
}

function temporaryUploads(): Filesystem
{
    return FileUploadConfiguration::storage();
}

/** Livewire deletes a temporary upload after a day; a draft lives for a week. */
function loseTemporaryUploads(): void
{
    temporaryUploads()->deleteDirectory(FileUploadConfiguration::directory());
}

/** @return array<string, array{name: string, url: string}> what the photo box is told to show */
function shownPhotos(Testable $editor, string $box = 'image'): array
{
    $field = $editor->instance()->getSchema('form')?->getComponentByStatePath($box, withHidden: true);

    return array_filter($field?->getUploadedFiles() ?? []);
}

it('shows a photo from a draft again and puts it live with Publish', function (string $editorClass): void {
    $page = draftPhotoPage();
    $editor = Livewire::test($editorClass, ['record' => $page->getRouteKey()]);
    $key = addPhoto($editor);
    $editor->set('data.name', 'New name');

    expect($page->getMedia('image'))->toHaveCount(0);

    // Coming back the next day, when the upload itself has gone.
    loseTemporaryUploads();
    $reopened = Livewire::test($editorClass, ['record' => $page->getRouteKey()])->assertSet('data.name', 'New name');
    $photo = data_get($reopened->instance(), 'data.image.' . $key);

    expect($photo)->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($photo->exists())->toBeTrue()
        ->and($photo->getClientOriginalName())->toBe('door.jpg')
        ->and(shownPhotos($reopened)[$key])->toMatchArray(['name' => 'door.jpg', 'type' => 'image/jpeg'])
        ->and(shownPhotos($reopened)[$key]['url'])->toContain('preview-file');

    $reopened->call('saveAndPublish')->assertHasNoErrors();

    $photos = $page->refresh()->getMedia('image');

    expect($page->name)->toBe('New name')
        ->and($photos)->toHaveCount(1)
        ->and($photos->first()?->file_name)->toEndWith('.jpg')
        ->and(KeptPageForms::all()->count())->toBe(0);
})->with(['a page' => EditPage::class, 'an editor that extends the page editor' => EditPageSubclass::class]);

it('puts the draft photo live in place of the old one, and leaves the old one until then', function (): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($first, 'old.jpg');
    $first->call('saveAndPublish')->assertHasNoErrors();
    $old = $page->refresh()->getFirstMedia('image')?->uuid;

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    expect(array_values(data_get($editor->instance(), 'data.image')))->toBe([$old]);
    $editor->set('data.image', []);
    addPhoto($editor, 'new.jpg');

    expect($page->refresh()->getMedia('image')->pluck('uuid')->all())->toBe([$old]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->call('saveAndPublish')->assertHasNoErrors();

    $photos = $page->refresh()->getMedia('image');

    expect($photos)->toHaveCount(1)
        ->and($photos->pluck('uuid')->all())->not->toContain($old);
});

it('says which photo has gone, keeps everything else and leaves the live photo alone', function (): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($first, 'old.jpg');
    $first->call('saveAndPublish')->assertHasNoErrors();
    $old = $page->refresh()->getFirstMedia('image')?->uuid;

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.image', []);
    addPhoto($editor, 'harbour.jpg');
    $editor->set('data.name', 'Kept name');

    loseTemporaryUploads();
    temporaryUploads()->deleteDirectory(EditorDraftUploads::DIRECTORY);

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertNotified(trans_choice('capell-admin::scratch_drafts.uploads_lost', 1, ['files' => 'harbour.jpg']))
        ->assertSet('data.name', 'Kept name');

    expect(array_values(data_get($reopened->instance(), 'data.image')))->toBe([$old]);

    $reopened->call('saveAndPublish')->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('Kept name')
        ->and($page->getMedia('image')->pluck('uuid')->all())->toBe([$old]);
});

it('opens a draft that an earlier version kept without its photo', function (): void {
    $page = draftPhotoPage();
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'Kept name');
    $draft = PageDraft::query()->sole();
    $draft->update(['parts' => ['form' => [...(array) $draft->part('form'), 'image' => [(string) Str::uuid() => []]]]]);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Kept name')
        ->assertSet('data.image', [])
        ->assertNotified(trans_choice('capell-admin::scratch_drafts.uploads_lost', 1, ['files' => __('capell-admin::scratch_drafts.upload_without_name')]))
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect($page->refresh()->name)->toBe('Kept name');
});

it('publishes a photo from a form left open until its upload had gone, or says it cannot', function (bool $hasCopy): void {
    $page = draftPhotoPage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($editor);

    loseTemporaryUploads();

    if (! $hasCopy) {
        temporaryUploads()->deleteDirectory(EditorDraftUploads::DIRECTORY);
    }

    $editor->set('data.name', 'Typed later')->call('saveAndPublish');

    if ($hasCopy) {
        $editor->assertHasNoErrors();
    } else {
        $editor->assertNotified(trans_choice('capell-admin::scratch_drafts.uploads_lost', 1, ['files' => 'door.jpg']));
    }

    expect($page->refresh()->name)->toBe($hasCopy ? 'Typed later' : 'Harbour tour')
        ->and($page->getMedia('image'))->toHaveCount($hasCopy ? 1 : 0);
})->with(['a copy in the draft' => true, 'no copy anywhere' => false]);

it('uses the draft copy when the browser puts back its own recovery', function (): void {
    $page = draftPhotoPage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $key = addPhoto($editor);
    $browserCopy = $editor->instance()->data;
    $browserCopy['image'][$key] = $browserCopy['image'][$key]->serializeForLivewireResponse();
    loseTemporaryUploads();

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data', $browserCopy);

    expect(data_get($reopened->instance(), 'data.image.' . $key)->exists())->toBeTrue();

    $reopened->call('saveAndPublish')->assertHasNoErrors();

    expect($page->refresh()->getMedia('image'))->toHaveCount(1);
});

it('leaves the live photo alone when the photo to replace it has gone from a form left open', function (): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($first, 'old.jpg');
    $first->call('saveAndPublish')->assertHasNoErrors();
    $old = $page->refresh()->getFirstMedia('image')?->uuid;

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.image', []);
    addPhoto($editor, 'new.jpg');
    loseTemporaryUploads();
    temporaryUploads()->deleteDirectory(EditorDraftUploads::DIRECTORY);

    $editor->call('saveAndPublish')->assertSet('data.image', [$old => $old]);
    $editor->call('saveAndPublish')->assertHasNoErrors();

    expect($page->refresh()->getMedia('image')->pluck('uuid')->all())->toBe([$old]);
});

it('keeps the photos of a content block as the draft has them', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
        ['type' => 'content', 'data' => ['content' => '<p>Second</p>']],
    ]])->create();
    $content = sprintf('data.translations.record-%d.content', $translation->getKey());
    $photos = static fn (Testable $editor): array => array_column(array_values(data_get($editor->instance(), $content)), 'data');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $second = array_key_last(data_get($editor->instance(), $content));
    $keys = [
        addPhoto($editor, 'door.jpg', sprintf('%s.%s.data.media', $content, $second)),
        addPhoto($editor, 'boat.jpg', sprintf('%s.%s.data.media', $content, $second)),
    ];
    loseTemporaryUploads();

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $names = array_map(static fn (TemporaryUploadedFile $file): string => $file->getClientOriginalName(), $photos($reopened)[1]['media']);

    expect($names)->toBe([$keys[0] => 'door.jpg', $keys[1] => 'boat.jpg'])
        ->and($photos($reopened)[0]['media'])->toBe([]);

    // The next draft names a photo that has gone; the block's words and its other photo stay.
    $reopened->set('data.name', 'Typed on')->call('autosave');
    $draft = KeptPageForms::sole();
    [$gone] = array_keys($draft['_capell_draft_uploads']);
    temporaryUploads()->delete($draft['_capell_draft_uploads'][$gone]['path']);

    $last = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertNotified(trans_choice('capell-admin::scratch_drafts.uploads_lost', 1, ['files' => 'door.jpg']))
        ->assertSet('data.name', 'Typed on');

    expect(array_keys($photos($last)[1]['media']))->toBe([$keys[1]]);
});

it('takes a photo out of a draft again', function (): void {
    $page = draftPhotoPage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $key = addPhoto($editor);

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $reopened->call('callSchemaComponentMethod', 'form.image', 'deleteUploadedFile', ['fileKey' => $key])->call('autosave');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.image', [])
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect($page->refresh()->getMedia('image'))->toHaveCount(0);
});

it('keeps one copy of a photo however often the draft is saved, and deletes it once no draft uses it', function (): void {
    $page = draftPhotoPage();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($editor);
    $editor->call('autosave')->set('data.name', 'Another change')->call('autosave');
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'After a reload')->call('autosave');

    $copies = static fn (): array => temporaryUploads()->allFiles(EditorDraftUploads::DIRECTORY);

    expect($copies())->toHaveCount(1);

    $this->travel(2)->days();
    PruneEditorScratchDraftsAction::run();
    expect($copies())->toHaveCount(1);

    EditorScratchDraft::query()->delete();
    PageDraft::query()->delete();
    PruneEditorScratchDraftsAction::run();
    expect($copies())->toBe([]);
});

it('takes no file from a recovery that names one outside the person’s own draft files', function (string $named): void {
    $page = draftPhotoPage();
    temporaryUploads()->put('private/report.jpg', 'secret');
    temporaryUploads()->put(EditorDraftUploads::DIRECTORY . '/someone-else/' . str_repeat('a', 40), 'theirs');

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->dispatch('page-scratch-draft-restored', pageId: $page->getKey(), data: [
            'name' => 'Restored',
            'image' => [(string) Str::uuid() => 'report.bin'],
            '_capell_draft_uploads' => ['report.bin' => ['path' => str_replace('{user}', (string) auth()->id(), $named), 'name' => 'report.jpg']],
        ])
        ->assertSet('data.image', []);

    expect(temporaryUploads()->allFiles(FileUploadConfiguration::directory()))->toBe([])
        ->and($editor->instance()->draftUploads)->toBe([]);
})->with([
    'private/report.jpg',
    EditorDraftUploads::DIRECTORY . '/{user}/../../private/report.jpg',
    EditorDraftUploads::DIRECTORY . '/someone-else/' . str_repeat('a', 40),
]);

it('brings back a photo on a page that was never saved', function (): void {
    $site = draftPhotoPage()->site_id;
    $creating = Livewire::test(CreatePage::class)->set('data.site_id', $site)->set('data.name', 'New page');
    $key = addPhoto($creating);
    loseTemporaryUploads();

    $reopened = Livewire::test(CreatePage::class)->set('data.site_id', $site);
    $draft = $reopened->instance()->creationRecovery;
    $reopened->call('restoreCreationRecovery', $draft->id, $draft->revision, $draft->content_hash)
        ->assertSet('data.name', 'New page');

    expect(data_get($reopened->instance(), 'data.image.' . $key))->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and(data_get($reopened->instance(), 'data.image.' . $key)->exists())->toBeTrue();
});

it('does not list a kept photo among the words somebody typed', function (): void {
    $kept = [
        'image' => [(string) Str::uuid() => 'qwertyuiop.bin'],
        'name' => 'Words',
        '_capell_draft_uploads' => ['qwertyuiop.bin' => ['path' => 'x', 'name' => 'door.jpg']],
    ];

    expect(KeptWords::missingFrom($kept, []))->toBe([['label' => 'Name', 'text' => 'Words']]);
});

/** @return list<string|null> the names of the photos the page has now */
function livePhotos(Page $page): array
{
    return array_values($page->refresh()->getMedia('image')->pluck('name')->all());
}

function publishPhoto(Page $page, string $name): void
{
    $tab = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.image', []);
    addPhoto($tab, $name);
    $tab->call('saveAndPublish')->assertHasNoErrors();
}

it('never removes a photo that was published from another tab without a question', function (?string $before, bool $reload): void {
    $page = draftPhotoPage();

    if ($before !== null) {
        publishPhoto($page, $before);
    }

    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $second = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.image', []);
    addPhoto($second, 'second.jpg');
    $second->call('saveAndPublish')->assertHasNoErrors();
    expect(livePhotos($page))->toBe(['second']);

    $first->set('data.name', 'From the first tab');
    $tab = $reload
        ? Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true)
        : $first;
    $tab->call('saveAndPublish');

    expect(livePhotos($page))->toBe(['second'])
        ->and($page->name)->toBe('Harbour tour');

    // "Use the published version" shows that photo and keeps it.
    $answered = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction(['resolveStaleAutosave', 'useSavedPage']);
    expect(shownPhotos($answered))->toHaveCount(1);
    $answered->call('saveAndPublish')->assertHasNoErrors();
    expect(livePhotos($page))->toBe(['second']);
})->with([
    'added, reloaded' => [null, true],
    'added, not reloaded' => [null, false],
    'replaced, reloaded' => ['first.jpg', true],
    'replaced, not reloaded' => ['first.jpg', false],
]);

it('can be published after "Keep mine" when the photo in the draft was replaced from another tab', function (): void {
    $page = draftPhotoPage();
    publishPhoto($page, 'first.jpg');
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    publishPhoto($page, 'second.jpg');
    $first->set('data.name', 'From the first tab');

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    // That photo stays, so the question does not name it.
    expect((string) $reopened->instance()->resolveStaleAutosaveAction()->getModalDescription())->not->toContain('takes it off the page');
    $reopened
        ->callAction('resolveStaleAutosave')
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect(livePhotos($page))->toBe(['second'])
        ->and($page->name)->toBe('From the first tab');
});

it('can be saved again after a file name the page never had was refused', function (string $name): void {
    $page = draftPhotoPage();
    publishPhoto($page, 'first.jpg');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->set('data.name', 'Typed on')
        ->set('data.image', [(string) Str::uuid() => $name])
        ->call('save')
        ->assertHasErrors();
    expect(livePhotos($page))->toBe(['first']);

    // The draft keeps the words, and the box shows the page's own photo again.
    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('data.name', 'Typed on')
        ->call('save')
        ->assertHasNoErrors();

    expect(livePhotos($page))->toBe(['first'])
        ->and($page->refresh()->name)->toBe('Typed on');
})->with(['../../../.env', '/etc/passwd', 'private-elsewhere://other-owner/secret.png']);

it('names the photo and the language added elsewhere that "Keep mine" takes off the page', function (): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    $language = Language::factory()->createOne(['name' => 'Cornish']);
    Translation::factory()->language($language)->translatable($page)->create();
    publishPhoto($page, 'harbour.jpg');
    $first->set('data.name', 'From the first tab');

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
    expect((string) $reopened->instance()->resolveStaleAutosaveAction()->getModalDescription())
        ->toContain(__('capell-admin::scratch_drafts.stale_missing', ['items' => 'Cornish, harbour']));

    $reopened->callAction('resolveStaleAutosave')->call('saveAndPublish')->assertHasNoErrors();
    expect(livePhotos($page))->toBe([])
        ->and($page->translations()->where('language_id', $language->getKey())->exists())->toBeFalse();
});

it('names the photo that restoring changes set aside takes off the page, and no longer offers them once saved', function (bool $reloads): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    publishPhoto($page, 'harbour.jpg');
    $first->set('data.name', 'Refused words')->call('save');
    $second = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction([
        TestAction::make('resolveStaleAutosave'), TestAction::make('useSavedPage'),
    ]);
    $first->set('data.name', 'Refused words, typed on')->call('autosave');
    $second->set('data.name', 'Other words')->call('autosave');

    $kept = EditorScratchDraft::query()->where('context', 'like', 'page-editor:%')->sole();
    $second->call('restoreEditorScratchDraft', $page->id, $kept->payload, $kept->id, $kept->revision, $kept->content_hash)
        ->assertSet('data.name', 'Refused words, typed on')
        ->assertNotified(Notification::make('editor-scratch-draft-older')
            ->warning()
            ->title(__('capell-admin::scratch_drafts.restored_older'))
            ->body(__('capell-admin::scratch_drafts.restored_older_body') . ' ' . __('capell-admin::scratch_drafts.stale_missing', ['items' => 'harbour']))
            ->persistent());
    expect(EditorScratchDraft::query()->whereKey($kept->id)->exists())->toBeTrue();

    if ($reloads) {
        $second->call('autosave');
        $second = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('data.name', 'Refused words, typed on');
    }

    $second->call('save')->assertHasNoErrors();
    expect($page->refresh()->name)->toBe('Refused words, typed on')
        ->and(KeptPageForms::all()->count())->toBe(0);
})->with(['in one go' => false, 'after a reload' => true]);

it('names a photo added elsewhere to a content block', function (): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
    ]])->create();
    $content = sprintf('data.translations.record-%d.content', $translation->getKey());
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $second = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    addPhoto($second, 'door.jpg', sprintf('%s.%s.data.media', $content, array_key_first($second->get($content))));
    $second->call('save')->assertHasNoErrors();
    $first->set('data.name', 'From the first tab');

    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertSet('autosaveIsStale', true);
    expect((string) $reopened->instance()->resolveStaleAutosaveAction()->getModalDescription())->toContain(__('capell-admin::scratch_drafts.stale_missing', ['items' => 'door']));
});

it('keeps a photo removed when the draft or the same tab removed it', function (bool $savedInThisTab): void {
    $page = draftPhotoPage();
    $savedInThisTab || publishPhoto($page, 'first.jpg');
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

    if ($savedInThisTab) {
        addPhoto($editor, 'first.jpg');
        $editor->call('saveAndPublish')->assertHasNoErrors();
    }

    expect(livePhotos($page))->toBe(['first']);
    $editor->set('data.image', []);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.image', [])
        ->call('saveAndPublish')
        ->assertHasNoErrors();

    expect(livePhotos($page))->toBe([]);
})->with(['in a draft' => false, 'after saving it in the same tab' => true]);

it('notices another tab’s save of only a photo on a record without versions', function (): void {
    $page = draftPhotoPage();
    StoredEvent::query()->toBase()->delete();
    $first = Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()]);

    $this->travel(5)->minutes();
    $second = Livewire::test(EditPageSubclass::class, ['record' => $page->getRouteKey()]);
    addPhoto($second, 'second.jpg');
    Event::fake([PageSaved::class]);
    $second->call('save')->assertHasNoErrors();
    StoredEvent::query()->toBase()->delete();

    $first->call('save')->assertSet('newerOwnSaveAt', fn (?string $time): bool => $time !== null);
    expect(livePhotos($page))->toBe(['second']);
});

it('brings back a photo in a content block from the browser’s own recovery', function (bool $isAutosaved, bool $byThePage): void {
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure(ContentStructure::Blocks)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['visible_from' => now()->subDay()]);
    $translation = Translation::factory()->language($language)->translatable($page)->state(['content' => [
        ['type' => 'content', 'data' => ['content' => '<p>First</p>']],
    ]])->create();
    $content = sprintf('data.translations.record-%d.content', $translation->getKey());

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $block = array_key_first(data_get($editor->instance(), $content));
    $key = addPhoto($editor, 'door.jpg', sprintf('%s.%s.data.media', $content, $block));
    $browserCopy = $editor->instance()->data;
    array_walk_recursive($browserCopy, function (mixed &$value): void {
        $value = $value instanceof TemporaryUploadedFile ? $value->serializeForLivewireResponse() : $value;
    });
    $isAutosaved || EditorScratchDraft::query()->delete();

    // Each opening gives the blocks new keys, so Livewire does not know the upload the browser names.
    $reopened = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $byThePage ? $reopened->call('restoreBrowserCopy', $browserCopy) : $reopened->set('data', $browserCopy);
    $photo = static fn (Testable $tab): mixed => data_get(array_values(data_get($tab->instance(), $content)), '0.data.media.' . $key);

    expect($photo($reopened))->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($photo($reopened)->getClientOriginalName())->toBe('door.jpg')
        ->and($photo(Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])))->toBeInstanceOf(TemporaryUploadedFile::class);

    $reopened->call('saveAndPublish')->assertHasNoErrors();
    expect(Media::query()->where('name', 'door')->count())->toBe(1);
})->with(['before the autosave' => false, 'after the autosave' => true])->with([
    'put back by the page' => true,
    'sent by a script of an earlier version' => false,
]);

it('puts no browser copy into a page while it asks which version to use', function (): void {
    $page = draftPhotoPage();
    $first = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.name', 'From the first tab');
    $page->update(['name' => 'Saved in another tab']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertSet('autosaveIsStale', true)
        ->call('restoreBrowserCopy', ['name' => 'From the browser'] + $first->instance()->data)
        ->assertSet('data.name', 'Saved in another tab');

    expect(KeptPageForms::sole()['name'])->toBe('From the first tab');
});

it('leaves a page image kept as a plain file alone when its replacement has gone', function (): void {
    $page = draftPhotoPage();
    Storage::disk('public')->put('page-images/harbour.jpg', UploadedFile::fake()->image('harbour.jpg', 40, 30)->getContent());
    $page->update(['meta' => [...($page->meta ?? []), 'image_source' => ['type' => 'upload', 'path' => 'page-images/harbour.jpg']]]);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->set('data.meta.image_source.path', []);
    addPhoto($editor, 'new.jpg', 'data.meta.image_source.path');
    loseTemporaryUploads();
    temporaryUploads()->deleteDirectory(EditorDraftUploads::DIRECTORY);

    $editor->call('saveAndPublish');
    expect(array_values(data_get($editor->instance(), 'data.meta.image_source.path')))->toBe(['page-images/harbour.jpg']);
    $editor->call('saveAndPublish')->assertHasNoErrors();

    expect(data_get($page->refresh()->meta, 'image_source.path'))->toBe('page-images/harbour.jpg');
});
