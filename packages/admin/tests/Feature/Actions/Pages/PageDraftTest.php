<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Tests\Support\PageDraftDesk;
use Capell\Core\Actions\EditorScratchDrafts\PruneEditorScratchDraftsAction;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Media;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftImages;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftUploads;
use Capell\Core\Support\TableName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/*
 * What a page's draft holds is people's work. Saving a draft must never reach the live page, and nobody's words may
 * go without them hearing of it.
 */

beforeEach(function (): void {
    $this->desk = new PageDraftDesk;
    [$this->page, $this->author, $this->editor, $this->colleague] = [$this->desk->page, $this->desk->author, $this->desk->editor, $this->desk->colleague];
});

afterEach(function (): void {
    $this->desk->close();
});

it('leaves the live page as it was, byte for byte, when a draft is saved and thrown away', function (): void {
    $before = $this->desk->liveRows($this->page);

    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);

    expect($this->desk->liveRows($this->page))->toBe($before)
        ->and($draft?->startedBy?->name)->toBe('Ed Editor')
        ->and(PageDraft::of($this->page)?->parts)->toBe($this->desk->twoParts());

    DiscardPageDraftAction::run($this->page, $this->editor, $draft->revision);

    expect($this->desk->liveRows($this->page))->toBe($before)->and(PageDraft::query()->count())->toBe(0);
});

it('gives a page one draft, and refuses changes made on an older one without writing over it', function (): void {
    $first = SavePageDraftAction::run($this->page, $this->editor, ['name' => ['from' => 'Opening hours', 'to' => 'Ed’s']], null);
    $second = SavePageDraftAction::run($this->page, $this->colleague, ['meta' => ['from' => null, 'to' => ['note' => 'Cleo’s']]], $first->revision);

    expect(PageDraft::query()->count())->toBe(1)
        ->and($second->parts)->toBe(['name' => ['from' => 'Opening hours', 'to' => 'Ed’s'], 'meta' => ['from' => null, 'to' => ['note' => 'Cleo’s']]])
        ->and($second->startedBy?->name)->toBe('Ed Editor')
        ->and($second->savedBy?->name)->toBe('Cleo Colleague');

    foreach ([null, $first->revision] as $old) {
        try {
            SavePageDraftAction::run($this->page, $this->editor, ['name' => ['from' => 'Opening hours', 'to' => 'Older']], $old);
            $this->fail('An older draft was written over a newer one.');
        } catch (PageDraftSavedMeanwhileException $exception) {
            expect($exception->draft?->savedBy?->name)->toBe('Cleo Colleague');
        }

        expect(fn (): mixed => DiscardPageDraftAction::run($this->page, $this->editor, (string) $old))->toThrow(PageDraftSavedMeanwhileException::class);
    }

    expect(PageDraft::of($this->page)?->parts)->toBe($second->parts)->and($this->page->refresh()->name)->toBe('Opening hours');
});

it('keeps whose draft it is when somebody opens it and changes nothing, and ends it when the last change goes', function (): void {
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    $same = SavePageDraftAction::run($this->page, $this->colleague, $this->desk->twoParts(), $draft->revision);

    expect($same->revision)->toBe($draft->revision)->and($same->savedBy?->name)->toBe('Ed Editor');

    $less = SavePageDraftAction::run($this->page, $this->editor, ['meta' => null], $draft->revision);
    expect($less->parts)->toHaveKeys(['name'])->not->toHaveKey('meta')
        ->and(SavePageDraftAction::run($this->page, $this->editor, ['name' => null], $less->revision))->toBeNull()
        ->and(PageDraft::query()->count())->toBe(0);
});

it('shares the draft of a live page with everybody who may edit it, and lets only who may publish put it live', function (): void {
    $before = $this->desk->liveRows($this->page);
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    $this->desk->signIn($this->author);

    $draft = SavePageDraftAction::run($this->page, $this->author, ['name' => ['from' => 'Opening hours', 'to' => 'Mine']], $draft->revision);

    expect($draft->savedBy?->name)->toBe('Ada Author')
        ->and(fn (): mixed => PublishPageDraftAction::run($this->page, $this->author, $draft->revision))->toThrow(AuthorizationException::class)
        ->and($this->desk->liveRows($this->page))->toBe($before);

    DiscardPageDraftAction::run($this->page, $this->author, $draft->revision);
    expect(PageDraft::of($this->page))->toBeNull();
});

it('refuses somebody of another site', function (): void {
    $other = Site::factory()->withTranslations()->createOne();
    $stranger = $this->desk->personOn($other, 'Sam Stranger', RolePreset::Editor);

    expect(fn (): mixed => SavePageDraftAction::run($this->page, $stranger, $this->desk->twoParts(), null))->toThrow(ModelNotFoundException::class)
        ->and(PageDraft::query()->count())->toBe(0);
});

it('keeps a draft for years and with a page in the bin, and lets it go with a page that is gone for good', function (): void {
    Storage::fake('public');
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);
    $picture = $draft->addMediaFromUploadedFile(UploadedFile::fake()->image('winter.jpg'), 'image');
    $draft->update(['saved_at' => now()->subYears(6)]);
    $this->page->delete();

    PruneEditorScratchDraftsAction::run();
    expect(PageDraft::query()->count())->toBe(1);

    $this->page->forceDelete();
    expect(PageDraft::query()->count())->toBe(0)->and(Media::query()->find($picture->getKey()))->toBeNull();
});

it('cleans up a draft whose page went without a word, and keeps one whose extension is switched off', function (): void {
    foreach (['page' => 999_999, 'switched_off_record' => 1] as $type => $id) {
        PageDraft::query()->create([
            'site_id' => $this->desk->site->id, 'record_type' => $type === 'page' ? $this->page->getMorphClass() : $type, 'record_id' => $id,
            'revision' => fake()->uuid(), 'parts' => $this->desk->twoParts(), 'saved_at' => now(),
        ]);
    }

    PruneEditorScratchDraftsAction::run();

    expect(PageDraft::query()->pluck('record_type')->all())->toBe(['switched_off_record']);
});

it('leaves the drafts of records whose key is not a number alone, because PostgreSQL refuses to compare them', function (): void {
    PageDraft::query()->create([
        'site_id' => $this->desk->site->id, 'record_type' => DatabaseNotification::class, 'record_id' => 7,
        'revision' => fake()->uuid(), 'parts' => $this->desk->twoParts(), 'saved_at' => now(),
    ]);
    DB::enableQueryLog();

    PruneEditorScratchDraftsAction::run();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $query): bool => str_contains($query, 'from "notifications"'))->all())->toBe([])
        ->and(PageDraft::query()->count())->toBe(1);
});

it('keeps the copy of a picture in the text for as long as a draft uses it', function (): void {
    Storage::fake('public');
    config(['filament.default_filesystem_disk' => 'public']);
    $images = resolve(EditorDraftImages::class);
    [$used, $unused] = array_map(fn (string $name): ?string => $images->store(UploadedFile::fake()->image($name), $this->editor), ['used.jpg', 'unused.jpg']);
    SavePageDraftAction::run($this->page, $this->editor, ['name' => ['image' => $used]], null);
    $this->travel(8)->days();

    PruneEditorScratchDraftsAction::run();

    Storage::disk('public')->assertExists((string) $used);
    Storage::disk('public')->assertMissing((string) $unused);
});

it('keeps the copy of a file in an upload box for as long as a draft uses it', function (): void {
    Storage::fake('tmp-for-tests');
    $upload = TemporaryUploadedFile::createFromLivewire('kept.txt');
    FileUploadConfiguration::storage()->put(FileUploadConfiguration::path('kept.txt', false), 'words');
    $path = (string) resolve(EditorDraftUploads::class)->keep($upload, $this->desk->editor);
    $draft = SavePageDraftAction::run($this->desk->page, $this->desk->editor, ['form' => ['upload' => $path]], null);

    $this->travel(3)->days();
    PruneEditorScratchDraftsAction::run();
    expect(FileUploadConfiguration::storage()->exists($path))->toBeTrue();

    DiscardPageDraftAction::run($this->desk->page, $this->desk->editor, $draft->revision);
    PruneEditorScratchDraftsAction::run();
    expect(FileUploadConfiguration::storage()->exists($path))->toBeFalse();
});

it('keeps the drafts of an updated site for good, and does the same when it runs again', function (): void {
    $kept = SaveEditorScratchDraftAction::run($this->page, $this->editor, 'en', 'page-editor', ['name' => 'Kept']);
    $copy = SaveEditorScratchDraftAction::run($this->page, $this->editor, 'en', 'page-editor:other-tab', ['name' => 'Kept too']);
    $preview = SaveEditorScratchDraftAction::run($this->page, $this->editor, 'en', 'page-preview', ['name' => 'Preview']);
    $gone = SaveEditorScratchDraftAction::run($this->page, $this->colleague, 'en', 'page-editor', ['name' => 'Expired']);
    $gone->update(['expires_at' => now()->subHour()]);

    $migration = require dirname(__DIR__, 5) . '/core/database/migrations/2026_12_24_000010_create_page_drafts_table.php';
    $draft = SavePageDraftAction::run($this->page, $this->editor, $this->desk->twoParts(), null);

    $migration->up();
    $migration->up();
    $migration->down();
    $this->travel(2)->years();
    PruneEditorScratchDraftsAction::run();

    expect(EditorScratchDraft::query()->orderBy('id')->pluck('id')->all())->toBe([$kept->id, $copy->id])
        ->and(EditorScratchDraft::query()->find($kept->id)?->payload)->toBe(['name' => 'Kept'])
        ->and($preview->fresh())->toBeNull()
        ->and(Schema::hasTable(TableName::resolve('page_drafts')))->toBeTrue()
        ->and(PageDraft::of($this->page)?->revision)->toBe($draft->revision);
});
