<?php

declare(strict_types=1);

use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)
    ->group('activity');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('shows activity history for the owning page only', function (): void {
    $page = Page::factory()->createOne(['name' => 'Tracked page']);
    $otherPage = Page::factory()->createOne(['name' => 'Other page']);

    $pageActivity = activity()
        ->performedOn($page)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Old tracked page'],
            'attributes' => ['name' => 'Tracked page'],
        ])
        ->log('updated tracked page');

    $otherActivity = activity()
        ->performedOn($otherPage)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Old other page'],
            'attributes' => ['name' => 'Other page'],
        ])
        ->log('updated other page');

    Livewire::test(ActivityHistoryRelationManager::class, [
        'ownerRecord' => $page,
        'pageClass' => EditPage::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$pageActivity])
        ->assertCanNotSeeTableRecords([$otherActivity])
        ->assertSee(__('capell-admin::activity.relation_title'))
        ->assertSee(__('capell-admin::activity.resource_history_description'));
});

it('registers the activity history relation on logged resources', function (): void {
    // Pages show their history in the History drawer, not a relation tab.
    expect(PageResource::getRelations())->not->toContain(ActivityHistoryRelationManager::class)
        ->and(LayoutResource::getRelations())->toContain(ActivityHistoryRelationManager::class)
        ->and(SiteResource::getRelations())->toContain(ActivityHistoryRelationManager::class);
});

it('records layout and site activity for the history relation', function (string $modelClass, string $pageClass): void {
    $record = $modelClass::factory()->createOne();
    $record->update(['name' => 'History tracked ' . class_basename($record)]);

    $activity = Activity::query()
        ->whereMorphedTo('subject', $record)
        ->where('event', 'updated')
        ->latest('id')
        ->first();

    expect($activity)->toBeInstanceOf(Activity::class);

    Livewire::test(ActivityHistoryRelationManager::class, [
        'ownerRecord' => $record,
        'pageClass' => $pageClass,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$activity]);
})->with([
    'layout' => [Layout::class, EditLayout::class],
    'site' => [Site::class, EditSite::class],
]);

it('names the two history tabs differently and explains an empty activity tab', function (): void {
    $page = Page::factory()->createOne(['name' => 'Quiet page']);
    Activity::query()->delete();

    expect(ActivityHistoryRelationManager::getTitle($page, EditPage::class))
        ->not->toBe(EventSourcedHistoryRelationManager::getTitle($page, EditPage::class));

    Livewire::test(ActivityHistoryRelationManager::class, [
        'ownerRecord' => $page,
        'pageClass' => EditPage::class,
    ])
        ->assertSuccessful()
        ->assertSee(__('capell-admin::activity.relation_empty_heading'))
        ->assertSee(__('capell-admin::activity.relation_empty_description'));
});

/** A page name change that the Activity screen would offer to revert. */
function revertablePageActivity(Page $page): Activity
{
    Permission::findOrCreate('activity_log.revert');
    test()->authenticatedUser()->givePermissionTo('activity_log.revert');

    $activity = activity()
        ->performedOn($page)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Old tracked page'],
            'attributes' => ['name' => 'Tracked page'],
        ])
        ->log('updated tracked page');
    throw_unless($activity instanceof Activity, RuntimeException::class, 'Expected the activity to be logged.');

    return $activity;
}

it('offers no revert from the page editor History drawer, where the versions list restores', function (): void {
    $page = Page::factory()->createOne(['name' => 'Tracked page']);
    $activity = revertablePageActivity($page);

    $footerActions = function (bool $inEditorDrawer) use ($page, $activity): array {
        $component = Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class, 'inEditorDrawer' => $inEditorDrawer])
            ->mountTableAction('viewActivity', $activity)
            ->instance();

        return array_keys($component->getMountedAction()?->getVisibleModalFooterActions() ?? []);
    };

    // The same list outside the drawer still offers it, so the drawer is what removes it.
    expect($footerActions(false))->toContain('revertActivity')
        ->and($footerActions(true))->not->toContain('revertActivity');
});

it('leaves the subject column and the subject, person and event filters out of the History drawer', function (): void {
    $page = Page::factory()->createOne(['name' => 'Tracked page']);

    Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])
        ->assertTableColumnVisible('subject_type')
        ->assertTableFilterVisible('area');

    Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class, 'inEditorDrawer' => true])
        ->assertTableColumnHidden('subject_type')
        ->assertTableFilterHidden('area')
        ->assertTableFilterHidden('person')
        ->assertTableFilterHidden('event')
        ->assertTableFilterVisible('source');
});

it('leaves deleting activity entries out of the History drawer', function (): void {
    Permission::findOrCreate('activity_log.delete');
    test()->authenticatedUser()->givePermissionTo('activity_log.delete');
    $page = Page::factory()->createOne(['name' => 'Tracked page']);
    $activity = revertablePageActivity($page);

    // The same list outside the drawer still offers it, so the drawer is what removes it.
    Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class])
        ->assertTableActionVisible('deleteActivity', $activity);

    Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditPage::class, 'inEditorDrawer' => true])
        ->assertTableActionHidden('deleteActivity', $activity);
});
