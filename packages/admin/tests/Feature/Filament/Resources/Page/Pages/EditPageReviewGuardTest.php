<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\UrlsRelationManager;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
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
function signInPageContributor(Page $page): User
{
    Permission::findOrCreate(CapellPermission::PublishPage->name());
    $permissions = [
        ...collect(['view_any', 'view', 'update'])->map(fn (string $affix): string => reviewGuardPermission($affix))->all(),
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

it('refuses every save onto a live page from an editor who cannot publish when their edits can be staged', function (): void {
    $handler = bindReviewStagingHandler();
    $page = livePageForReviewGuard();
    signInPageContributor($page);
    $name = $page->name;
    $structure = $page->getAttributes()['content_structure_override'] ?? null;

    Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->assertActionHidden('save')
        ->assertActionVisible('saveDraft')
        ->assertActionHidden('delete')
        ->fillForm(['name' => 'Not reviewed'])
        ->call('save')
        ->assertNotified(__('capell-admin::message.page_changes_need_review'))
        ->call('saveFormOnly')
        ->dispatch('page-type-content-structure-updated', contentStructure: 'html')
        ->callAction('saveDraft');

    expect($page->refresh()->name)->toBe($name)
        ->and($page->getAttributes()['content_structure_override'] ?? null)->toBe($structure)
        ->and($handler->staged)->toBe([false]);
});

it('stops an editor whose changes go to review from taking a live page down, keeping it past its expiry, changing its addresses or restoring a version', function (): void {
    bindReviewStagingHandler();
    $page = livePageForReviewGuard(['visible_until' => now()->addWeek()]);
    $editor = signInPageContributor($page);
    $visibleUntil = $page->visible_until?->toDateTimeString();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->assertActionHidden('revertToDraft')
        ->assertActionHidden('cancelScheduledUnpublish');

    rescue(fn (): mixed => RevertRecordToDraftAction::run($page, $editor), report: false);
    $cancelled = CancelScheduledRecordUnpublishAction::run($page->refresh(), $editor);

    $urls = new UrlsRelationManager;
    $urls->ownerRecord = $page;
    $urls->pageClass = EditPage::class;

    expect($page->refresh()->publishVisibilityState()->name)->not->toBe('draft')
        ->and($page->visible_from)->not->toBeNull()
        ->and($page->visible_until?->toDateTimeString())->toBe($visibleUntil)
        ->and($cancelled->skipped)->toBeTrue()
        ->and($urls->isReadOnly())->toBeTrue()
        ->and(resolve(EventSourcedRestoreAccess::class)->allows($page))->toBeTrue()
        ->and(resolve(EventSourcedRestoreAccess::class)->allowsRestore($page))->toBeFalse();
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
