<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Activity\ReadsPackageChanges;
use Capell\Admin\Data\Activity\ReadableChangeData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\EventSourcing\Actions\RecordPageChangeAction;
use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\EventSourcing\Support\PageChangeNote;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Translation;
use Capell\Core\Tests\Support\PageNoteStateContributor;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('admin');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Schema::create(PageNoteStateContributor::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('page_id')->index();
        $table->string('body');
        $table->unsignedInteger('position');
    });
    app()->tag([PageNoteStateContributor::class], PageStateContributor::TAG);
    $this->page = Page::factory()->createOne();
    Translation::factory()->translatable($this->page)->language(Language::factory()->createOne())->create(['title' => 'Title', 'content' => '<p>content</p>']);
    $this->page->load(['translations', 'pageUrls'])->save();
    $this->change = function (string $body, ?PageChangeNote $note = null): PageRevision {
        RecordPageChangeAction::run(
            $this->page,
            fn () => DB::table(PageNoteStateContributor::TABLE)->updateOrInsert(['page_id' => $this->page->id], ['body' => $body, 'position' => 0]),
            static fn (): PageChangeNote => $note ?? new PageChangeNote,
        );

        return PageRevision::query()->where('page_uuid', $this->page->uuid)->orderByDesc('version')->firstOrFail();
    };
    $this->history = fn () => Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $this->page->refresh(), 'pageClass' => EditPage::class])->assertSuccessful();
});

afterEach(fn () => Schema::dropIfExists(PageNoteStateContributor::TABLE));

it('lets a package put its own part of a page into words', function (): void {
    ($this->change)('First note');
    $version = ($this->change)('Second note');
    ($this->history)()->assertTableColumnStateNotSet('summary', 'Note rewritten', $version);

    // Bug caught: a summary kept from before the package was installed stayed.
    app()->instance('test.reads-notes', new class implements ReadsPackageChanges
    {
        public function section(): string
        {
            return 'fixtureNotes';
        }

        public function changes(mixed $before, mixed $after): ReadableChangesData
        {
            return new ReadableChangesData([
                new ReadableChangeData('Note', [['text' => $before[0]['body'] ?? '', 'changed' => true]], [['text' => $after[0]['body'] ?? '', 'changed' => true]], 'Note rewritten', sentenceSaysAll: true),
            ], []);
        }
    });
    app()->tag(['test.reads-notes'], ReadsPackageChanges::TAG);

    ($this->history)()
        ->assertTableColumnStateSet('summary', 'Note rewritten', $version)
        ->mountAction(TestAction::make('compare')->table($version))
        ->assertMountedActionModalSee(['Note rewritten']);
});

it('offers no restore for a version that cannot be restored', function (): void {
    $before = ($this->change)('First note');
    $shared = ($this->change)('Second note', new PageChangeNote('Shared by 4 pages', isRestorable: false));
    ($this->change)('Third note');

    ($this->history)()
        ->assertTableColumnStateSet('summary', 'Shared by 4 pages', $shared)
        ->assertActionVisible(TestAction::make('rollback')->table($before))
        ->assertActionHidden(TestAction::make('rollback')->table($shared));
});
