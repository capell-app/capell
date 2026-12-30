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
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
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

    activity()
        ->performedOn($page)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Old tracked page'],
            'attributes' => ['name' => 'Tracked page'],
        ])
        ->log('updated tracked page');

    activity()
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
        ->assertSee('Name changed')
        ->assertSee('tracked')
        ->assertDontSee('other');
});

it('never gives activity a tab of its own', function (): void {
    $resources = Filament::getPanel('admin')?->getResources() ?? [];

    expect($resources)->toContain(SiteResource::class, LayoutResource::class, PageResource::class);

    foreach ($resources as $resource) {
        expect($resource::getRelations())->not->toContain(ActivityHistoryRelationManager::class);
    }
});

it('opens the activity of a site or layout from its More menu', function (string $modelClass, string $pageClass): void {
    $record = $modelClass::factory()->createOne();
    $record->update(['name' => 'Renamed for its activity']);

    Livewire::test($pageClass, ['record' => $record->getKey()])
        ->assertActionVisible('activity')
        ->mountAction('activity')
        ->assertActionMounted('activity')
        ->assertSeeLivewire(ActivityHistoryRelationManager::class);
})->with([
    'site' => [Site::class, EditSite::class],
    'layout' => [Layout::class, EditLayout::class],
]);

it('records layout and site activity for the history relation', function (string $modelClass, string $pageClass): void {
    $record = $modelClass::factory()->createOne();
    $record->update(['name' => 'History tracked ' . class_basename($record)]);

    $activity = Activity::query()
        ->whereMorphedTo('subject', $record)
        ->where('event', 'updated')
        ->latest('id')
        ->firstOrFail();

    Livewire::test(ActivityHistoryRelationManager::class, [
        'ownerRecord' => $record,
        'pageClass' => $pageClass,
    ])
        ->assertSuccessful()
        ->assertSeeHtml('activity-' . $activity->id . '"');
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
        ->assertSee(__('capell-admin::activity.nobody_yet'))
        ->call('show', true)
        ->assertSee(__('capell-admin::activity.relation_empty_heading'));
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

function activityTimeline(Page|Site $record, bool $inEditorDrawer = false): Testable
{
    return Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $record, 'pageClass' => $record instanceof Page ? EditPage::class : EditSite::class, 'inEditorDrawer' => $inEditorDrawer]);
}

it('offers no revert from the page editor History drawer, where the versions list restores', function (): void {
    $page = Page::factory()->createOne(['name' => 'Tracked page']);
    $activity = revertablePageActivity($page);
    $label = __('capell-admin::activity.revert_selected');

    // The same timeline outside the drawer still offers it, so the drawer is what removes it.
    activityTimeline($page)->assertSee($label);
    activityTimeline($page, inEditorDrawer: true)->assertDontSee($label)
        ->call('mountAction', 'revertActivity', ['activity' => $activity->id])
        ->assertForbidden();
});

it('puts a chosen field back from the timeline, and only for a change of this record', function (): void {
    Permission::findOrCreate('activity_log.revert');
    test()->authenticatedUser()->givePermissionTo('activity_log.revert');
    $site = Site::factory()->createOne(['name' => 'First name']);
    $site->update(['name' => 'Second name']);

    $activity = Activity::query()->whereMorphedTo('subject', $site)->where('event', 'updated')->latest('id')->firstOrFail();

    activityTimeline(Site::factory()->createOne())
        ->call('mountAction', 'revertActivity', ['activity' => $activity->id])
        ->assertNotFound();
    expect($site->refresh()->name)->toBe('Second name');

    activityTimeline($site)
        ->callAction(TestAction::make('revertActivity')->arguments(['activity' => $activity->id]), ['selectedPaths' => ['name']])
        ->assertHasNoActionErrors();
    expect($site->refresh()->name)->toBe('First name');
});

it('groups what happened by day, newest first, with who did it and when', function (): void {
    $this->travelTo('2027-03-10 12:00:00');
    $site = Site::factory()->createOne();
    Activity::query()->delete();

    foreach (['2027-03-01 09:05:00' => 'Oldest name', '2027-03-09 10:10:00' => 'Middle name', '2027-03-10 11:15:00' => 'Newest name'] as $at => $name) {
        $this->travelTo($at);
        $site->update(['name' => $name]);
    }

    $this->travelTo('2027-03-10 12:00:00');

    activityTimeline($site)
        ->assertSeeInOrder([__('capell-admin::generic.today'), '11:15', 'Newest', __('capell-admin::generic.yesterday'), '10:10', 'Middle', 'Monday 1 Mar 2027', '09:05', 'Oldest'])
        ->assertSee(test()->authenticatedUser()->name);
});

it('tells changes to the words of a site too', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    Activity::query()->delete();
    $site->translations()->sole()->update(['title' => 'A better title']);

    activityTimeline($site)->assertSee('A better title');
});

it('leaves out what the system did until asked for everything', function (): void {
    $site = Site::factory()->createOne();
    Activity::query()->delete();
    activity()->byAnonymous()->performedOn($site)->event('updated')->log('Nightly tidy up');

    activityTimeline($site)
        ->assertDontSee('Nightly tidy up')
        ->call('show', true)
        ->assertSee('Nightly tidy up')
        ->assertSee(__('capell-admin::dashboard.activity_system'));
});

it('shows older changes on request, with the same number of questions to the database however many there are', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    Activity::query()->delete();
    $questions = function () use ($site): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        activityTimeline(Site::query()->whereKey($site->id)->sole());
        DB::disableQueryLog();

        // The role of a person is asked once in a request, but again after every write, as here (RequestReadMemo).
        return count(array_filter(DB::getQueryLog(), static fn (array $question): bool => preg_match('/roles|sqlite_master/', (string) $question['query']) !== 1));
    };
    $rename = function (int $from, int $to) use ($site): void {
        foreach (range($from, $to) as $number) {
            $site->update(['name' => sprintf('Name%03d', $number)]);
            $site->translations()->sole()->update(['title' => sprintf('Title%03d', $number)]);
        }
    };

    $rename(1, 2);
    $few = $questions();
    $rename(3, 15);

    expect($questions())->toBe($few);

    activityTimeline($site)
        ->assertSee('Title015')
        ->assertDontSee('Name003')
        ->call('showMore')
        ->assertSee('Name001')
        ->assertDontSee(__('capell-admin::activity.show_older'));
});

it('closes the timeline to somebody who may no longer see activity', function (): void {
    $site = Site::factory()->createOne();
    $timeline = activityTimeline($site)->assertSuccessful();
    test()->authenticatedUser()->syncRoles([])->syncPermissions([]);

    $timeline->call('showMore')->assertForbidden();
});
