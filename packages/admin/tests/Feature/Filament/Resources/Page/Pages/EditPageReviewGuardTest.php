<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Pages\BulkCancelScheduleAction;
use Capell\Admin\Actions\Pages\BulkMovePagesAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Data\Activity\ActivityRevertResultData;
use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Data\Agent\AgentAdminToolResultData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Actions\Page\ReplicatePageAction as HeaderReplicatePageAction;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\Activity\EventSourcedActivityRevertHandler;
use Capell\Admin\Support\Agent\AgentAdminConfirmationStore;
use Capell\Admin\Support\Agent\AgentAdminToolInvocationService;
use Capell\Admin\Support\Agent\AgentAdminToolRegistry;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\EventSourcing\Events\PageRolledBack;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\GatePublicationTransitionAuthorizer;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

/**
 * Stands in for an installed handler that stages edits for review, such as
 * Publishing Studio's, and records what the editor asked it to do.
 */
function bindReviewStagingHandler(bool $workspaceOpen = false): object
{
    $handler = new class($workspaceOpen)
    {
        /** @var list<bool> */
        public array $staged = [];

        public function __construct(private readonly bool $workspaceOpen) {}

        public function stagesNewRecords(): bool
        {
            return $this->workspaceOpen;
        }

        public function stageForReview(EditPage $editPage, bool $submit = false): bool
        {
            $this->staged[] = $submit;

            return true;
        }
    };

    app()->instance(PageReviewGuard::HANDLER, $handler);

    return $handler;
}

function reviewGuardPermission(string $affix): string
{
    $permissions = Utils::getConfig()->permissions;

    return FilamentShield::defaultPermissionKeyBuilder(
        affix: $affix,
        separator: $permissions->separator,
        subject: 'Page',
        case: $permissions->case,
    );
}

/**
 * An editor who may edit the page, and restore its versions, but not publish it.
 */
/**
 * @param  list<string>  $extraAffixes
 */
function signInPageContributor(Page $page, array $extraAffixes = []): User
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = [
        ...collect(['view_any', 'view', 'update', ...$extraAffixes])->map(fn (string $affix): string => reviewGuardPermission($affix))->all(),
        CapellPermission::RollbackPage->name(),
    ];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $editor = test()->createUserWithPermission($permissions);
    $editor->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($editor);

    return $editor;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function livePageForReviewGuard(array $attributes = []): Page
{
    return Page::factory()->withTranslations()->createOne([
        'visible_from' => now()->subDay(),
        'visible_until' => null,
        ...$attributes,
    ]);
}

it('gives an editor who cannot publish a draft of a live page, and nothing that changes the page', function (): void {
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $name = $page->name;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionVisible('saveDraft')
        ->assertFormFieldEnabled('name')
        ->set('data.name', 'Not reviewed')
        ->call('save')
        ->assertNotified(__('capell-admin::message.page_changes_need_review'));

    expect($page->refresh()->name)->toBe($name);
});

it('refuses a direct save onto a page visitors see from an editor who cannot publish', function (array $attributes): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard($attributes);
    signInPageContributor($page);
    $name = $page->name;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->fillForm(['name' => 'Not reviewed'])
        ->call('save')
        ->assertNotified(__('capell-admin::message.page_changes_need_review'));

    expect($page->refresh()->name)->toBe($name);
})->with([
    'live' => [[]],
    'scheduled' => [['visible_from' => now()->addWeek()]],
    'expired' => [['visible_from' => now()->subMonth(), 'visible_until' => now()->subDay()]],
]);

it('refuses a form-only save onto a live page from an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $name = $page->name;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Not reviewed'])
        ->call('saveFormOnly')
        ->assertReturned(false);

    expect($page->refresh()->name)->toBe($name);
});

it('refuses a content structure change to a live page from an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $structure = $page->getAttributes()['content_structure_override'] ?? null;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->dispatch('page-type-content-structure-updated', contentStructure: 'html');

    expect($page->refresh()->getAttributes()['content_structure_override'] ?? null)->toBe($structure);
});

it('stages a live page edit for review instead of saving it when the editor cannot publish', function (): void {
    $handler = bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $name = $page->name;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('saveDraft')
        ->fillForm(['name' => 'Staged for review'])
        ->callAction('saveDraft');

    expect($page->refresh()->name)->toBe($name)
        ->and($handler->staged)->toBe([false]);
});

it('hides deleting a live page from an editor who may delete pages but cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page, ['delete']);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('delete');
});

it('hides taking a live page back to draft from an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertActionHidden('revertToDraft');
});

it('refuses taking a live page back to draft on the server for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $editor = signInPageContributor($page);

    $result = RevertRecordToDraftAction::run($page, $editor);

    expect($result->outcome)->toBe(PublicationTransitionOutcome::Unauthorized)
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('published');
});

it('hides cancelling a live page expiry from an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);
    signInPageContributor($page);

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertActionHidden('cancelScheduledUnpublish');
});

it('refuses cancelling a live page expiry on the server for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);
    $editor = signInPageContributor($page);
    $visibleUntil = $page->visible_until?->toDateTimeString();

    $cancelled = CancelScheduledRecordUnpublishAction::run($page, $editor);

    expect($cancelled->skipped)->toBeTrue()
        ->and($page->refresh()->visible_until?->toDateTimeString())->toBe($visibleUntil);
});

it('refuses a bulk schedule cancel that would keep a live page past its expiry for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);
    $editor = signInPageContributor($page);
    $visibleUntil = $page->visible_until?->toDateTimeString();

    $result = BulkCancelScheduleAction::run(Page::query()->whereKey($page->getKey())->get(), $editor);

    expect($result['cancelled'])->toBe(0)
        ->and($page->refresh()->visible_until?->toDateTimeString())->toBe($visibleUntil);
});

it('makes a live page web addresses read-only for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);

    $urls = new UrlsRelationManager;
    $urls->ownerRecord = $page;
    $urls->pageClass = EditPage::class;

    expect($urls->isReadOnly())->toBeTrue();
});

it('refuses rolling a live page back from the activity log for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $page->load(['translations', 'pageUrls']);
    $page->save();

    $activity = activity()->performedOn($page)->event('updated')->log('edited page');
    signInPageContributor($page);

    $result = resolve(EventSourcedActivityRevertHandler::class)->revert(new ActivityRevertSelectionData(
        activityId: expectPresent($activity)->id,
        selectedPaths: [],
        beforeValues: [],
        actorId: null,
        subjectMorphType: $page->getMorphClass(),
        subjectClass: Page::class,
        subjectId: $page->getKey(),
        stableIdentifier: null,
        workspaceId: null,
    ));

    expect($result->successful)->toBeFalse()
        ->and(DB::table('stored_events')->where('aggregate_uuid', $page->uuid)->where('event_class', PageRolledBack::class)->count())->toBe(0);
});

it('refuses a take-down, an expiry cancel and a restore on a staged copy frozen for review, but not on one still open', function (): void {
    $handler = new class
    {
        public bool $open = false;

        public function stageForReview(): bool
        {
            return true;
        }

        public function canSaveRecord(): bool
        {
            return $this->open;
        }
    };
    app()->instance(PageReviewGuard::HANDLER, $handler);
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);
    $editor = signInPageContributor($page);
    $copy = $page->replicate();
    $copy->setRawAttributes([...$copy->getAttributes(), 'workspace_id' => 7]);

    $revert = fn (): bool => resolve(GatePublicationTransitionAuthorizer::class)->allows(new PublicationTransitionRequestData(
        record: $copy,
        transition: PublicationTransition::RevertToDraft,
        actor: $editor,
        now: CarbonImmutable::now(),
    ));

    expect($revert())->toBeFalse()
        ->and(CancelScheduledRecordUnpublishAction::run($copy, $editor)->skipped)->toBeTrue()
        ->and(resolve(EventSourcedRestoreAccess::class)->allowsRestore($copy))->toBeFalse();

    $handler->open = true;

    expect($revert())->toBeTrue()
        ->and(resolve(EventSourcedRestoreAccess::class)->allowsRestore($copy))->toBeTrue();
});

it('lets an editor who cannot publish restore a deleted page that was never published, but not a deleted live one', function (): void {
    bindReviewStagingHandler();
    $draft = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $live = livePageForReviewGuard();
    $draft->delete();
    $live->delete();
    $editor = signInPageContributor($draft);

    // The editor's Restore button is hidden exactly when this is true.
    expect(PageReviewGuard::requiresReview($editor, $draft->refresh()))->toBeFalse()
        ->and(PageReviewGuard::requiresReview($editor, $live->refresh()))->toBeTrue();
});

it('keeps saving a never-published draft for an editor who cannot publish when edits can be staged', function (): void {
    $handler = bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    signInPageContributor($page);

    expect($page->publishVisibilityState()->name)->toBe('draft');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->fillForm(['name' => 'Draft saved'])
        ->callAction('saveDraft')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Draft saved')
        ->and($handler->staged)->toBe([]);
});

it('keeps saving a live page for an editor who can publish it when edits can be staged', function (): void {
    $handler = bindReviewStagingHandler();
    test()->actingAsAdmin();
    $page = livePageForReviewGuard();

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->fillForm(['name' => 'Published at once'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Published at once')
        ->and($handler->staged)->toBe([]);
});

it('lets an editor who can publish take a live page down, keep it past expiry, change its addresses and restore versions when edits can be staged', function (): void {
    bindReviewStagingHandler();
    test()->actingAsAdmin();
    $admin = auth()->user();
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);

    $urls = new UrlsRelationManager;
    $urls->ownerRecord = $page;
    $urls->pageClass = EditPage::class;

    expect($urls->isReadOnly())->toBeFalse()
        ->and(resolve(EventSourcedRestoreAccess::class)->allowsRestore($page))->toBeTrue();

    expect(CancelScheduledRecordUnpublishAction::run($page, $admin)->skipped)->toBeFalse()
        ->and($page->refresh()->visible_until)->toBeNull();

    expect(RevertRecordToDraftAction::run($page->refresh(), $admin)->outcome)->toBe(PublicationTransitionOutcome::Changed)
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('draft');
});

it('treats a staged copy as the review itself, not as the page visitors see', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $editor = signInPageContributor($page);
    $copy = $page->replicate();
    $copy->setRawAttributes([...$copy->getAttributes(), 'workspace_id' => 7]);

    expect(PageReviewGuard::isStagedCopy($copy))->toBeTrue()
        ->and(PageReviewGuard::requiresReview($editor, $copy))->toBeFalse()
        ->and(PageReviewGuard::requiresReview($editor, $copy, includingStagedCopies: true))->toBeTrue()
        ->and(PageReviewGuard::requiresReview($editor, $page))->toBeTrue();
});

it('guards the page visitors see, but not one taken off the site, when the installed handler cannot stage edits for review', function (): void {
    app()->instance(PageReviewGuard::HANDLER, new class {});
    $page = livePageForReviewGuard();
    $takenDown = livePageForReviewGuard(['visible_until' => now()->subDay()]);
    $editor = signInPageContributor($page);

    expect(PageReviewGuard::handler())->toBeNull()
        ->and(PageReviewGuard::requiresReview($editor, $page))->toBeTrue()
        ->and(PageReviewGuard::requiresReview($editor, $takenDown))->toBeFalse();

    bindReviewStagingHandler();

    expect(PageReviewGuard::requiresReview($editor, $takenDown))->toBeTrue();
});

/**
 * The Pages list, and the agent tools, reach a page without the editor: each must ask the same
 * question as the editor does. Without that, an editor who cannot publish takes a live page down
 * from the list (delete, restore, force delete, move) or rewrites it through an agent, with no
 * review.
 *
 * @return list<string>
 */
function listWriteAffixes(): array
{
    return ['delete', 'delete_any', 'restore', 'restore_any', 'force_delete', 'force_delete_any'];
}

it('hides row delete and refuses bulk delete of a live page from an editor whose changes need review', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page, listWriteAffixes());

    Livewire::test(ListPages::class)
        ->assertTableActionHidden('delete', $page)
        ->callTableBulkAction('delete', [$page]);

    expect($page->fresh()?->trashed())->toBeFalse()
        ->and(Gate::allows('delete', $page))->toBeFalse();
});

it('still lets that editor delete a page nobody has published', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    signInPageContributor($page, listWriteAffixes());

    expect($page->publishVisibilityState()->name)->toBe('draft');

    Livewire::test(ListPages::class)->callTableBulkAction('delete', [$page]);

    expect($page->fresh()?->trashed())->toBeTrue();
});

it('refuses deleting a live page from the list when nothing can stage their edits either', function (): void {
    $page = livePageForReviewGuard();
    signInPageContributor($page, listWriteAffixes());

    Livewire::test(ListPages::class)->callTableBulkAction('delete', [$page]);

    expect($page->fresh()?->trashed())->toBeFalse();
});

it('refuses bulk restore and force delete of a page that was live from an editor whose changes need review', function (string $action): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $page->delete();
    signInPageContributor($page, listWriteAffixes());

    Livewire::test(ListPages::class)
        ->filterTable('trashed', true)
        ->callTableBulkAction($action, [$page]);

    expect(Page::withTrashed()->find($page->id)?->trashed())->toBeTrue();
})->with(['restore', 'forceDelete']);

it('skips a live page when an editor whose changes need review moves it, and moves it for a publisher', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $parent = livePageForReviewGuard(['site_id' => $page->site_id]);
    $editor = signInPageContributor($page);

    $result = BulkMovePagesAction::run(new Collection([$page]), $parent, $editor);

    expect($result['moved'])->toBe(0)
        ->and($result['skipped_pages'][0]['reason'])->toBe('needs_review')
        ->and($page->fresh()?->parent_id)->toBe($page->parent_id);

    $publisher = test()->createUserWithPermission([
        reviewGuardPermission('view_any'),
        reviewGuardPermission('view'),
        reviewGuardPermission('update'),
        CapellPermission::PublishPage->name(),
    ]);
    $publisher->assignedSiteIds = collect([(int) $page->site_id]);

    test()->actingAs($publisher);

    expect(BulkMovePagesAction::run(new Collection([$page]), $parent, $publisher)['moved'])->toBe(1);
});

it('refuses an agent write onto a live page from an editor whose changes need review, and allows it for a publisher', function (string $tool, array $payload): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    if (str_contains($tool, 'properties')) {
        $set = PropertySet::factory()->create(['key' => 'test.review.guard', 'name' => 'Catalogue', 'owner_package' => null]);
        PropertyDefinition::factory()->create(['property_set_id' => $set->id, 'key' => 'sku', 'type' => PropertyType::Text]);
        BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $set->id]);
    }

    $service = new AgentAdminToolInvocationService(new AgentAdminToolRegistry, new AgentAdminConfirmationStore);
    $invoke = fn (User $user): AgentAdminToolResultData => $service->invoke($tool, ['page_id' => $page->id, ...$payload], $user, $page->site_id, null, 'agent-session');

    $editor = signInPageContributor($page);

    expect(fn (): AgentAdminToolResultData => $invoke($editor))->toThrow(AuthorizationException::class);

    $publisher = test()->createUserWithPermission([
        reviewGuardPermission('view_any'),
        reviewGuardPermission('view'),
        reviewGuardPermission('update'),
        CapellPermission::PublishPage->name(),
    ]);
    $publisher->assignedSiteIds = collect([(int) $page->site_id]);

    expect($invoke($publisher)->mode)->toBe('confirmation_required');
})->with([
    'term write' => ['admin.page.terms.write', ['term_ids' => []]],
    'property write' => ['admin.page.properties.write', ['property_key' => 'sku', 'value' => 'ABC-1234']],
]);

// Catches: deleting or moving a never-published parent taking its live children with it, because the delete and
// move checks only looked at the page acted on and a draft parent has nothing to review.
it('refuses deleting or moving a draft parent that has a live page beneath it, for an editor whose changes need review', function (): void {
    bindReviewStagingHandler();
    $parent = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $liveChild = livePageForReviewGuard(['site_id' => $parent->site_id]);
    $liveChild->appendToNode($parent)->save();
    $newParent = livePageForReviewGuard(['site_id' => $parent->site_id, 'visible_from' => PublishSentinel::draftValue()]);
    $editor = signInPageContributor($parent, listWriteAffixes());

    expect($parent->refresh()->publishVisibilityState()->name)->toBe('draft')
        ->and($liveChild->refresh()->publishVisibilityState()->name)->toBe('published');

    Livewire::test(ListPages::class)->callTableBulkAction('delete', [$parent]);
    $moved = BulkMovePagesAction::run(new Collection([$parent->refresh()]), $newParent, $editor);

    expect($parent->fresh()?->trashed())->toBeFalse()
        ->and($liveChild->fresh()?->trashed())->toBeFalse()
        ->and(Gate::allows('delete', $parent))->toBeFalse()
        ->and($moved['moved'])->toBe(0)
        ->and($moved['skipped_pages'][0]['reason'])->toBe('needs_review');
});

it('still lets that editor delete or move a draft parent whose pages beneath it are drafts too', function (): void {
    bindReviewStagingHandler();
    $parent = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $draftChild = livePageForReviewGuard(['site_id' => $parent->site_id, 'visible_from' => PublishSentinel::draftValue()]);
    $draftChild->appendToNode($parent)->save();
    $newParent = livePageForReviewGuard(['site_id' => $parent->site_id, 'visible_from' => PublishSentinel::draftValue()]);
    $editor = signInPageContributor($parent, listWriteAffixes());

    expect(BulkMovePagesAction::run(new Collection([$parent->refresh()]), $newParent, $editor)['moved'])->toBe(1);

    Livewire::test(ListPages::class)->callTableBulkAction('delete', [$parent]);

    expect($parent->fresh()?->trashed())->toBeTrue();
});

/**
 * @return array{0: Page, 1: Page, 2: Page}
 */
function draftParentWithLiveChild(): array
{
    $parent = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $child = livePageForReviewGuard(['site_id' => $parent->site_id]);
    $child->appendToNode($parent)->save();
    $newParent = livePageForReviewGuard(['site_id' => $parent->site_id, 'visible_from' => PublishSentinel::draftValue()]);

    return [$parent->refresh(), $child->refresh(), $newParent];
}

function editPageTranslationKey(Testable $component): string
{
    return (string) array_key_first((array) $component->get('data.translations'));
}

// Catches: a never-published parent being edited through the page editor (new slug or new parent) rewriting the
// addresses of the live pages beneath it, because the save only asked about the page being edited.
it('refuses a new slug or parent for a never-published page while a live page sits beneath it', function (string $change): void {
    bindReviewStagingHandler();
    [$parent, $child, $newParent] = draftParentWithLiveChild();
    $childUrls = $child->pageUrls()->pluck('url', 'id')->all();
    $parentUrls = $parent->pageUrls()->pluck('url', 'id')->all();
    expect($childUrls)->not->toBeEmpty();
    signInPageContributor($parent);

    $component = Livewire::test(EditPage::class, ['record' => $parent->getRouteKey()]);

    if ($change === 'slug') {
        $component->set('data.translations.' . editPageTranslationKey($component) . '.meta.slug', 'renamed-parent');
    } else {
        $component->set('data.parent_id', $newParent->getKey());
    }

    $component->call('save');

    expect($child->pageUrls()->pluck('url', 'id')->all())->toBe($childUrls)
        ->and($parent->pageUrls()->pluck('url', 'id')->all())->toBe($parentUrls)
        ->and($parent->fresh()?->parent_id)->toBe($parent->parent_id);
})->with(['slug', 'parent']);

it('still lets that editor give a never-published page a new slug when only drafts sit beneath it', function (): void {
    bindReviewStagingHandler();
    $parent = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $draftChild = livePageForReviewGuard(['site_id' => $parent->site_id, 'visible_from' => PublishSentinel::draftValue()]);
    $draftChild->appendToNode($parent)->save();
    signInPageContributor($parent);

    $component = Livewire::test(EditPage::class, ['record' => $parent->getRouteKey()]);
    $component->set('data.translations.' . editPageTranslationKey($component) . '.meta.slug', 'renamed-parent')->call('save');

    expect($parent->pageUrls()->pluck('url')->all())->toContain('/renamed-parent');
});

it('lets a publisher give a never-published page a new slug and carries the live page beneath it with it', function (): void {
    bindReviewStagingHandler();
    [$parent, $child] = draftParentWithLiveChild();
    test()->actingAsAdmin();

    $component = Livewire::test(EditPage::class, ['record' => $parent->getRouteKey()]);
    $component->set('data.translations.' . editPageTranslationKey($component) . '.meta.slug', 'renamed-parent')->call('save');

    expect($child->pageUrls()->pluck('url')->implode(','))->toContain('/renamed-parent/');
});

// Catches: an address rewrite reached some way other than the editor save or the move check (an agent tool, an
// action, a future form) still changing a live page's address, because only those entry points asked the guard.
it('refuses, and rolls back, an address rewrite that would change a live page for an editor whose changes need review', function (): void {
    bindReviewStagingHandler();
    [$parent, $child] = draftParentWithLiveChild();
    $childUrls = $child->pageUrls()->pluck('url', 'id')->all();
    $parentUrls = $parent->pageUrls()->pluck('url', 'id')->all();
    $translation = $parent->translations()->firstOrFail();
    signInPageContributor($parent);

    // The slug is written without the entry-point checks, as a route that does not know about the guard would.
    Translation::withoutEvents(fn (): bool => $translation->forceFill(['meta' => [...($translation->meta ?? []), 'slug' => 'renamed-parent']])->save());

    expect(fn (): mixed => SetupPageUrlsAction::run($parent->refresh()))->toThrow(AuthorizationException::class)
        ->and($child->pageUrls()->pluck('url', 'id')->all())->toBe($childUrls)
        ->and($parent->pageUrls()->pluck('url', 'id')->all())->toBe($parentUrls);

    auth()->logout();
    SetupPageUrlsAction::run($parent->refresh());

    expect($child->pageUrls()->pluck('url')->implode(','))->toContain('/renamed-parent/');
});

// Catches: deleting a never-published parent through the model (not the Pages list) taking its live child down.
it('refuses deleting a never-published page through the model while a live page sits beneath it', function (): void {
    bindReviewStagingHandler();
    [$parent, $child] = draftParentWithLiveChild();
    signInPageContributor($parent);

    expect(fn (): ?bool => $parent->delete())->toThrow(AuthorizationException::class)
        ->and(fn (): ?bool => $child->delete())->toThrow(AuthorizationException::class)
        ->and($parent->fresh()?->trashed())->toBeFalse()
        ->and($child->fresh()?->trashed())->toBeFalse();

    auth()->logout();
    $parent->delete();

    expect($parent->fresh()?->trashed())->toBeTrue();
});

// Catches: the descendant check walking the whole subtree with a permission check per page on every Pages list row.
it("checks a page's subtree in the same number of queries however many pages sit beneath it", function (): void {
    bindReviewStagingHandler();
    $parent = livePageForReviewGuard(['visible_from' => PublishSentinel::draftValue()]);
    $editor = signInPageContributor($parent);
    $subtreeQueries = function (Authenticatable $actor) use ($parent): array {
        $sql = [];
        $listener = static function (QueryExecuted $query) use (&$sql): void {
            if (str_contains($query->sql, 'visible_from')) {
                $sql[] = $query->sql;
            }
        };
        DB::listen($listener);
        PageReviewGuard::requiresReviewIncludingDescendants($actor, $parent->refresh());

        return $sql;
    };
    $addLiveChildren = function (int $count) use ($parent, $editor): void {
        auth()->logout();

        for ($created = 0; $created < $count; $created++) {
            livePageForReviewGuard(['site_id' => $parent->site_id])->appendToNode($parent)->save();
        }

        test()->actingAs($editor);
    };

    $addLiveChildren(2);
    $few = $subtreeQueries($editor);
    $addLiveChildren(8);
    $many = $subtreeQueries($editor);

    expect($few)->not->toBeEmpty()
        ->and($many)->toHaveCount(count($few));

    // Someone who may publish the page itself is not asked about its subtree at all.
    test()->actingAsAdmin();
    $publisher = auth()->user();
    assert($publisher instanceof Authenticatable);

    expect($subtreeQueries($publisher))->toBe([]);
});

function recordPageActivity(Page $page, string $description): int
{
    $activity = activity()->performedOn($page)->event('updated')->log($description);
    assert($activity instanceof Model);

    return (int) $activity->getKey();
}

function revertPageActivity(Page $page, int $activityId): ActivityRevertResultData
{
    return resolve(EventSourcedActivityRevertHandler::class)->revert(new ActivityRevertSelectionData(
        activityId: $activityId,
        selectedPaths: [],
        beforeValues: [],
        actorId: null,
        subjectMorphType: $page->getMorphClass(),
        subjectClass: Page::class,
        subjectId: $page->getKey(),
        stableIdentifier: null,
        workspaceId: null,
    ));
}

/** The version of the page as it was last saved. */
function latestPageVersion(Page $page): int
{
    return (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version');
}

/** Brings a version back the way History does, and says whether the page took it. */
function restorePageVersion(Page $page, int $version, bool $restoreAddress = false): bool
{
    try {
        ApplyRollbackAction::run($page, $version, acceptPartial: true, restoreAddress: $restoreAddress);
    } catch (RollbackBlocked) {
        return false;
    }

    return true;
}

// Catches: restoring an earlier version putting a page back on the web, because the restore writes the saved dates
// with model events off and only asked about the page as it is now (a draft), not the version being restored.
it('refuses restoring a live version of a page a publisher returned to draft, for an editor who cannot publish', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    $page->load(['translations', 'pageUrls']);
    $page->save();
    $this->travel(1)->minutes();
    $activityId = recordPageActivity($page, 'live version');
    $liveVersion = latestPageVersion($page);
    $this->travel(1)->minutes();
    test()->actingAsAdmin();
    $page->refresh()->forceFill(['visible_from' => PublishSentinel::draftValue()])->save();
    $this->travel(1)->minutes();
    signInPageContributor($page);

    expect($activityId)->toBeGreaterThan(0)
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('draft');

    expect(restorePageVersion($page, $liveVersion))->toBeFalse()
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('draft');

    // A publisher may put it back, in History: Revert would undo what was saved after the entry unseen.
    test()->actingAsAdmin();

    expect(revertPageActivity($page->refresh(), $activityId)->messageKey)->toBe('capell-admin::event-sourcing.revert_changed_since')
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('draft')
        ->and(restorePageVersion($page, $liveVersion))->toBeTrue()
        ->and($page->refresh()->publishVisibilityState()->name)->toBe('published');
});

// Catches: restoring an earlier version bringing back an old slug on a never-published parent, which then moves its
// live child the next time anything rewrites addresses, because the restore wrote it without asking the guard.
it('refuses restoring an earlier slug of a never-published page while a live page sits beneath it', function (): void {
    bindReviewStagingHandler();
    [$parent, $child] = draftParentWithLiveChild();
    $parent->load(['translations', 'pageUrls']);
    $parent->save();
    $this->travel(1)->minutes();
    $activityId = recordPageActivity($parent, 'original slug');
    $originalVersion = latestPageVersion($parent);
    $this->travel(1)->minutes();
    test()->actingAsAdmin();
    $translation = $parent->translations()->firstOrFail();
    $original = $translation->slug;
    $translation->forceFill(['meta' => [...($translation->meta ?? []), 'slug' => 'renamed-parent']])->save();
    $parent->refresh()->save();
    $this->travel(1)->minutes();
    $childUrls = $child->pageUrls()->whereNull('type')->pluck('url')->all();
    signInPageContributor($parent);

    expect($activityId)->toBeGreaterThan(0)
        ->and($childUrls)->each->toContain('/renamed-parent/');

    expect(restorePageVersion($parent->refresh(), $originalVersion, restoreAddress: true))->toBeFalse()
        ->and($parent->translations()->firstOrFail()->slug)->toBe('renamed-parent');

    auth()->logout();
    SetupPageUrlsAction::run($child->refresh());

    expect($child->pageUrls()->whereNull('type')->pluck('url')->all())->toBe($childUrls);

    // A publisher may restore it, and the live child follows.
    test()->actingAsAdmin();

    expect(revertPageActivity($parent->refresh(), $activityId)->messageKey)->toBe('capell-admin::event-sourcing.revert_changed_since')
        ->and($parent->translations()->firstOrFail()->slug)->toBe('renamed-parent')
        ->and(restorePageVersion($parent->refresh(), $originalVersion, restoreAddress: true))->toBeTrue()
        ->and($parent->translations()->firstOrFail()->slug)->toBe($original);
});

/**
 * A contributor who may create pages (and replicate them) but not publish.
 */
function signInPageCreator(Site $site): User
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = collect(['view_any', 'view', 'create', 'update', 'replicate'])
        ->map(fn (string $affix): string => reviewGuardPermission($affix))
        ->all();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $creator = test()->createUserWithPermission($permissions);
    $creator->assignedSiteIds = collect([(int) $site->getKey()]);

    test()->actingAs($creator);

    return $creator;
}

function creatorSite(): Site
{
    $language = Language::factory()->createOne();

    return Site::factory()->recycle($language)->withTranslations()->createOne();
}

function createPageFromCreateForm(Site $site, Blueprint $blueprint, string $name, string $method = 'create'): void
{
    $language = $site->language;

    Livewire::test(CreatePage::class)
        ->assertSuccessful()
        ->set('data.translations', [])
        ->fillForm([
            'name' => $name,
            'blueprint_id' => $blueprint->getKey(),
            'layout_id' => Layout::factory()->site($site)->createOne()->getKey(),
            'translations' => [
                (string) Str::uuid() => ['language_id' => $language->getKey(), 'title' => $name],
            ],
        ])
        ->call($method)
        ->assertHasNoFormErrors();
}

it('saves a new page as a draft, and does not offer Publish, for a creator who cannot publish', function (bool $handler): void {
    if ($handler) {
        bindReviewStagingHandler();
    }

    $site = creatorSite();
    $blueprint = Blueprint::factory()->page()->createOne();
    signInPageCreator($site);

    Livewire::test(CreatePage::class)
        ->assertActionDoesNotExist('create')
        ->assertActionVisible('createAsDraft');
    createPageFromCreateForm($site, $blueprint, 'Contributor page');

    expect(Page::query()->where('name', 'Contributor page')->firstOrFail()->publishVisibilityState())
        ->toBe(PublishVisibilityStateEnum::draft);
})->with(['with staging' => [true], 'without staging' => [false]]);

it('still publishes a new page on creation for a publisher', function (bool $handler): void {
    if ($handler) {
        bindReviewStagingHandler();
    }

    $site = creatorSite();
    $blueprint = Blueprint::factory()->page()->createOne();
    signInPageCreator($site)->givePermissionTo(CapellPermission::PublishPage->name());

    Livewire::test(CreatePage::class)->assertSee('Publish');
    createPageFromCreateForm($site, $blueprint, 'Published page');

    expect(Page::query()->where('name', 'Published page')->firstOrFail()->publishVisibilityState())
        ->not->toBe(PublishVisibilityStateEnum::draft);
})->with([
    'with staging' => [true],
    'without staging' => [false],
]);

it('makes a copy of a live page a draft for a creator who cannot publish when edits can be staged', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageCreator($page->site);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(HeaderReplicatePageAction::class, ['name' => 'Copy of live page'])
        ->assertNotified(__('capell-admin::message.replicate_success_draft'));

    expect(Page::query()->where('name', 'Copy of live page')->firstOrFail()->publishVisibilityState())
        ->toBe(PublishVisibilityStateEnum::draft)
        ->and($page->refresh()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::draft);
});

it('refuses creating a live page through the model for a creator whose changes need review', function (): void {
    bindReviewStagingHandler();
    $site = creatorSite();
    signInPageCreator($site);

    expect(fn (): Page => Page::factory()->site($site)->createOne(['name' => 'Straight to live', 'visible_from' => now()->subMinute()]))
        ->toThrow(AuthorizationException::class);

    $draft = Page::factory()->site($site)->createOne(['name' => 'Draft is fine', 'visible_from' => PublishSentinel::draftValue()]);

    expect(Page::query()->where('name', 'Straight to live')->exists())->toBeFalse()
        ->and($draft->exists)->toBeTrue();
});

it('keeps the dates of a page a creator makes inside an open workspace, which goes live only with the workspace', function (): void {
    bindReviewStagingHandler(workspaceOpen: true);
    $page = livePageForReviewGuard();
    $site = $page->site;
    $blueprint = Blueprint::factory()->page()->createOne();
    signInPageCreator($site);

    Livewire::test(CreatePage::class)->assertSee('Publish');
    createPageFromCreateForm($site, $blueprint, 'Workspace page');

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->callAction(HeaderReplicatePageAction::class, ['name' => 'Workspace copy']);

    $created = Page::factory()->site($site)->createOne(['name' => 'Workspace model page', 'visible_from' => now()->subMinute()]);

    expect(Page::query()->where('name', 'Workspace page')->firstOrFail()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::draft)
        ->and(Page::query()->where('name', 'Workspace copy')->firstOrFail()->publishVisibilityState())->not->toBe(PublishVisibilityStateEnum::draft)
        ->and($created->exists)->toBeTrue();
});

it('asks who may publish a page only a few times to draw its editor, and asks again afterwards', function (): void {
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $asked = 0;
    $mayPublish = true;
    Gate::before(function (Authenticatable $user, string $ability) use (&$asked, &$mayPublish): ?bool {
        if ($ability !== 'publish') {
            return null;
        }

        $asked++;

        return $mayPublish;
    });

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->assertOk();

    expect($asked)->toBeLessThanOrEqual(30)
        ->and($editor->instance()->editsNeedReview())->toBeFalse();

    $mayPublish = false;

    expect($editor->instance()->editsNeedReview())->toBeTrue();
});

it('refuses a save by somebody who lost the right to publish after opening the page', function (): void {
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $name = $page->name;
    $mayPublish = true;
    Gate::before(function (Authenticatable $user, string $ability) use (&$mayPublish): ?bool {
        return $ability === 'publish' ? $mayPublish : null;
    });

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->fillForm(['name' => 'Not allowed any more']);

    $mayPublish = false;

    $editor->call('save')
        ->assertNotified(__('capell-admin::message.page_changes_need_review'))
        ->assertActionHidden('save');

    expect($page->refresh()->name)->toBe($name);
});
