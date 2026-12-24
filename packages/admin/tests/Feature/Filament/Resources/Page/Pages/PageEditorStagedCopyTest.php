<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

/** Holds a page's staged copy as Publishing Studio does: under the page's uuid, and hidden outside its workspace. */
final class StagedCopies
{
    public const int WORKSPACE = 42;

    public static int $workspace = 0;

    public static function of(Page $page): Page
    {
        $copy = Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->where('workspace_id', self::WORKSPACE)->first();

        if ($copy instanceof Page) {
            return $copy;
        }

        $copy = $page->refresh()->replicate()->forceFill(['uuid' => $page->uuid, 'workspace_id' => self::WORKSPACE]);
        $copy->saveQuietly();

        foreach ($page->translations()->get() as $translation) {
            $translation->replicate()->forceFill(['translatable_id' => $copy->getKey(), 'workspace_id' => self::WORKSPACE])->saveQuietly();
        }

        return $copy;
    }

    public function stageForReview(EditPage $editor): bool
    {
        $page = $editor->record;
        $editor->record = self::of($page);
        // The form's own words become the copy's.
        Translation::query()->withoutGlobalScopes()->whereMorphedTo('translatable', $editor->record)->forceDelete();

        try {
            return $this->runInRecordContext($editor->record, fn (): bool => $editor->saveFormOnly());
        } finally {
            $editor->record = $page;
        }
    }

    public function saveAsDraftWithLocation(EditPage $editor): void
    {
        DB::transaction(fn (): true => $this->stageForReview($editor) ?: throw new Halt);
    }

    public function runInRecordContext(Model $record, callable $callback): mixed
    {
        return $this->in((int) $record->getAttribute('workspace_id'), $callback);
    }

    public function runForRecordKey(string $modelClass, int|string $key, callable $callback): mixed
    {
        return $this->in((int) $modelClass::query()->withoutGlobalScopes()->whereKey($key)->value('workspace_id'), $callback);
    }

    private function in(int $workspace, callable $callback): mixed
    {
        $before = self::$workspace;
        self::$workspace = $workspace;

        try {
            return $callback();
        } finally {
            self::$workspace = $before;
        }
    }
}

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('media');

    foreach (['pages', 'translations'] as $table) {
        Schema::hasColumn($table, 'workspace_id')
            || Schema::table($table, fn (TableBlueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
    }

    // MySQL ends the test's transaction when a column is added.
    DB::getPdo()->inTransaction() || DB::getPdo()->beginTransaction();
    test()->actingAsAdmin();

    // A copy's own addresses are Publishing Studio's work; here both rows would claim the same one.
    PageUrl::flushEventListeners();

    $this->pageScopes = Page::getAllGlobalScopes();
    $inWorkspace = fn (Builder $query): Builder => $query->where($query->qualifyColumn('workspace_id'), StagedCopies::$workspace);
    Page::addGlobalScope('staged-copies', $inWorkspace);
    Translation::addGlobalScope('staged-copies', $inWorkspace);
    app()->instance('capell.workspace.page-draft-handler', new StagedCopies);
});

afterEach(function (): void {
    Page::setAllGlobalScopes($this->pageScopes);
    StagedCopies::$workspace = 0;
});

function pageToStage(ContentStructure $structure = ContentStructure::Html, mixed $content = '<p>Words</p>'): Page
{
    $language = Language::factory()->createOne();
    $type = Blueprint::factory()->page()->contentStructure($structure)->create();
    $page = Page::factory()->recycle($language)->type($type)->create(['name' => 'Live name', 'visible_from' => now()->subDay()]);
    Translation::factory()->language($language)->translatable($page)->state(['content' => $content])->create();

    return $page->refresh();
}

function openRecord(Page $record): Testable
{
    return Livewire::test(EditPage::class, ['record' => $record->getKey()])->assertSuccessful();
}

function storedName(Page $record): string
{
    return (string) Page::query()->withoutGlobalScopes()->whereKey($record->getKey())->sole()->name;
}

it('stages the words of a page without versions, whose copy is newer than the form', function (): void {
    $this->travelTo(now()->subDay());
    $page = pageToStage();
    StoredEvent::query()->toBase()->delete();
    $this->travelBack();

    $editor = openRecord($page)->set('data.name', 'For the reviewer')
        ->call('saveAsDraftWithLocation', ['location' => 'new'])
        ->assertHasNoErrors()
        ->assertSet('newerOwnSaveAt', null);
    expect(storedName(StagedCopies::of($page)))->toBe('For the reviewer')
        ->and(storedName($page))->toBe('Live name');

    // What this tab staged is its own, so staging again is not refused for it.
    $this->travel(1)->minutes();
    $editor->set('data.name', 'For the reviewer, again')->call('saveAsDraftWithLocation', ['location' => 'new'])->assertSet('newerOwnSaveAt', null);
});

it('keeps the words when a package cannot stage them over a newer copy', function (): void {
    $page = pageToStage();
    $live = openRecord($page);
    openRecord(StagedCopies::of($page))->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();

    $live->set('data.name', 'From the live page');
    expect(fn (): Testable => $live->call('saveAsDraftWithLocation', ['location' => 'new']))->toThrow(Halt::class);

    expect(storedName(StagedCopies::of($page)))->toBe('Saved in the copy')
        ->and(EditorScratchDraft::query()->where('record_id', $page->getKey())->sole()->payload['name'])->toBe('From the live page');
});

it('does not take a save of the staged copy for one of the page, or the other way round', function (): void {
    $page = pageToStage();
    $live = openRecord($page);
    $copy = openRecord(StagedCopies::of($page));

    $copy->set('data.name', 'Saved in the copy')->call('save')->assertHasNoErrors();
    $live->set('data.name', 'My live words');
    openRecord($page)->assertSet('autosaveIsStale', false)->assertSet('data.name', 'My live words');
    $live->call('saveAndPublish')->assertHasNoErrors()->assertSet('newerOwnSaveAt', null);

    expect(storedName($page))->toBe('My live words');

    $copy->set('data.name', 'Typed on in the copy')->call('save')->assertHasNoErrors()->assertSet('newerOwnSaveAt', null);
    expect(storedName(StagedCopies::of($page)))->toBe('Typed on in the copy');
});

it('still notices when publishing a workspace changed the page, on the page and on the copy that took its place', function (): void {
    $page = pageToStage();
    $staged = StagedCopies::of($page);
    $live = openRecord($page);
    $copy = openRecord($staged);

    $page->forceFill(['workspace_id' => 7])->saveQuietly();
    $staged->forceFill(['workspace_id' => 0])->saveQuietly();
    RecordPageVersionAction::run($staged, PageVersionSource::Publish, 'Spring');

    foreach ([$live, $copy] as $editor) {
        $editor->set('data.name', 'Older words')->call('save')->assertSet('newerOwnSaveAt', fn (?string $time): bool => $time !== null);
    }
});

it('keeps the words and the block photo of a staged copy with "Keep mine"', function (): void {
    $page = pageToStage(ContentStructure::Blocks, [['type' => 'content', 'data' => ['content' => '<p>First</p>']]]);
    $copy = StagedCopies::of($page);
    $photos = function (Testable $editor): array {
        $translation = array_values($editor->get('data.translations'))[0];

        return array_values($translation['content'])[0]['data']['media'];
    };

    $editor = openRecord($copy);
    $translation = array_key_first($editor->get('data.translations'));
    $block = array_key_first($editor->get(sprintf('data.translations.%s.content', $translation)));
    $editor->set(sprintf('data.translations.%s.content.%s.data.media.%s', $translation, $block, Str::uuid()), UploadedFile::fake()->image('door.jpg', 40, 30))
        ->call('save')->assertHasNoErrors();

    $first = openRecord($copy);
    expect($photos($first))->toHaveCount(1);
    openRecord($copy)->set('data.name', 'From another tab')->call('save')->assertHasNoErrors();
    $first->set('data.name', 'Mine');

    $reopened = openRecord($copy)->assertSet('autosaveIsStale', true)->callAction('resolveStaleAutosave')
        ->assertSet('autosaveIsStale', false)
        ->assertSet('data.name', 'Mine');
    expect($photos($reopened))->toBe($photos($first));

    $reopened->call('save')->assertHasNoErrors();
    expect(storedName($copy))->toBe('Mine')
        ->and($photos(openRecord($copy)))->toBe($photos($first));
});
