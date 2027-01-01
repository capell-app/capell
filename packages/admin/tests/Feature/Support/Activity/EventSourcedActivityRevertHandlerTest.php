<?php

declare(strict_types=1);

use Capell\Admin\Actions\Activity\RevertActivityAction;
use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Support\Activity\ActivityRevertHandlerResolver;
use Capell\Admin\Support\Activity\EventSourcedActivityRevertHandler;
use Capell\Core\EventSourcing\Actions\RecordPageVersionAction;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Events\PageRolledBack;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\Models\Activity as LoggedActivity;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('admin');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function selectionForPage(Page $page, int|string $activityId): ActivityRevertSelectionData
{
    return new ActivityRevertSelectionData(
        activityId: $activityId,
        selectedPaths: [],
        beforeValues: [],
        actorId: null,
        subjectMorphType: $page->getMorphClass(),
        subjectClass: Page::class,
        subjectId: $page->getKey(),
        stableIdentifier: null,
        workspaceId: null,
    );
}

it('resolves the event-sourced handler for an event-sourced subject', function (): void {
    $page = Page::factory()->createOne();

    $handler = resolve(ActivityRevertHandlerResolver::class)
        ->resolve(selectionForPage($page, 1));

    expect($handler)->toBeInstanceOf(EventSourcedActivityRevertHandler::class);
});

it('reverts a page through event-sourcing rollback', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    // The entry is of a later save.
    $this->travel(1)->minutes();
    $activity = activity()->performedOn($page)->event('updated')->log('edited page');

    expect($activity)->not->toBeNull();

    if (! $activity instanceof Activity) {
        return;
    }

    $result = resolve(EventSourcedActivityRevertHandler::class)
        ->revert(selectionForPage($page, $activity->id));

    expect($result->successful)->toBeTrue();
    expect(DB::table('stored_events')
        ->where('aggregate_uuid', $page->uuid)
        ->where('event_class', PageRolledBack::class)
        ->count())->toBe(1);
});

it('leaves a page alone that was saved again after the entry', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'About us']);
    $page->load(['translations', 'pageUrls'])->save();
    $activity = activity()->performedOn($page)->event('updated')->log('edited page');
    $this->travel(5)->minutes();
    $page->refresh()->load(['translations', 'pageUrls'])->update(['name' => 'Who we are']);

    $result = resolve(EventSourcedActivityRevertHandler::class)->revert(selectionForPage($page, expectPresent($activity)->id));

    expect($result->successful)->toBeFalse()
        ->and($result->messageKey)->toBe('capell-admin::event-sourcing.revert_changed_since')
        ->and($page->refresh()->name)->toBe('Who we are');
});

it('takes the version of the page itself, not one of a staged copy that visitors may not see yet', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'About us']);
    $page->load(['translations', 'pageUrls'])->save();
    $copy = $page->refresh()->replicate()->forceFill(['uuid' => $page->uuid, 'workspace_id' => 42, 'name' => 'Not ready yet']);
    RecordPageVersionAction::run($copy, PageVersionSource::Edit);
    // The entry is of a later save.
    $this->travel(1)->minutes();
    $activity = activity()->performedOn($page)->event('updated')->log('edited page');

    $result = resolve(EventSourcedActivityRevertHandler::class)->revert(selectionForPage($page, expectPresent($activity)->id));

    expect($result->successful)->toBeTrue()
        ->and($page->refresh()->name)->toBe('About us');
});

it('does not restore part of a page from a version without words, since nobody is asked here', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['name' => 'About us']);
    $page->load(['translations', 'pageUrls'])->save();
    $state = $page->refresh()->eventSourcedSerializer()->capture($page);
    PageAggregate::retrieve($page->uuid)
        ->recordRevision([...$state, 'attributes' => [...$state['attributes'], 'name' => 'Not ready yet'], 'translations' => [], 'pageUrls' => []])
        ->persist();
    // The entry is of a later save.
    $this->travel(1)->minutes();
    $activity = activity()->performedOn($page)->event('updated')->log('edited page');

    $result = resolve(EventSourcedActivityRevertHandler::class)->revert(selectionForPage($page, expectPresent($activity)->id));

    expect($result->successful)->toBeFalse()
        ->and(__($result->messageKey))->toBe('This version may hold only part of the page, or words that were never published. Open History on the page to see what it brings back, and restore it there.')
        ->and($page->refresh()->name)->toBe('About us');
});

it('refuses to revert for a user without the page rollback permission', function (): void {
    // A plain user (no role) reaches the handler but lacks page.rollback — the
    // handler must refuse rather than rely on the upstream activity-log gate.
    $page = Page::factory()->createOne();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    test()->actingAsUser();

    // The permission guard refuses before any version is resolved, so the
    // activity id is never read — passing a placeholder keeps the test focused.
    $result = resolve(EventSourcedActivityRevertHandler::class)
        ->revert(selectionForPage($page, 1));

    expect($result->successful)->toBeFalse();
    expect(DB::table('stored_events')
        ->where('aggregate_uuid', $page->uuid)
        ->where('event_class', PageRolledBack::class)
        ->count())->toBe(0);
});

it('denies rollback of a foreign page even when the actor has rollback permission', function (): void {
    $assigned = Site::factory()->create();
    $foreignPage = Page::factory()->site(Site::factory()->create())->withTranslations()->create();
    $foreignPage->load(['translations', 'pageUrls']);
    $foreignPage->save();

    $activity = activity()->performedOn($foreignPage)->event('updated')->log('edited page');
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $assigned->getKey()]);
    Permission::findOrCreate('page.rollback', 'web');
    $actor->givePermissionTo('page.rollback');
    test()->actingAs($actor);
    $result = resolve(EventSourcedActivityRevertHandler::class)->revert(selectionForPage($foreignPage, expectPresent($activity)->id));

    expect($result->successful)->toBeFalse()
        ->and(DB::table('stored_events')->where('aggregate_uuid', $foreignPage->uuid)->where('event_class', PageRolledBack::class)->count())->toBe(0);
});

function lastEntryOf(Page $page): LoggedActivity
{
    return LoggedActivity::query()->where('subject_type', $page->getMorphClass())->where('subject_id', $page->getKey())->latest('id')->firstOrFail();
}

it('takes the page offline again when its publishing is reverted', function (): void {
    $page = Page::factory()->withTranslations()->createOne(['visible_from' => now()->addYears(100)]);
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $this->travel(5)->minutes();
    $page->update(['visible_from' => now()->subMinute()]);

    $result = RevertActivityAction::run(lastEntryOf($page));

    expect($result->successful)->toBeTrue()
        ->and($page->refresh()->visible_from?->isFuture())->toBeTrue();
});

it('moves the page back to its old address, with a redirect, when a move is reverted', function (): void {
    $page = Page::factory()->createOne();
    $parent = Page::factory()->site($page->site)->createOne();
    Translation::factory()->translatable($page)->language($page->site->language)->slug('boats')->createOne();
    Translation::factory()->translatable($parent)->language($page->site->language)->slug('lake')->createOne();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $this->travel(5)->minutes();
    $page->refresh()->update(['parent_id' => $parent->id]);

    $result = RevertActivityAction::run(lastEntryOf($page));

    expect($result->successful)->toBeTrue()
        ->and($page->refresh()->parent_id)->toBeNull()
        ->and($page->pageUrls()->whereNull('type')->sole()->url)->toBe('/boats')
        ->and($page->pageUrls()->where('url', '/lake/boats')->sole()->target_url)->toBe('/boats');
});

it('brings the address back, with a redirect, when a change of the slug is reverted', function (): void {
    $page = Page::factory()->createOne();
    $words = Translation::factory()->translatable($page)->language($page->site->language)->slug('boats')->createOne();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $this->travel(5)->minutes();
    $words->refresh()->update(['meta' => [...(array) $words->meta, 'slug' => 'ships']]);
    $page->refresh()->load(['translations', 'pageUrls'])->save();

    $entry = LoggedActivity::query()->where('subject_type', $words->getMorphClass())->where('subject_id', $words->getKey())->latest('id')->firstOrFail();
    $result = RevertActivityAction::run($entry);

    expect($result->successful)->toBeTrue()
        ->and($page->pageUrls()->whereNull('type')->sole()->url)->toBe('/boats')
        ->and($page->pageUrls()->where('url', '/ships')->sole()->target_url)->toBe('/boats');
});

it('says that a move was not reverted when the old parent page is in the bin', function (): void {
    $parent = Page::factory()->withTranslations()->createOne();
    $page = Page::factory()->site($parent->site)->createOne(['parent_id' => $parent->getKey()]);
    Translation::factory()->translatable($page)->language($page->site->language)->slug('boats')->createOne();
    $page->refresh()->load(['translations', 'pageUrls'])->save();
    $this->travel(5)->minutes();
    $page->refresh()->update(['parent_id' => null]);
    $entry = lastEntryOf($page);
    $parent->delete();

    $result = RevertActivityAction::run($entry);

    expect($result->successful)->toBeFalse()
        ->and($result->messageKey)->toBe('capell-admin::event-sourcing.revert_not_done')
        ->and($page->refresh()->parent_id)->toBeNull();
});
