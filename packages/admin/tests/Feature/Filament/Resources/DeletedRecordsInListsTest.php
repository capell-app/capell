<?php

declare(strict_types=1);
use Capell\Admin\Actions\CanRestorePageCascadeAction;
use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Filament\Actions\RestorePageAction;
use Capell\Admin\Filament\Actions\RestoreRecordAction;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\DeletionBatchRecord;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('page', 'media');

function deletedIn(string $list): Testable
{
    return Livewire::test($list)->filterTable('trashed', false);
}

/** @return class-string */
function listOf(Model $record): string
{
    return match (true) {
        $record instanceof Page => ListPages::class,
        $record instanceof Layout => ListLayouts::class,
        $record instanceof Site => ListSites::class,
        default => ListMedia::class,
    };
}

function restoreInList(Model $record): Testable
{
    return deletedIn(listOf($record))->callAction(TestAction::make('restore')->table($record));
}

/** @param  list<string>  $permissions */
function actOnSite(Site $site, array $permissions): User
{
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $site->getKey()]);
    $actor->givePermissionTo(array_map(static fn (string $name): string => Permission::findOrCreate($name, 'web')->name, $permissions));

    test()->actingAs($actor);

    return $actor;
}

function deletedOn(Site $site, string $kind): Page|CapellMedia|Layout
{
    $record = match ($kind) {
        'page' => Page::factory()->site($site)->createOne(),
        'media' => CapellMedia::factory()->model(Page::factory()->site($site)->createOne())->createOne(),
        default => Layout::factory()->createOne(['site_id' => $site->id]),
    };
    $record->delete();

    return $record;
}

beforeEach(function (): void {
    test()->actingAsAdmin();

    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

it('opens the deleted pages from an old bookmark', function (): void {
    $panel = Filament::getCurrentOrDefaultPanel() ?? throw new LogicException('The admin panel is missing.');
    $address = $panel->getUrl() . '/recently-deleted';
    $deleted = PageResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]);

    test()->get($address)->assertRedirect($deleted);
    test()->get($deleted)->assertOk();

    auth()->logout();
    test()->get($address)->assertRedirect($panel->getLoginUrl());
});

it('restores a deleted record from its row, with everything it had', function (string $kind): void {
    $site = Site::factory()->createOne();
    $containers = [['key' => 'main', 'name' => 'Main', 'widgets' => []]];
    $record = $kind === 'layout' ? Layout::factory()->createOne(['site_id' => $site->id, 'containers' => $containers]) : deletedOn($site, $kind);
    $record->delete();

    restoreInList($record)->assertNotified();

    $restored = $record->fresh();
    expect($restored->trashed())->toBeFalse();
    if ($restored instanceof Layout) {
        expect($restored->containers)->toBe($containers);
    }
})->with(['page', 'media', 'layout']);

it('restores several deleted photos at once', function (): void {
    $site = Site::factory()->createOne();
    $photos = [deletedOn($site, 'media'), deletedOn($site, 'media')];

    deletedIn(ListMedia::class)->selectTableRecords($photos)->callAction(TestAction::make('restore')->table()->bulk());

    expect(CapellMedia::query()->whereKey([$photos[0]->id, $photos[1]->id])->count())->toBe(2);
});

it('does not offer to edit a deleted photo, whose page would not open', function (): void {
    $photo = deletedOn(Site::factory()->createOne(), 'media');

    deletedIn(ListMedia::class)
        ->assertActionHidden(TestAction::make('edit')->table($photo))
        ->assertDontSee(MediaResource::getUrl('edit', ['record' => $photo]), escape: false);
});

it('keeps deleted pages short, so Restore fits on a phone, and does not call their address missing', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $page->delete();

    deletedIn(ListPages::class)
        ->assertCanSeeTableRecords([$page])
        ->assertTableColumnHidden('publish_status')
        ->assertTableColumnHidden('updated_at')
        ->assertTableColumnVisible('deleted_at')
        ->assertDontSee('data-page-summary-health', escape: false);

    Livewire::test(ListPages::class)
        ->assertTableColumnVisible('publish_status')
        ->assertTableColumnVisible('updated_at');
});

it('permanently deletes a deleted record from its row', function (string $kind): void {
    $record = deletedOn(Site::factory()->createOne(), $kind);

    deletedIn(listOf($record))->callAction(TestAction::make('forceDelete')->table($record))->assertNotified();

    expect($record->newQueryWithoutScopes()->whereKey($record->getKey())->exists())->toBeFalse();
})->with(['page', 'media', 'layout']);

it('refuses permanent deletion of a protected page', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['admin' => ['deletable' => false]]);
    $page = Page::factory()->type($blueprint)->createOne();
    $page->delete();

    deletedIn(ListPages::class)->callAction(TestAction::make('forceDelete')->table($page));

    expect(Page::withTrashed()->find($page->getKey()))->not->toBeNull();
});

it('shows only deleted records of the sites a person works on', function (string $kind, string $subject): void {
    $own = Site::factory()->createOne();
    $record = deletedOn($own, $kind);
    $foreign = deletedOn(Site::factory()->createOne(), $kind);
    actOnSite($own, ['View:' . $subject, 'Restore:' . $subject, 'ForceDelete:' . $subject, 'Update:Page']);

    // The row actions only take a record the list shows, so another site's record is out of reach.
    deletedIn(listOf($record))->assertCanSeeTableRecords([$record])->assertCanNotSeeTableRecords([$foreign])
        ->callAction(TestAction::make('restore')->table($record));

    expect($record->refresh()->trashed())->toBeFalse()
        ->and($foreign->refresh()->trashed())->toBeTrue();
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']]);

it('offers restore and permanent delete only to people who may do each', /** @param  list<string>  $abilities */ function (string $kind, string $subject, array $abilities): void {
    $site = Site::factory()->createOne();
    $record = deletedOn($site, $kind);
    actOnSite($site, ['View:' . $subject, 'Update:Page', ...array_values(array_map(static fn (string $ability): string => $ability . ':' . $subject, $abilities))]);

    $list = deletedIn(listOf($record))->assertCanSeeTableRecords([$record]);

    foreach (['restore' => 'Restore', 'forceDelete' => 'ForceDelete'] as $action => $ability) {
        in_array($ability, $abilities, true)
            ? $list->assertActionVisible(TestAction::make($action)->table($record))
            : $list->assertActionHidden(TestAction::make($action)->table($record));
    }
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']])->with(['neither' => [[]], 'restore' => [['Restore']], 'both' => [['Restore', 'ForceDelete']]]);

it('lets each default role restore exactly what it could before', function (RoleTemplate $role, bool $pages): void {
    $site = Site::factory()->createOne();
    $page = deletedOn($site, 'page');
    $photo = deletedOn($site, 'media');
    actOnSite($site, resolve(RoleTemplatePermissions::class)->permissionsFor($role));

    $list = deletedIn(ListPages::class);
    $pages ? $list->assertActionVisible(TestAction::make('restore')->table($page)) : $list->assertActionHidden(TestAction::make('restore')->table($page));
    $list->assertActionHidden(TestAction::make('forceDelete')->table($page));
    deletedIn(ListMedia::class)
        ->assertActionHidden(TestAction::make('restore')->table($photo))
        ->assertActionHidden(TestAction::make('forceDelete')->table($photo));
})->with([
    'Author' => [RoleTemplate::Author, false],
    'Editor' => [RoleTemplate::Editor, true],
    'Administrator' => [RoleTemplate::Administrator, true],
]);

it('restores nothing when access ends while the question is open', function (string $kind, string $subject): void {
    $site = Site::factory()->createOne();
    $record = deletedOn($site, $kind);
    $actor = actOnSite($site, ['View:' . $subject, 'Restore:' . $subject, 'Update:Page']);
    $list = deletedIn(listOf($record))->mountAction(TestAction::make('restore')->table($record));

    $actor->revokePermissionTo('Restore:' . $subject);
    $list->callMountedAction();

    expect($record->refresh()->trashed())->toBeTrue();
})->with([['page', 'Page'], ['media', 'Media'], ['layout', 'Layout']]);

it('tells the second of two people that nothing was left to restore', function (string $kind): void {
    $record = deletedOn(Site::factory()->createOne(), $kind);
    $action = $record instanceof Page ? RestorePageAction::make() : RestoreRecordAction::make();
    $stale = $record->newQueryWithoutScopes()->whereKey($record->getKey())->firstOrFail();
    $record->restore();

    expect($action->record($stale)->process(null, ['record' => $stale]))->toBeFalse();
})->with(['page', 'media', 'layout']);

it('names the address in the way when another page took it, and restores nothing', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne();
    $language = Language::factory()->english()->createOne();
    PageUrl::factory()->page($child)->site($child->site)->language($language)->createOne(['url' => '/child-collision']);
    $parent->refresh()->delete();
    $replacement = Page::factory()->site($parent->site)->createOne();
    PageUrl::factory()->page($replacement)->site($replacement->site)->language($language)->createOne(['url' => '/child-collision']);

    restoreInList($parent);
    $message = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($message->getTitle())->toBe('Not restored: another page uses this address now')
        ->and($message->getBody())->toContain('/child-collision')
        ->and($parent->fresh()->trashed())->toBeTrue()
        ->and($child->fresh()->trashed())->toBeTrue()
        ->and(DeletionBatchRecord::query()->where('model_type', Page::class)->whereIn('model_id', [$parent->id, $child->id])->count())->toBe(2)
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('links to the deleted records in the message after a delete', function (string $kind, Closure $delete, string $resource): void {
    $record = match ($kind) {
        'page' => Page::factory()->withTranslations()->createOne(),
        'media' => CapellMedia::factory()->model(Site::factory()->createOne())->createOne(['collection_name' => 'uploads']),
        'layout' => Layout::factory()->createOne(),
        default => Site::factory()->withTranslations()->createOne(),
    };

    $delete($record);
    $message = FilamentNotificationSnapshots::pull()->firstOrFail(fn (Notification $message): bool => $message->getActions() !== []);
    $link = collect($message->getActions())->whereInstanceOf(Action::class)->sole();

    expect($record->fresh()->trashed())->toBeTrue()
        ->and($message->getBody())->toContain('You can bring it back.')
        ->and($link->getUrl())->toBe($resource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]));
})->with([
    'a page, in the list' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page)), PageResource::class],
    'pages, in the list' => ['page', fn (Page $page) => Livewire::test(ListPages::class)->selectTableRecords([$page->id])->callAction(TestAction::make('delete')->table()->bulk()), PageResource::class],
    'a page, in its editor' => ['page', fn (Page $page) => Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction('delete'), PageResource::class],
    'photos, in the list' => ['media', fn (CapellMedia $photo) => Livewire::test(ListMedia::class)->selectTableRecords([$photo->id])->callAction(TestAction::make('delete-unused-media')->table()->bulk()), MediaResource::class],
    'a layout, in the list' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->callAction(TestAction::make('delete')->table($layout)), LayoutResource::class],
    'layouts, in the list' => ['layout', fn (Layout $layout) => Livewire::test(ListLayouts::class)->selectTableRecords([$layout->id])->callAction(TestAction::make('delete')->table()->bulk()), LayoutResource::class],
    'a layout, in its editor' => ['layout', fn (Layout $layout) => Livewire::test(EditLayout::class, ['record' => $layout->getRouteKey()])->callAction('delete'), LayoutResource::class],
    'a site, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->callAction(TestAction::make('delete')->table($site)), SiteResource::class],
    'sites, in the list' => ['site', fn (Site $site) => Livewire::test(ListSites::class)->selectTableRecords([$site->id])->callAction(TestAction::make('delete')->table()->bulk()), SiteResource::class],
    'a site, in its editor' => ['site', fn (Site $site) => Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->callAction('delete'), SiteResource::class],
]);

it('does not send somebody to deleted records they may not bring back', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->site($site)->createOne();
    actOnSite($site, ['View:Page', 'Delete:Page']);

    Livewire::test(ListPages::class)->callAction(TestAction::make('delete')->table($page));

    $messages = FilamentNotificationSnapshots::pull();
    expect($page->fresh()->trashed())->toBeTrue()
        ->and($messages)->not->toBeEmpty()
        ->and($messages->flatMap(fn (Notification $message): array => $message->getActions())->all())->toBe([]);
});

it('says that nothing is deleted when the deleted records are empty', function (string $list, string $heading): void {
    deletedIn($list)->assertSee($heading)->assertDontSee(__('capell-admin::generic.empty_list_narrowed'))
        ->searchTable('zzz')->assertSee(__('capell-admin::generic.empty_list_narrowed'))->assertDontSee($heading);
})->with([
    [ListPages::class, 'No deleted pages'],
    [ListMedia::class, 'No deleted media'],
    [ListLayouts::class, 'No deleted layouts'],
    [ListSites::class, 'No deleted sites'],
]);

it('refuses the whole restore cascade when a related page is denied', function (string $deniedRelation): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $sibling = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $sibling->appendToNode($parent)->save();
    $parent->delete();
    $selected = $deniedRelation === 'child' ? $parent : $child;
    $denied = match ($deniedRelation) {
        'child' => $child,
        'ancestor' => $parent,
        'sibling' => $sibling,
        default => throw new InvalidArgumentException('Unknown denied relation: ' . $deniedRelation),
    };

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    $actor->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($denied) : null);
    expect(Gate::allows('restore', $selected))->toBeTrue();

    $component = restoreInList($selected);

    expect(Page::onlyTrashed()->whereKey([$parent->id, $child->id, $sibling->id])->count())->toBe(3);
    $component->assertNotified(__('capell-admin::message.restore_cascade_denied'));
})->with(['child', 'ancestor', 'sibling']);

it('restores an authorised cascade without requiring permission for independent trash in the same second', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $older = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $older->appendToNode($parent)->save();
    $this->freezeTime();
    $older->delete();
    $parent->delete();

    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($older) : null);

    restoreInList($child);
    expect($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($older->fresh()->trashed())->toBeTrue();
});

it('refuses a restore cascade check for a page that is no longer trashed', function (): void {
    $page = Page::factory()->createOne();
    expect(CanRestorePageCascadeAction::run($page))->toBeFalse()
        ->and($page->fresh()->trashed())->toBeFalse();
});

it('refuses the whole restore cascade when a related page is outside site access', function (string $foreignRelation): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne();
    $child->appendToNode($parent)->save();
    $parent->delete();
    $selected = $foreignRelation === 'child' ? $parent : $child;
    $foreign = $foreignRelation === 'child' ? $child : $parent;

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$selected->site_id]);
    $actor->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore'
        ? $user->assignedSiteIds->contains($arguments[0]->site_id)
        : null);
    expect(Gate::allows('restore', $selected))->toBeTrue()
        ->and(Gate::denies('restore', $foreign))->toBeTrue();

    $component = restoreInList($selected);

    expect(Page::onlyTrashed()->whereKey([$parent->id, $child->id])->count())->toBe(2);
    $component->assertNotified(__('capell-admin::message.restore_cascade_denied'));
})->with(['child', 'ancestor']);

it('refuses a recorded cascade member becoming trashed during the restore ability checks without restoring any page', function (): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $parent->delete();
    // Simulate a recorded member becoming live before the candidate snapshot.
    Page::withTrashed()->whereKey($child->id)->update(['deleted_at' => null]);
    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$parent->site_id]);
    $parentChecks = 0;
    $injected = false;
    $transactionLevels = [];
    Gate::before(function (User $user, string $ability, array $arguments) use ($parent, $child, &$parentChecks, &$injected, &$transactionLevels): ?bool {
        if ($ability !== 'restore') {
            return null;
        }

        $transactionLevels[] = $parent->getConnection()->transactionLevel();
        if ($arguments[0]->is($parent) && ++$parentChecks === 2) {
            Page::query()->whereKey($child->id)->update(['deleted_at' => now()]);
            $injected = true;
        }

        return ! $arguments[0]->is($child);
    });

    $initialTransactionLevel = $parent->getConnection()->transactionLevel();
    RestorePageCascadeAction::run($parent);

    expect($injected)->toBeTrue()
        ->and($parent->fresh()->trashed())->toBeTrue()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($transactionLevels)->not->toBeEmpty()
        ->and(array_all($transactionLevels, fn (int $level): bool => $level > $initialTransactionLevel))->toBeTrue();
});

it('collects the exact restore cascade across independent ancestor deletion operations', function (): void {
    $ancestor = Page::factory()->createOne();
    $child = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $child->appendToNode($ancestor)->save();
    $grandchild = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $grandchild->appendToNode($child)->save();
    $sibling = Page::factory()->createOne(['site_id' => $ancestor->site_id, 'blueprint_id' => $ancestor->blueprint_id, 'layout_id' => $ancestor->layout_id]);
    $sibling->appendToNode($ancestor)->save();
    $this->travelTo(today()->setTime(11, 0));
    $child->delete();
    $this->travelTo(now()->setTime(12, 0));
    $ancestor->delete();
    $this->travelBack();
    $child->refresh();

    $collected = CollectPageRestoreCascadeIdsAction::run($child);
    $child->restore();
    $restored = Page::query()->whereKey([$ancestor->id, $child->id, $grandchild->id, $sibling->id])->pluck('id')->all();

    expect($collected)->toContain($ancestor->id, $child->id, $grandchild->id, $sibling->id)
        ->and($restored)->toEqualCanonicalizing([$ancestor->id, $child->id, $grandchild->id, $sibling->id])
        ->and(array_diff($restored, $collected))->toBe([])
        ->and($grandchild->fresh()->trashed())->toBeFalse();
});

it('collects a deep restore cascade with one descendant query', function (): void {
    $root = Page::factory()->createOne();
    $selected = $root;
    $ids = [$root->id];
    for ($depth = 0; $depth < 8; $depth++) {
        $child = Page::factory()->createOne(['site_id' => $root->site_id, 'blueprint_id' => $root->blueprint_id, 'layout_id' => $root->layout_id]);
        $child->appendToNode($selected)->save();
        $selected = $child;
        $ids[] = $child->id;
    }

    $root->refresh()->delete();
    $selected->refresh();
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $collected = CollectPageRestoreCascadeIdsAction::run($selected);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($collected)->toEqualCanonicalizing($ids)
        ->and($queries)->toHaveCount(2);
});

it('retries a deadlocked restore after rereading the selected page and propagates other query failures', function (bool $deadlock): void {
    // Migrate a separate in-memory connection independently of the suite's
    // database engine and outer transaction to exercise top-level retries.
    config()->set('database.connections.restore_retry', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
    $retry = DB::connection('restore_retry');
    $original = DB::getDefaultConnection();
    DB::setDefaultConnection('restore_retry');
    try {
        expect(Artisan::call('migrate', [
            '--database' => 'restore_retry',
            '--path' => $this->resolveMigrationPaths(),
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);
        $page = Page::factory()->createOne();
        $page->delete();
        $attempts = 0;
        $previous = new PDOException($deadlock ? 'Deadlock found when trying to get lock' : 'Invalid query', $deadlock ? 40001 : 42000);
        $previous->errorInfo = [$deadlock ? '40001' : '42000', $deadlock ? 1213 : 1064, $previous->getMessage()];
        $failure = new QueryException('restore_retry', 'select * from pages for update', [], $previous);
        Gate::before(function (mixed $user, string $ability) use (&$attempts, $failure): ?bool {
            throw_if($ability === 'restore' && ++$attempts === 1, $failure);

            return null;
        });
        test()->actingAsUser();
        $actor = test()->authenticatedUser();
        $actor->assignedSiteIds = collect([$page->site_id]);
        $actor->givePermissionTo(Permission::findOrCreate('Restore:Page', 'web'));
        $retry->enableQueryLog();
        $retry->flushQueryLog();

        if ($deadlock) {
            RestorePageCascadeAction::run($page);
            expect($page->fresh()->trashed())->toBeFalse()
                // One failed root check, then Admin root/plan and Core plan/final checks on the retry.
                ->and($attempts)->toBe(5);
        } else {
            expect(fn (): mixed => RestorePageCascadeAction::run($page))->toThrow($failure);
            expect($page->fresh()->trashed())->toBeTrue()
                ->and($attempts)->toBe(1);
        }

        $grammar = $retry->getQueryGrammar();
        $selectedReads = array_filter($retry->getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'select * from ' . $grammar->wrapTable('pages')) && str_contains($query['query'], $grammar->wrap('pages.id') . ' = ?') && str_contains($query['query'], $grammar->wrap('pages.deleted_at') . ' is not null'));
        expect(count($selectedReads))->toBe($deadlock ? 2 : 1);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('restore_retry');
    }
})->with(['deadlock 1213' => true, 'other query error' => false]);

it('locks the subtree using only primary keys without hydrating descendant models', function (bool $lockForUpdate): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->site($parent->site)->createOne(['blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    $child->appendToNode($parent)->save();
    $parent->delete();
    $hydrated = [];
    Page::retrieved(function (Page $page) use (&$hydrated): void {
        $hydrated[] = (int) $page->id;
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    $ids = DB::transaction(fn (): array => CollectPageRestoreCascadeIdsAction::run($parent, lockForUpdate: $lockForUpdate));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($ids)->toEqualCanonicalizing([$parent->id, $child->id])
        ->and($hydrated)->not->toContain((int) $child->id)
        ->and($queries)->toHaveCount($lockForUpdate ? 3 : 2);
    $grammar = DB::connection()->getQueryGrammar();
    expect($queries[1]['query'])->toStartWith('select ' . $grammar->wrap('id') . ' from ' . $grammar->wrapTable('pages'));
})->with(['locking collection' => true, 'ordinary collection' => false]);

it('eager loads site and blueprint once for restore cascade gates', function (): void {
    $parent = Page::factory()->createOne();
    $children = Page::factory()->site($parent->site)->count(5)->create(['blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
    foreach ($children as $child) {
        $child->appendToNode($parent)->save();
    }

    $parent->delete();
    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    $actor->givePermissionTo(Permission::findOrCreate('Restore:Page', 'web'));

    $loaded = [];
    Gate::before(function (mixed $user, string $ability, array $arguments) use (&$loaded): ?bool {
        if ($ability === 'restore') {
            $loaded[] = $arguments[0]->relationLoaded('blueprint') && $arguments[0]->relationLoaded('site');
            // Explicitly load missing data so query counts expose multiplication
            // while the ordinary policy still decides every ability.
            $arguments[0]->loadMissing(['blueprint.roleRestrictions', 'site']);
        }

        return null;
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(DB::transaction(fn (): bool => CanRestorePageCascadeAction::run($parent, lockForUpdate: true)))->toBeTrue();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    foreach (['blueprints', 'sites'] as $table) {
        $reads = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'from ' . DB::connection()->getQueryGrammar()->wrapTable($table)));
        expect(count($reads))->toBe(1);
    }

    expect($loaded)->toHaveCount(6)->each->toBeTrue();
});

it('restores the whole admin cascade after a stale child deletes following its ancestor', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne();
    $grandchild = Page::factory()->parent($child)->createOne();
    $stale = Page::query()->whereKey($child->id)->firstOrFail();
    $parent->refresh()->delete();
    $stale->delete();
    restoreInList($parent);

    expect($child->fresh()->trashed())->toBeFalse()
        ->and($grandchild->fresh()->trashed())->toBeFalse()
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('explains before and after a restore which pages stay deleted', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne(['name' => 'Historical parent']);
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Historical child']);
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);

    restoreInList($parent);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe(__('capell-admin::message.page_restore_excluded_descendants', ['pages' => 'Historical child']))
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
    Page::query()->whereKey($parent->id)->update(['deleted_at' => now()]);
    deletedIn(ListPages::class)
        ->mountAction(TestAction::make('restore')->table($parent))
        ->assertMountedActionModalSee(__('capell-admin::message.page_restore_historical_notice'));
})->group('restore-review');

it('withholds inaccessible historical descendants without disclosing their existence', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Private foreign child']);
    $foreign = Site::factory()->createOne();
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);
    Page::withTrashed()->whereKey($child->id)->update(['site_id' => $foreign->id]);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));
    test()->authenticatedUser()->assignedSiteIds = collect([$parent->site_id]);
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'restore' ? true : null);

    restoreInList($parent);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull()
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
})->group('restore-review');
