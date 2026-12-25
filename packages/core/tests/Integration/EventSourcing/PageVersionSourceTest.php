<?php

declare(strict_types=1);

use Capell\Core\Actions\Publishing\Review\ApprovePageReviewAction;
use Capell\Core\Actions\Publishing\Review\RequestPageReviewChangesAction;
use Capell\Core\Actions\Publishing\Review\SubmitPageForReviewAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Events\PageApproved;
use Capell\Core\EventSourcing\Events\PageChangesRequested;
use Capell\Core\EventSourcing\Events\PageSubmittedForReview;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

function pageWithFirstVersion(string $title = 'First'): Page
{
    $page = Page::factory()->createOne();
    Translation::factory()->translatable($page)->language(Language::factory()->createOne())
        ->create(['title' => $title, 'content' => '<p>' . $title . '</p>']);
    $page->load(['translations', 'pageUrls']);
    $page->save();

    return $page;
}

function latestRevision(Page $page): PageRevision
{
    return PageRevision::query()->where('page_uuid', $page->uuid)->orderByDesc('version')->firstOrFail();
}

/** @return array{string, ?int} what was recorded last under the page's uuid, and the workspace it says it is of */
function latestRecorded(Page $page): array
{
    $recorded = StoredEvent::query()->where('aggregate_uuid', $page->uuid)->orderByDesc('aggregate_version')->firstOrFail();

    return [$recorded->event_class, $recorded->meta_data->get('workspace_id')];
}

function stagedCopyOf(Page $page): Page
{
    return $page->refresh()->load(['translations', 'pageUrls'])->replicate()->setAttribute('uuid', $page->uuid)->setAttribute('workspace_id', 42);
}

it('records an ordinary save as an edit', function (): void {
    $page = pageWithFirstVersion();

    expect(latestRevision($page)->source)->toBe(PageVersionSource::Edit->value)
        ->and(latestRevision($page)->versionSource())->toBe(PageVersionSource::Edit);
});

it('records a package publish as a labelled version that the rollback engine can restore', function (): void {
    $page = pageWithFirstVersion();
    $translation = $page->translations()->firstOrFail();
    $translation->forceFill(['title' => 'Published title'])->save();

    $version = RecordPageVersionAction::run($page->fresh(['translations', 'pageUrls']), PageVersionSource::Publish, 'Spring campaign');

    $revision = latestRevision($page);

    expect($revision->version)->toBe($version)
        ->and($revision->versionSource())->toBe(PageVersionSource::Publish)
        ->and($revision->label)->toBe('Spring campaign')
        ->and($version)->toBe(resolve(RollbackService::class)->currentVersion($page->uuid));

    // The provenance does not leak into the next save.
    $page->load(['translations', 'pageUrls']);
    $page->save();

    expect(latestRevision($page)->versionSource())->toBe(PageVersionSource::Edit)
        ->and(resolve(PageVersionContext::class)->source())->toBeNull();
});

it('refuses to record a rollback outside the rollback engine', function (): void {
    RecordPageVersionAction::run(pageWithFirstVersion(), PageVersionSource::Rollback);
})->throws(InvalidArgumentException::class);

it('keeps a rollback labelled as a rollback even inside an import', function (): void {
    $page = pageWithFirstVersion();
    $first = resolve(RollbackService::class)->currentVersion($page->uuid);
    $page->translations()->firstOrFail()->forceFill(['title' => 'Second'])->save();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    resolve(PageVersionContext::class)->run(
        PageVersionSource::Import,
        null,
        fn (): RollbackPreviewData => ApplyRollbackAction::run($page->fresh(), $first),
    );

    expect(latestRevision($page)->versionSource())->toBe(PageVersionSource::Rollback)
        ->and(latestRevision($page)->is_rollback)->toBeTrue();
});

it('reads versions indexed before provenance existed as edits and rollbacks', function (): void {
    $page = pageWithFirstVersion();
    DB::table((new PageRevision)->getTable())->where('page_uuid', $page->uuid)->update(['source' => null]);

    $legacy = latestRevision($page);
    $legacyRollback = (new PageRevision)->forceFill(['source' => null, 'is_rollback' => true]);

    expect($legacy->versionSource())->toBe(PageVersionSource::Edit)
        ->and($legacyRollback->versionSource())->toBe(PageVersionSource::Rollback);
});

it('says whether a version is of the page itself or of a staged copy, however it was recorded', function (): void {
    $page = pageWithFirstVersion();
    expect(latestRecorded($page)[1])->toBe(0);

    RecordPageVersionAction::run(stagedCopyOf($page), PageVersionSource::Publish);
    expect(latestRecorded($page)[1])->toBe(42)
        ->and(resolve(PageVersionContext::class)->workspaceId())->toBeNull();

    ApplyRollbackAction::run($page->refresh(), 1);
    expect(latestRecorded($page)[1])->toBe(0);
});

it('says whether a review step is of the page itself or of a staged copy', function (): void {
    Gate::before(static fn (): bool => true);
    $reviewer = User::factory()->createOne();
    test()->actingAs($reviewer);
    $page = pageWithFirstVersion();
    $copy = stagedCopyOf($page);

    SubmitPageForReviewAction::run($copy);
    expect(latestRecorded($page))->toBe([PageSubmittedForReview::class, 42]);

    RequestPageReviewChangesAction::run($copy, 'Shorter, please.');
    expect(latestRecorded($page))->toBe([PageChangesRequested::class, 42]);

    SubmitPageForReviewAction::run($page);
    expect(latestRecorded($page))->toBe([PageSubmittedForReview::class, 0]);

    ApprovePageReviewAction::run($page);
    expect(latestRecorded($page))->toBe([PageApproved::class, 0]);

    // Publishing a page that waits for review answers the review.
    SubmitPageForReviewAction::run($page);
    $page->refresh()->forceFill(['visible_from' => now()->addWeek()])->saveQuietly();
    TransitionPublicationAction::run(new PublicationTransitionRequestData($page, PublicationTransition::PublishNow, $reviewer, CarbonImmutable::now()));
    $answers = StoredEvent::query()->where('aggregate_uuid', $page->uuid)->where('event_class', PageApproved::class)->get();

    expect($answers->map(fn (StoredEvent $answer): mixed => $answer->meta_data->get('workspace_id'))->all())->toBe([0, 0]);
});
