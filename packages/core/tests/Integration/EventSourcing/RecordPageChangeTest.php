<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Actions\RecordPageChangeAction;
use Capell\Core\EventSourcing\Contracts\LimitsRestoredState;
use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RestorableSectionData;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\EventSourcing\Support\PageChangeNote;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Translation;
use Capell\Core\Tests\Support\PageNoteStateContributor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create(PageNoteStateContributor::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('page_id')->index();
        $table->string('body');
        $table->unsignedInteger('position');
    });
});

afterEach(function (): void {
    Schema::dropIfExists(PageNoteStateContributor::TABLE);
});

function pageWithNote(string $body): Page
{
    $page = Page::factory()->createOne();
    Translation::factory()->translatable($page)->language(Language::factory()->createOne())->create(['title' => 'Title', 'content' => '<p>content</p>']);
    $page->load(['translations', 'pageUrls'])->save();
    writePageNote($page, $body);

    return $page->refresh();
}

function writePageNote(Page $page, string $body): void
{
    DB::table(PageNoteStateContributor::TABLE)->updateOrInsert(['page_id' => $page->id], ['body' => $body, 'position' => 0]);
}

function pageNoteNow(Page $page): mixed
{
    return DB::table(PageNoteStateContributor::TABLE)->where('page_id', $page->id)->value('body');
}

/** @return list<array{?string, ?string}> the source and label of each version, oldest first */
function versionsOfNotes(Page $page): array
{
    return array_values(PageRevision::query()->where('page_uuid', $page->uuid)->orderBy('version')->get()
        ->map(static fn (PageRevision $revision): array => [$revision->source, $revision->label])->all());
}

it('keeps one version of a change made outside the page, after one of what was there before', function (): void {
    // Bug caught: a change that does not save the page leaves nothing to go back to, and the first one loses what it replaced.
    $page = pageWithNote('Before');
    app()->tag([PageNoteStateContributor::class], PageStateContributor::TAG);
    $versions = count(versionsOfNotes($page));

    $result = RecordPageChangeAction::run($page, function () use ($page): string {
        writePageNote($page, 'After');
        // The change may save the page as well, more than once.
        $page->save();
        $page->save();

        return 'saved';
    }, static fn (array $before, array $after): PageChangeNote => new PageChangeNote($before['fixtureNotes'][0]['body'] . ' > ' . $after['fixtureNotes'][0]['body']));

    expect($result)->toBe('saved')
        ->and(array_slice(versionsOfNotes($page), $versions))->toBe([
            [PageVersionSource::Edit->value, __('capell::message.version_kept_before_change')],
            [PageVersionSource::Edit->value, 'Before > After'],
        ]);

    ApplyRollbackAction::run($page->refresh(), (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version') - 1);

    expect(pageNoteNow($page))->toBe('Before');

    RecordPageChangeAction::run($page->refresh(), fn () => writePageNote($page, 'Again'));

    expect(array_slice(versionsOfNotes($page), $versions + 2))->toHaveCount(2);
});

it('adds nothing for a change that left the page as it was, or that failed', function (): void {
    app()->tag([PageNoteStateContributor::class], PageStateContributor::TAG);
    $page = pageWithNote('Before');
    $versions = versionsOfNotes($page);

    RecordPageChangeAction::run($page, static fn (): null => null);

    expect(fn (): mixed => RecordPageChangeAction::run($page, static fn () => throw new RuntimeException('Refused.')))->toThrow(RuntimeException::class)
        ->and(versionsOfNotes($page))->toBe($versions);
});

it('refuses to restore a version that says it cannot be restored', function (): void {
    app()->tag([PageNoteStateContributor::class], PageStateContributor::TAG);
    $page = pageWithNote('Before');
    RecordPageChangeAction::run($page, fn () => writePageNote($page, 'Shared'), static fn (): PageChangeNote => new PageChangeNote('Shared', isRestorable: false));
    $shared = (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version');
    RecordPageChangeAction::run($page, fn () => writePageNote($page, 'Later'));

    expect(BuildRollbackPreviewAction::run($page->refresh(), $shared)->isBlocked())->toBeTrue()
        ->and(BuildRollbackPreviewAction::run($page, $shared + 1)->isBlocked())->toBeFalse()
        ->and(fn (): mixed => ApplyRollbackAction::run($page, $shared, acceptPartial: true))->toThrow(RollbackBlocked::class)
        ->and(pageNoteNow($page))->toBe('Later');
});

it('says what a package keeps back from a restore, and does not show it as a change', function (): void {
    $notes = new class implements LimitsRestoredState, PageStateContributor
    {
        public function key(): string
        {
            return 'fixtureNotes';
        }

        public function capture(Page $page): array
        {
            return new PageNoteStateContributor()->capture($page);
        }

        public function restorable(Page $page, array $state): RestorableSectionData
        {
            return new RestorableSectionData($this->capture($page), ['The note stays.']);
        }

        public function restore(Page $page, array $state): void
        {
            new PageNoteStateContributor()->restore($page, $state);
        }
    };
    app()->instance($notes::class, $notes);
    app()->tag([$notes::class], PageStateContributor::TAG);

    $page = pageWithNote('Before');
    $page->save();

    $version = (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version');
    writePageNote($page, 'After');

    $preview = BuildRollbackPreviewAction::run($page->refresh(), $version);

    expect($preview->hasChanges())->toBeFalse()
        ->and(array_map(static fn (RollbackIssueData $issue): string => $issue->message, $preview->warnings()))->toBe(['The note stays.']);

    ApplyRollbackAction::run($page, $version);

    expect(pageNoteNow($page))->toBe('After');
});
