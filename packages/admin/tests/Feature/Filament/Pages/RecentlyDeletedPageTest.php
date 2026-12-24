<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\CanRestorePageCascadeAction;
use Capell\Admin\Actions\ListRecentlyDeletedRecordsAction;
use Capell\Admin\Filament\Pages\RecentlyDeletedPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Policies\MediaPolicy;
use Capell\Admin\Policies\PagePolicy;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Exceptions\PageRestoreSlugConflictException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\DeletionBatchRecord;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Events\GateEvaluated;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('page', 'media');

beforeEach(function (): void {
    test()->actingAsAdmin();

    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

it('is reachable at its own admin address', function (): void {
    test()->get(RecentlyDeletedPage::getUrl())
        ->assertOk()
        ->assertSee(__('capell-admin::generic.recently_deleted_search'));
});

it('lists and restores recently deleted pages and media', function (): void {
    $page = Page::factory()->createOne(['name' => 'Archived page']);
    // The photo of another page: this page's own photo would come back with it.
    $media = CapellMedia::factory()
        ->model(Page::factory()->createOne())
        ->createOne(['name' => 'Archived media', 'file_name' => 'archived-media.jpg']);

    $page->delete();
    $media->delete();

    Livewire::test(RecentlyDeletedPage::class)
        ->assertSuccessful()
        ->assertSee('Archived page')
        ->assertSee('Archived media')
        ->call('restoreRecord', 'page', $page->getKey())
        ->assertNotified(__('capell-admin::message.recently_deleted_restored'))
        ->call('restoreRecord', 'media', $media->getKey())
        ->assertNotified(__('capell-admin::message.recently_deleted_restored'));

    expect($page->fresh()->trashed())->toBeFalse()
        ->and($media->fresh()->trashed())->toBeFalse();
});

it('permanently deletes recently deleted records', function (): void {
    $page = Page::factory()->createOne(['name' => 'Disposable page']);

    $page->delete();

    Livewire::test(RecentlyDeletedPage::class)
        ->assertSuccessful()
        ->call('forceDeleteRecord', 'page', $page->getKey())
        ->assertNotified(__('capell-admin::message.recently_deleted_force_deleted'));

    expect(Page::query()->withTrashed()->find($page->getKey()))->toBeNull();
});

it('refuses permanent deletion of a protected page from recently deleted', function (): void {
    $blueprint = Blueprint::factory()->page()->createOne(['admin' => ['deletable' => false]]);
    $page = Page::factory()->type($blueprint)->createOne();
    $page->delete();

    Livewire::test(RecentlyDeletedPage::class)
        ->call('forceDeleteRecord', 'page', $page->getKey());

    expect(Page::withTrashed()->find($page->getKey()))->not->toBeNull();
});

it('authorises permanent deletion of each recently deleted record', function (): void {
    $page = Page::factory()->createOne();
    $page->delete();

    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$page->site_id]);
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'forceDelete' ? false : null);

    expect(fn () => (new RecentlyDeletedPage)->forceDeleteRecord('page', (int) $page->getKey()))
        ->toThrow(AuthorizationException::class);
    expect(Page::withTrashed()->find($page->getKey()))->not->toBeNull();
});

it('authorises restoration before mutating an accessible recently deleted record', function (string $resource): void {
    $page = Page::factory()->createOne();
    $record = $resource === 'page' ? $page : CapellMedia::factory()->model($page)->createOne();
    $record->delete();

    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$page->site_id]);
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('View:RecentlyDeletedPage', 'web'));
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'restore' ? false : null);

    Livewire::test(RecentlyDeletedPage::class)
        ->call('restoreRecord', $resource, (int) $record->getKey())
        ->assertForbidden();

    expect($record->fresh()?->trashed())->toBeTrue();
})->with(['page', 'media']);

it('lists only accessible deleted pages and media', function (): void {
    $assigned = Site::factory()->create();
    $foreign = Site::factory()->create();
    $ownPage = Page::factory()->site($assigned)->create();
    $foreignPage = Page::factory()->site($foreign)->create();
    $ownMedia = CapellMedia::factory()->model(Page::factory()->site($assigned)->create())->create();
    $foreignMedia = CapellMedia::factory()->model(Page::factory()->site($foreign)->create())->create();
    foreach ([$ownPage, $foreignPage, $ownMedia, $foreignMedia] as $record) {
        $record->delete();
    }

    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $assigned->getKey()]);
    $actor->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));
    $actor->givePermissionTo(Permission::findOrCreate('View:Media', 'web'));

    test()->actingAs($actor);

    $data = new ReflectionMethod(RecentlyDeletedPage::class, 'getViewData')->invoke(new RecentlyDeletedPage);

    expect($data['groups'][0]['items']->modelKeys())->toBe([$ownPage->getKey()])
        ->and($data['groups'][1]['items']->modelKeys())->toBe([$ownMedia->getKey()]);
});

it('refuses foreign deleted record mutations and permits accessible records', function (string $resource, string $operation): void {
    $assigned = Site::factory()->create();
    $foreign = Site::factory()->create();
    $ownPage = Page::factory()->site($assigned)->create();
    $foreignPage = Page::factory()->site($foreign)->create();
    $own = $resource === 'page' ? $ownPage : CapellMedia::factory()->model($ownPage)->create();
    $other = $resource === 'page' ? $foreignPage : CapellMedia::factory()->model($foreignPage)->create();
    $own->delete();
    $other->delete();
    $actor = User::factory()->create();
    $actor->assignedSiteIds = collect([(int) $assigned->getKey()]);

    test()->actingAs($actor);
    $ability = $operation === 'forceDeleteRecord' ? 'ForceDelete' : 'Restore';
    $permission = Permission::findOrCreate($ability . ':' . ($resource === 'page' ? 'Page' : 'Media'), 'web');
    $actor->givePermissionTo($permission);

    // The page is on the site, and changing media that belongs to a page needs the right to change that page as well.
    $actor->givePermissionTo([Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);

    $page = new RecentlyDeletedPage;

    $page->{$operation}($resource, (int) $other->getKey());

    expect($other->fresh())->not->toBeNull()
        ->and($other->fresh()->trashed())->toBeTrue();

    $page->{$operation}($resource, (int) $own->getKey());

    if ($operation === 'restoreRecord') {
        expect($own->fresh()->trashed())->toBeFalse();
    } else {
        expect($own->fresh())->toBeNull();
    }
})->with([
    ['page', 'restoreRecord'],
    ['page', 'forceDeleteRecord'],
    ['media', 'restoreRecord'],
    ['media', 'forceDeleteRecord'],
]);

it('denies deleted record listing and mutations without an actor', function (): void {
    $record = Page::factory()->create();
    $record->delete();

    auth()->logout();
    $page = new RecentlyDeletedPage;
    $data = new ReflectionMethod(RecentlyDeletedPage::class, 'getViewData')->invoke($page);

    expect($data['groups'][0]['items'])->toBeEmpty();

    $page->restoreRecord('page', (int) $record->getKey());
    $page->forceDeleteRecord('page', (int) $record->getKey());

    expect($record->fresh())->not->toBeNull()
        ->and($record->fresh()->trashed())->toBeTrue();
});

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
    $actor->givePermissionTo(Permission::findOrCreate('View:RecentlyDeletedPage', 'web'));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($denied) : null);
    expect(Gate::allows('restore', $selected))->toBeTrue();

    $component = Livewire::test(RecentlyDeletedPage::class)
        ->call('restoreRecord', 'page', (int) $selected->getKey());

    expect(Page::onlyTrashed()->whereKey([$parent->id, $child->id, $sibling->id])->count())->toBe(3);
    $component->assertNotified(__('capell-admin::message.recently_deleted_restore_cascade_denied'));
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
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$parent->site_id]);
    $actor->givePermissionTo([Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore' ? ! $arguments[0]->is($older) : null);

    (new RecentlyDeletedPage)->restoreRecord('page', (int) $child->id);
    expect($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeFalse()
        ->and($older->fresh()->trashed())->toBeTrue();
});

it('refuses a restore cascade check for a page that is no longer trashed', function (): void {
    $page = Page::factory()->createOne();
    expect(CanRestorePageCascadeAction::run($page))->toBeFalse()
        ->and($page->fresh()->trashed())->toBeFalse();
});

it('never restores a page of another site with the selected page', function (string $foreignRelation): void {
    $parent = Page::factory()->createOne();
    $child = Page::factory()->createOne();
    $child->appendToNode($parent)->save();
    $parent->delete();
    expect($child->fresh()->trashed())->toBeFalse();
    $child->delete();
    $selected = $foreignRelation === 'child' ? $parent : $child;
    $foreign = $foreignRelation === 'child' ? $child : $parent;

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$selected->site_id]);
    // The page is on the site, so bringing it back needs the right to publish it.
    $actor->givePermissionTo([Permission::findOrCreate('View:RecentlyDeletedPage', 'web'), Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'restore'
        ? $user->assignedSiteIds->contains($arguments[0]->site_id)
        : null);
    expect(Gate::allows('restore', $selected))->toBeTrue()
        ->and(Gate::denies('restore', $foreign))->toBeTrue();

    Livewire::test(RecentlyDeletedPage::class)
        ->call('restoreRecord', 'page', (int) $selected->getKey());

    expect($selected->fresh()->trashed())->toBeFalse()
        ->and($foreign->fresh()->trashed())->toBeTrue();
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
    (new RecentlyDeletedPage)->restoreRecord('page', (int) $parent->id);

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
        $actor->givePermissionTo([Permission::findOrCreate('Restore:Page', 'web'), Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);
        $retry->enableQueryLog();
        $retry->flushQueryLog();

        if ($deadlock) {
            (new RecentlyDeletedPage)->restoreRecord('page', (int) $page->id);
            expect($page->fresh()->trashed())->toBeFalse()
                // One failed root check, then Admin root/plan and Core plan/final checks on the retry.
                ->and($attempts)->toBe(5);
        } else {
            expect(fn () => (new RecentlyDeletedPage)->restoreRecord('page', (int) $page->id))->toThrow($failure);
            expect($page->fresh()->trashed())->toBeTrue()
                ->and($attempts)->toBe(1);
        }

        $grammar = $retry->getQueryGrammar();
        $selectedReads = array_filter($retry->getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'select * from ' . $grammar->wrapTable('pages')) && str_contains($query['query'], $grammar->wrap('pages.id') . ' = ?') && str_contains($query['query'], $grammar->wrap('pages.deleted_at') . ' is not null'));
        expect(count($selectedReads))->toBe($deadlock ? 3 : 2);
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
    $actor->givePermissionTo([Permission::findOrCreate('Restore:Page', 'web'), Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);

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
    (new RecentlyDeletedPage)->restoreRecord('page', $parent->id);

    expect($child->fresh()->trashed())->toBeFalse()
        ->and($grandchild->fresh()->trashed())->toBeFalse()
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('refuses an admin cascade atomically when a replacement owns the child url', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne();
    $language = Language::factory()->english()->createOne();
    $url = PageUrl::factory()->page($child)->site($child->site)->language($language)->createOne(['url' => '/child-collision']);
    $parent->refresh()->delete();
    $replacement = Page::factory()->site($parent->site)->createOne();
    PageUrl::factory()->page($replacement)->site($replacement->site)->language($language)->createOne(['url' => '/child-collision']);

    expect(fn () => (new RecentlyDeletedPage)->restoreRecord('page', $parent->id))->toThrow(PageRestoreSlugConflictException::class)
        ->and($parent->fresh()->trashed())->toBeTrue()
        ->and($child->fresh()->trashed())->toBeTrue()
        ->and($url->fresh()->trashed())->toBeTrue()
        ->and(DeletionBatchRecord::query()->where('model_type', Page::class)->whereIn('model_id', [$parent->id, $child->id])->count())->toBe(2)
        ->and(Page::isBroken())->toBeFalse();
})->group('restore-review');

it('explains historical exclusions in recently deleted and the restore notification', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne(['name' => 'Historical parent']);
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Historical child']);
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);

    (new RecentlyDeletedPage)->restoreRecord('page', $parent->id);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe(__('capell-admin::message.page_restore_excluded_descendants', ['pages' => 'Historical child']))
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
    Page::query()->whereKey($parent->id)->update(['deleted_at' => now()]);
    Livewire::test(RecentlyDeletedPage::class)
        ->assertSee(__('capell-admin::message.page_restore_historical_notice'));
})->group('restore-review');

it('withholds inaccessible historical descendants without disclosing their existence', function (): void {
    $this->freezeTime();
    $parent = Page::factory()->createOne();
    $child = Page::factory()->parent($parent)->createOne(['name' => 'Private foreign child']);
    $foreign = Site::factory()->createOne();
    Page::query()->whereKey([$parent->id, $child->id])->update(['deleted_at' => now()]);
    Page::withTrashed()->whereKey($child->id)->update(['site_id' => $foreign->id]);
    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$parent->site_id]);
    test()->authenticatedUser()->givePermissionTo([Permission::findOrCreate('Update:Page', 'web'), Permission::findOrCreate('Publish:Page', 'web')]);
    Gate::before(static fn (mixed $user, string $ability): ?bool => $ability === 'restore' ? true : null);

    (new RecentlyDeletedPage)->restoreRecord('page', $parent->id);
    $notification = FilamentNotificationSnapshots::pull()->firstOrFail();

    expect($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull()
        ->and($parent->fresh()->trashed())->toBeFalse()
        ->and($child->fresh()->trashed())->toBeTrue();
})->group('restore-review');

it('finds and restores older deleted pages beyond the first fifty rows', function (): void {
    $site = Site::factory()->create();
    $older = Page::factory()->site($site)->createOne(['name' => 'Older recovery target']);
    $older->delete();
    Page::withTrashed()->whereKey($older->id)->update(['deleted_at' => now()->subDay()]);
    $newer = Page::factory()->site($site)->count(59)->create();
    foreach ($newer as $record) {
        $record->delete();
    }

    Livewire::test(RecentlyDeletedPage::class)
        ->set('search', 'Older recovery target')
        ->assertSee('Older recovery target')
        ->call('restoreRecord', 'page', $older->id);

    expect($older->fresh()->trashed())->toBeFalse()
        ->and(Page::onlyTrashed()->whereKey($newer->modelKeys())->count())->toBe(59);
});

it('paginates sixty deleted media and restores an older searched item', function (): void {
    $owner = Page::factory()->create();
    $media = CapellMedia::factory()->model($owner)->count(60)->create();
    foreach ($media as $index => $record) {
        $record->name = 'Recovery media ' . $index;
        $record->save();
        $record->delete();
    }

    $old = $media->first();
    CapellMedia::onlyTrashed()->whereKey($old->id)->update(['deleted_at' => now()->subDay()]);
    Livewire::test(RecentlyDeletedPage::class)->assertDontSee($old->name)
        ->call('setPage', 3, 'mediaPage')->assertSee($old->name)
        ->set('search', $old->name)->assertSee($old->name)
        ->call('restoreRecord', 'media', $old->id);
    expect($old->fresh()->trashed())->toBeFalse()
        ->and(CapellMedia::onlyTrashed()->whereKey($media->modelKeys())->count())->toBe(59);
});

it('counts and searches permitted pages before applying pagination', function (): void {
    $site = Site::factory()->create();
    $old = Page::factory()->site($site)->create(['name' => 'Permitted recovery']);
    $old->delete();
    Page::onlyTrashed()->whereKey($old->id)->update(['deleted_at' => now()->subDay()]);
    $restricted = Page::factory()->site($site)->count(59)->create(['name' => 'Restricted recovery']);
    foreach ($restricted as $record) {
        $record->delete();
    }

    test()->actingAsUser();
    test()->authenticatedUser()->assignedSiteIds = collect([$site->id]);
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('View:RecentlyDeletedPage', 'web'));
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view' && ($arguments[0] ?? null) instanceof Page
        ? $arguments[0]->id === $old->id : null);

    $component = Livewire::test(RecentlyDeletedPage::class)->assertSee($old->name)->assertDontSee('Restricted recovery');
    $data = new ReflectionMethod(RecentlyDeletedPage::class, 'getViewData')->invoke($component->instance());
    expect($data['groups'][0]['pagination']->total())->toBe(1);
    $component->set('search', 'Restricted')->assertDontSee('Restricted recovery');
    $data = new ReflectionMethod(RecentlyDeletedPage::class, 'getViewData')->invoke($component->instance());
    expect($data['groups'][0]['pagination']->total())->toBe(0);
});

it('batches deleted media owner checks for a non-global site-scoped actor', function (string $ownerType, int $count): void {
    $site = Site::factory()->create();
    $owners = match ($ownerType) {
        'page' => Page::factory()->site($site)->count($count)->create(),
        'layout' => Layout::factory()->count($count)->create(['site_id' => $site->id]),
        'translation' => Translation::factory()->count($count)->create(['translatable_type' => $site->getMorphClass(), 'translatable_id' => $site->id]),
        default => collect([$site]),
    };
    $media = collect();
    for ($index = 0; $index < $count; $index++) {
        $media->push(CapellMedia::factory()->model($owners[$index % $owners->count()])->create());
    }

    CapellMedia::query()->whereKey($media->pluck('id')->all())->update(['deleted_at' => now()]);
    $foreign = CapellMedia::factory()->model(Site::factory()->create())->create();
    $foreign->delete();

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$site->id]);
    $actor->givePermissionTo(Permission::findOrCreate('View:Media', 'web'));

    expect($actor->isGlobalAdmin())->toBeFalse();

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $results = ListRecentlyDeletedRecordsAction::run('media', '', 1);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    // Include the batched listing query's owner subqueries, as well as any
    // separate owner-existence reads performed by the real Media policy.
    $ownerTable = $owners->first()->getTable();
    $ownerQueries = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'from ' . DB::getQueryGrammar()->wrapTable($ownerTable)));
    expect($results->total())->toBe($count)
        ->and($results->items())->toHaveCount(25)
        ->and($results->getCollection()->pluck('id')->all())->not->toContain($foreign->id)
        ->and($ownerQueries)->toHaveCount((int) ceil($count / 200))
        ->and(count($queries))->toBeLessThan(20);
})->with([
    'site owner' => ['site', 60],
    'distinct page owners' => ['page', 60],
    'distinct layout owners' => ['layout', 60],
    'translation owners' => ['translation', 60],
    'multiple batches' => ['site', 205],
]);

it('retains custom policy restrictions in deleted record counts and searches', function (string $resource): void {
    $site = Site::factory()->create();
    $records = $resource === 'page'
        ? Page::factory()->site($site)->count(30)->create()
        : CapellMedia::factory()->model($site)->count(30)->create();
    $allowed = $records->first();
    foreach ($records as $record) {
        $record->name = $record->is($allowed) ? 'Permitted recovery' : 'Denied recovery';
        $record->save();
    }

    $records->first()::query()->whereKey($records->modelKeys())->update(['deleted_at' => now()]);
    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$site->id]);
    $actor->givePermissionTo(Permission::findOrCreate($resource === 'page' ? 'View:Page' : 'View:Media', 'web'));

    $policy = $resource === 'page' ? new class extends PagePolicy
    {
        #[Override]
        public function view(Illuminate\Foundation\Auth\User $user, Page $page): bool
        {
            return $page->name === 'Permitted recovery' && parent::view($user, $page);
        }
    } : new class extends MediaPolicy
    {
        #[Override]
        public function view(Illuminate\Foundation\Auth\User $user, CapellMedia $media): bool
        {
            return $media->name === 'Permitted recovery' && parent::view($user, $media);
        }
    };
    Gate::policy($records->first()::class, $policy::class);

    $results = ListRecentlyDeletedRecordsAction::run($resource, '', 1);
    expect($results->total())->toBe(1)
        ->and($results->getCollection()->pluck('id')->all())->toBe([$allowed->id])
        ->and(ListRecentlyDeletedRecordsAction::run($resource, 'Denied', 1)->total())->toBe(0)
        ->and(Gate::getPolicyFor($allowed)::class)->toBe($policy::class);
})->with(['page', 'media']);

it('keeps listing snapshots out of fresh restore and permanent delete authorisation', function (string $resource, string $operation, string $permission): void {
    $site = Site::factory()->create();
    $record = $resource === 'page' ? Page::factory()->site($site)->create() : CapellMedia::factory()->model($site)->create();
    $record->delete();

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$site->id]);
    $actor->givePermissionTo([
        Permission::findOrCreate($resource === 'page' ? 'View:Page' : 'View:Media', 'web'),
        Permission::findOrCreate($permission, 'web'),
    ]);
    expect(ListRecentlyDeletedRecordsAction::run($resource, '', 1)->total())->toBe(1);
    $actor->revokePermissionTo($permission);

    expect(fn () => (new RecentlyDeletedPage)->{$operation}($resource, (int) $record->id))->toThrow(AuthorizationException::class);
    expect($record->fresh()->trashed())->toBeTrue();
})->with([
    ['page', 'restoreRecord', 'Restore:Page'],
    ['page', 'forceDeleteRecord', 'ForceDelete:Page'],
    ['media', 'restoreRecord', 'Restore:Media'],
    ['media', 'forceDeleteRecord', 'ForceDelete:Media'],
]);

it('batches equivalent page restrictions without including denied blueprints', function (): void {
    $site = Site::factory()->create();
    $restricted = Blueprint::factory()->create();
    $restricted->syncRoleRestrictions([Role::findOrCreate('recovery-specialist', 'web')->id]);

    $pages = Page::factory()->site($site)->count(60)->create(['blueprint_id' => $restricted->id]);
    Page::query()->whereKey($pages->modelKeys())->update(['deleted_at' => now()]);
    $allowed = Page::factory()->site($site)->create();
    $allowed->delete();

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$site->id]);
    $actor->givePermissionTo(Permission::findOrCreate('View:Page', 'web'));

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $results = ListRecentlyDeletedRecordsAction::run('page', '', 1);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $roleChecks = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'from ' . DB::getQueryGrammar()->wrapTable('model_has_roles'))
        && str_contains($query['query'], DB::getQueryGrammar()->wrap('role_id') . ' in '));
    expect($results->total())->toBe(1)
        ->and($results->getCollection()->pluck('id')->all())->toBe([$allowed->id])
        ->and($roleChecks)->toHaveCount(1);
});

it('retains per-record gate hooks and evaluated events in the batched listing', function (string $resource): void {
    $site = Site::factory()->create();
    $records = $resource === 'page'
        ? Page::factory()->site($site)->count(30)->create()
        : CapellMedia::factory()->model($site)->count(30)->create();
    $records->first()::query()->whereKey($records->modelKeys())->update(['deleted_at' => now()]);
    $allowed = $records->first();
    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$site->id]);
    $actor->givePermissionTo(Permission::findOrCreate($resource === 'page' ? 'View:Page' : 'View:Media', 'web'));

    $before = [];
    $after = [];
    $evaluated = [];
    Gate::before(function (User $user, string $ability, array $arguments) use (&$before, $allowed): ?bool {
        if ($ability !== 'view') {
            return null;
        }

        $before[] = $arguments[0]->id;

        return $arguments[0]->is($allowed) ? null : false;
    });
    Gate::after(function (User $user, string $ability, ?bool $result, array $arguments) use (&$after): void {
        if ($ability === 'view') {
            $after[] = $arguments[0]->id;
        }
    });
    Event::listen(GateEvaluated::class, function (GateEvaluated $event) use (&$evaluated): void {
        if ($event->ability === 'view') {
            $evaluated[] = $event->arguments[0]->id;
        }
    });

    $results = ListRecentlyDeletedRecordsAction::run($resource, '', 1);
    expect($results->total())->toBe(1)
        ->and($results->getCollection()->pluck('id')->all())->toBe([$allowed->id])
        ->and($before)->toEqualCanonicalizing($records->modelKeys())
        ->and($after)->toEqualCanonicalizing($records->modelKeys())
        ->and($evaluated)->toEqualCanonicalizing($records->modelKeys());
})->with(['page', 'media']);

it('rereads persisted ownership after listing before restoring or permanently deleting media', function (string $operation): void {
    $owner = Page::factory()->create();
    $record = CapellMedia::factory()->model($owner)->create();
    $record->delete();

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$owner->site_id]);
    foreach (['View:Media', 'Restore:Media', 'ForceDelete:Media'] as $permission) {
        $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $results = ListRecentlyDeletedRecordsAction::run('media', '', 1);
    expect($results->total())->toBe(1);
    $stale = $results->items()[0];
    $stale->load('model');
    Page::query()->whereKey($owner->id)->update(['site_id' => Site::factory()->create()->id]);

    expect(Gate::allows('restore', $stale))->toBeFalse()
        ->and(Gate::allows('forceDelete', $stale))->toBeFalse();
    (new RecentlyDeletedPage)->{$operation}('media', (int) $record->id);
    expect($record->fresh()->trashed())->toBeTrue()
        ->and(ListRecentlyDeletedRecordsAction::run('media', '', 1)->total())->toBe(0);
})->with(['restoreRecord', 'forceDeleteRecord']);

it('lists a deleted layout and restores it with its containers', function (): void {
    $containers = [['key' => 'main', 'name' => 'Main', 'widgets' => []]];
    $layout = Layout::factory()->createOne(['name' => 'Retired landing layout', 'containers' => $containers]);

    $layout->delete();

    Livewire::test(RecentlyDeletedPage::class)
        ->assertSuccessful()
        ->assertSee('Retired landing layout')
        ->call('restoreRecord', 'layout', $layout->getKey())
        ->assertNotified(__('capell-admin::message.recently_deleted_restored'));

    $restored = $layout->fresh();

    expect($restored)->toBeInstanceOf(Layout::class)
        ->and($restored->trashed())->toBeFalse()
        ->and($restored->containers)->toBe($containers);
});

it('hides deleted layouts from someone who cannot see layouts', function (): void {
    $layout = Layout::factory()->createOne(['name' => 'Hidden retired layout']);
    $layout->delete();

    foreach (['ViewAny:Page', 'View:Page', 'Restore:Page', 'View:RecentlyDeletedPage'] as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $role = Role::findOrCreate('page_restorer', 'web');
    $role->syncPermissions(['ViewAny:Page', 'View:Page', 'Restore:Page', 'View:RecentlyDeletedPage']);

    test()->actingAs(test()->createUserWithRole('page_restorer'));

    Livewire::test(RecentlyDeletedPage::class)
        ->assertSuccessful()
        ->assertDontSee('Hidden retired layout');

    expect(fn () => (new RecentlyDeletedPage)->restoreRecord('layout', $layout->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and($layout->fresh()->trashed())->toBeTrue();
});

it('shows the Recently deleted sidebar link only to people who can restore', function (): void {
    foreach (['ViewAny:Page', 'View:Page', 'Restore:Page', 'View:RecentlyDeletedPage'] as $name) {
        Permission::findOrCreate($name, 'web');
    }

    Role::findOrCreate('restorer', 'web')->syncPermissions(['ViewAny:Page', 'View:Page', 'Restore:Page', 'View:RecentlyDeletedPage']);
    Role::findOrCreate('reader', 'web')->syncPermissions(['ViewAny:Page', 'View:Page']);

    // The panel-user role only lets them into the admin; the content roles decide the rest.
    $panelUser = Role::findOrCreate(Utils::getPanelUserRoleName(), 'web')->name;

    test()->actingAs(test()->createUserWithRole(['restorer', $panelUser]))
        ->get(PageResource::getUrl('index'))
        ->assertOk()
        ->assertSee('fi-sidebar-footer-recently-deleted', escape: false);

    test()->actingAs(test()->createUserWithRole(['reader', $panelUser]))
        ->get(PageResource::getUrl('index'))
        ->assertOk()
        ->assertDontSee('fi-sidebar-footer-recently-deleted', escape: false);
});

it('offers permanent deletion only to someone who may permanently delete the record', function (bool $canForceDelete): void {
    // Catches: "Delete permanently" shown beside every deleted record, to people the server then refuses.
    $page = Page::factory()->createOne(['name' => 'Retired page']);
    $page->delete();

    test()->actingAsUser();
    $actor = test()->authenticatedUser();
    $actor->assignedSiteIds = collect([$page->site_id]);

    $permissions = ['ViewAny:Page', 'View:Page', 'Update:Page', 'Publish:Page', 'Restore:Page', 'View:RecentlyDeletedPage', ...($canForceDelete ? ['ForceDelete:Page'] : [])];
    foreach ($permissions as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $actor->givePermissionTo($permissions);

    $component = Livewire::test(RecentlyDeletedPage::class)
        ->assertSuccessful()
        ->assertSee('Retired page')
        ->assertSee(__('capell-admin::button.restore'));

    if ($canForceDelete) {
        $component->assertSee(__('capell-admin::button.delete_permanently'))
            ->call('forceDeleteRecord', 'page', $page->getKey());

        expect(Page::withTrashed()->find($page->getKey()))->toBeNull();

        return;
    }

    $component->assertDontSee(__('capell-admin::button.delete_permanently'));

    expect(fn () => (new RecentlyDeletedPage)->forceDeleteRecord('page', (int) $page->getKey()))
        ->toThrow(AuthorizationException::class)
        ->and($page->fresh()?->trashed())->toBeTrue();
})->with(['without permanent delete' => false, 'with permanent delete' => true]);
