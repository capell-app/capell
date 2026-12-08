<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Pages\BulkCancelScheduleAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('page');

/**
 * Stands in for an installed handler that stages edits for review, such as
 * Publishing Studio's, and records what the editor asked it to do.
 */
function bindReviewStagingHandler(): object
{
    $handler = new class
    {
        /** @var list<bool> */
        public array $staged = [];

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

it('saves a live page straight away for an editor who cannot publish when nothing can stage their edits', function (): void {
    $page = livePageForReviewGuard();
    signInPageContributor($page);

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionVisible('save')
        ->fillForm(['name' => 'Saved straight away'])
        ->callAction('save')
        ->assertHasNoFormErrors();

    expect($page->refresh()->name)->toBe('Saved straight away');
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

it('guards nothing when the installed handler cannot stage edits for review', function (): void {
    app()->instance(PageReviewGuard::HANDLER, new class {});
    $page = livePageForReviewGuard();
    $editor = signInPageContributor($page);

    expect(PageReviewGuard::handler())->toBeNull()
        ->and(PageReviewGuard::requiresReview($editor, $page))->toBeFalse();
});
