<?php

declare(strict_types=1);

use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\Publishing\Review\SubmitPageForReviewAction;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Tests\Support\StagedPageCopies;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('admin');

beforeEach(function (): void {
    test()->actingAsAdmin();
    $this->copies = new StagedPageCopies;
    $this->page = Page::factory()->withTranslations()->createOne();
    $this->first = savedAs($this->copies, $this->page, 'About us', 'Who we are');
});

afterEach(function (): void {
    $this->copies->end();
});

/** Saves the page, or a staged copy of it, and gives the version that made. */
function savedAs(StagedPageCopies $copies, Page $record, string $name, string $title): PageRevision
{
    $copies->runInRecordContext($record, function () use ($record, $name, $title): void {
        $record->translations()->firstOrFail()->forceFill(['title' => $title])->save();
        $record->refresh()->load(['translations', 'pageUrls'])->forceFill(['name' => $name])->save();
    });

    return latestVersionOf($record);
}

function latestVersionOf(Page $record): PageRevision
{
    return PageRevision::query()->where('page_uuid', $record->uuid)->latest('version')->firstOrFail();
}

function historyOf(Page $record): Testable
{
    return Livewire::test(EventSourcedHistoryRelationManager::class, ['ownerRecord' => $record->refresh(), 'pageClass' => EditPage::class]);
}

it('lists the versions of the live page alone and compares each with the one before it', function (): void {
    $copy = $this->copies->stage($this->page, 42);
    $staged = savedAs($this->copies, $copy, 'About us', 'Never published');
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    $stagedLater = savedAs($this->copies, $copy, 'About us', 'Still not published');

    $history = historyOf($this->page);

    $history->assertCanSeeTableRecords([$this->first, $second])
        ->assertCanNotSeeTableRecords([$staged, $stagedLater])
        ->assertTableColumnStateSet('current', __('capell-admin::event-sourcing.rollback_current'), $second)
        ->assertTableColumnStateSet('summary', 'Name changed', $second)
        ->assertActionHidden(TestAction::make('rollback')->table($second))
        ->assertActionVisible(TestAction::make('rollback')->table($this->first));

    // A forged request cannot name one either.
    expect($history->instance()->getTableRecord((string) $staged->getKey()))->toBeNull()
        ->and($history->instance()->getTableRecord((string) $second->getKey()))->not->toBeNull();
});

it('still tells what was undone on the page after a staged copy was saved', function (): void {
    $copy = $this->copies->stage($this->page, 42);
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    ApplyRollbackAction::run($this->page->refresh(), $this->first->version);
    $restored = latestVersionOf($this->page);
    savedAs($this->copies, $copy, 'About us', 'Never published');

    historyOf($this->page)
        ->assertTableColumnStateSet('current', __('capell-admin::event-sourcing.rollback_current'), $restored)
        ->assertActionHidden(TestAction::make('rollback')->table($restored))
        // Its content is the live content again.
        ->assertActionHidden(TestAction::make('rollback')->table($this->first))
        ->assertActionVisible(TestAction::make('rollback')->table($second));
});

it('lists the versions of the page beside those of a staged copy, and none of another copy', function (): void {
    [$copy, $elsewhere, $neverSaved] = [$this->copies->stage($this->page, 42), $this->copies->stage($this->page, 43), $this->copies->stage($this->page, 44)];
    $staged = savedAs($this->copies, $copy, 'About us', 'Never published');
    $stagedElsewhere = savedAs($this->copies, $elsewhere, 'About us', 'Words of somebody else');
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    $current = __('capell-admin::event-sourcing.rollback_current');

    $this->copies->runInRecordContext($copy, fn (): Testable => historyOf($copy)
        ->assertCanSeeTableRecords([$this->first, $staged, $second])
        ->assertCanNotSeeTableRecords([$stagedElsewhere])
        ->assertTableColumnStateSet('current', $current, $staged)
        ->assertTableColumnStateSet('summary', 'Title changed', $staged)
        ->assertActionHidden(TestAction::make('rollback')->table($staged))
        ->assertActionVisible(TestAction::make('rollback')->table($second)));

    // Nothing was recorded of this one yet, so it can hold words that none of these versions has.
    $this->copies->runInRecordContext($neverSaved, fn (): Testable => historyOf($neverSaved)
        ->assertCanNotSeeTableRecords([$staged, $stagedElsewhere])
        ->assertTableColumnStateNotSet('current', $current, $this->first)
        ->assertTableColumnStateNotSet('current', $current, $second)
        ->assertActionVisible(TestAction::make('rollback')->table($this->first))
        ->assertActionVisible(TestAction::make('rollback')->table($second)));
});

it('goes back when a version is restored in a staged copy that was never saved, and keeps the words it had', function (): void {
    $copy = $this->copies->stage($this->page, 42);
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    $this->copies->runInRecordContext($copy, fn (): bool => $copy->translations()->sole()->forceFill(['title' => 'Staged without a version'])->saveQuietly());

    $this->copies->runInRecordContext($copy, fn (): Testable => historyOf($copy)
        ->callAction(TestAction::make('rollback')->table($second))
        ->assertDispatched('page-version-restored', pageId: (int) $copy->getKey(), direction: RollbackDirection::Back->value));

    expect(array_column(resolve(RollbackService::class)->targetStateAt((string) $copy->uuid, $second->version + 1)['translations'], 'title'))->toBe(['Staged without a version']);
});

it('does not read the summary that a release with another comparison left in the cache', function (): void {
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    Cache::forever(sprintf('capell:page-version-changes:%s:%d:%d', $this->page->uuid, $second->getKey(), $second->version), ['first' => false, 'fields' => ['Title']]);

    historyOf($this->page)->assertTableColumnStateSet('summary', 'Name changed', $second);
});

it('counts a version that does not say whose it is as one of the page', function (): void {
    $copy = $this->copies->stage($this->page, 42);
    $second = savedAs($this->copies, $this->page, 'About the team', 'Who we are');
    foreach (StoredEvent::query()->where('aggregate_uuid', $this->page->uuid)->get() as $recorded) {
        $recorded->meta_data->forget(CapellAggregateRoot::META_WORKSPACE_ID);
        $recorded->save();
    }

    $current = __('capell-admin::event-sourcing.rollback_current');

    historyOf($this->page)
        ->assertCanSeeTableRecords([$this->first, $second])
        ->assertTableColumnStateSet('current', $current, $second)
        ->assertActionHidden(TestAction::make('rollback')->table($second));

    $this->copies->runInRecordContext($copy, fn (): Testable => historyOf($copy)
        ->assertCanSeeTableRecords([$this->first, $second])
        ->assertTableColumnStateNotSet('current', $current, $second)
        ->assertActionVisible(TestAction::make('rollback')->table($second)));
});

it('still marks the live version when the page was sent for review after it', function (): void {
    SubmitPageForReviewAction::run($this->page->refresh());

    historyOf($this->page)
        ->assertTableColumnStateSet('current', __('capell-admin::event-sourcing.rollback_current'), $this->first)
        ->assertActionHidden(TestAction::make('rollback')->table($this->first));
});
