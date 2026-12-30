<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Activity\ActivityChangeSetBuilder;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Filament\Resources\Activities\Pages\ListActivities;
use Capell\Admin\Filament\Resources\Activities\Tables\ActivitiesTable;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Tests\Fixtures\Activity\GlobalAuditUser;
use Capell\Admin\Tests\Fixtures\Autoload\PackageActivityChangeSetBuilderForListTest;
use Capell\Admin\Tests\Fixtures\ListKit\RenderedListKitTiles;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('activity');

beforeEach(function (): void {
    Role::findOrCreate(config('capell.roles.editor', 'editor'));
    $user = $this->createUser();
    $user->assignRole(config('capell.roles.editor', 'editor'));
    $user->givePermissionTo([
        Permission::findOrCreate(ResourceEnum::Activity->permission('view_any')),
        Permission::findOrCreate(ResourceEnum::Activity->permission('view')),
    ]);
    // Global audit ownership is independent of the revert/delete permissions below.

    $this->actingAs(GlobalAuditUser::fromUser($user));
});

it('requires activity read permission even for a global audit owner', function (): void {
    $user = $this->createUserWithRole(config('capell.roles.editor', 'editor'));
    $this->actingAs(GlobalAuditUser::fromUser($user));

    Livewire::test(ListActivities::class)->assertForbidden();
});

it('lists decorated activity rows', function (): void {
    $language = Language::factory()->createOne(['name' => 'French']);

    activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords(Activity::query()->whereNotNull('causer_id')->get())
        ->assertSee(__('capell-admin::activity.list_subheading'))
        ->assertSee('updated language')
        ->assertSee('Language: French')
        ->assertSeeHtml('href="' . e(LanguageResource::getUrl('index')) . '"');
});

it('shows a bare event word as plain English instead of the raw event name', function (): void {
    $language = Language::factory()->createOne(['name' => 'French']);

    activity()->performedOn($language)->event('updated')->log('updated');

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertSee('Updated')
        ->assertDontSeeHtml('>updated<')
        ->assertDontSee('Language #French');
});

it('links translation activity to the translatable resource', function (): void {
    $language = Language::factory()->createOne(['name' => 'French']);
    $page = Page::factory()->createOne(['name' => 'Translated page']);
    $translation = Translation::factory()
        ->language($language)
        ->translatable($page)
        ->createOne(['title' => 'Translated title']);

    activity()
        ->performedOn($translation)
        ->event('updated')
        ->withProperties([
            'old' => ['title' => 'Old translated title'],
            'attributes' => ['title' => 'Translated title'],
        ])
        ->log('updated translation');

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertSee('updated translation')
        ->assertSee('Translation')
        ->assertSeeHtml('href="' . e(PageResource::getUrl('edit', ['record' => $page])) . '"');
});

it('opens when translations of a media file, a language and a page are in the log', function (): void {
    $french = Language::factory()->createOne(['name' => 'French']);

    $page = Page::factory()->createOne(['name' => 'Opening times']);

    foreach ([
        Media::factory()->createOne(['name' => 'Farm shop photo', 'model_type' => $page->getMorphClass(), 'model_id' => $page->getKey()]),
        Language::factory()->createOne(['name' => 'Welsh']),
        $page,
    ] as $record) {
        $translation = Translation::factory()->language($french)->translatable($record)->createOne();
        activity()->performedOn($translation)->event('updated')->log('updated translation');
    }

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertSee('Farm shop photo')
        ->assertSee('Welsh')
        ->assertSee('Opening times');
});

it('reads the types of translated pages in the same number of queries, however many are in the log', function (): void {
    $french = Language::factory()->createOne(['name' => 'French']);
    $typeReads = function (int $pages) use ($french): int {
        $translations = Page::factory()->count($pages)->create()
            ->map(fn (Page $page): Translation => Translation::factory()->language($french)->translatable($page)->createOne());

        Activity::query()->delete();
        $translations->each(fn (Translation $translation): mixed => activity()->performedOn($translation)->event('updated')->log('updated translation'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListActivities::class)->assertSuccessful()->assertCountTableRecords($pages);
        DB::disableQueryLog();

        $types = 'from ' . DB::connection()->getQueryGrammar()->wrapTable('blueprints');

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], $types))->count();
    };

    // The first opening also fills what later ones find ready.
    $typeReads(1);
    $one = $typeReads(1);

    expect($one)->toBeGreaterThan(0)
        ->and($typeReads(4))->toBe($one);
});

it('does not expose an open resource action for activity without a linked subject', function (): void {
    $activity = activity()
        ->event('updated')
        ->log('system activity without subject');

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertSee('system activity without subject')
        ->mountTableAction('viewActivity', $activity)
        ->assertMountedActionModalSee(__('capell-admin::activity.no_field_changes'))
        ->assertMountedActionModalSee(__('capell-admin::activity.no_change_details'))
        ->assertActionDoesNotExist('openSubject');
});

it('hides revert actions from users without the activity log revert permission', function (): void {
    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->assertActionDoesNotExist('revertActivity');
});

it('shows revert actions to users with the activity log revert permission', function (): void {
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('activity_log.revert'), Permission::findOrCreate('Update:Language'));

    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->assertActionVisible('revertActivity');
});

it('offers no revert action to somebody who may not change that record', function (): void {
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('activity_log.revert'));

    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->assertActionDoesNotExist('revertActivity');
});

it('reverts only selected fields from the activity modal', function (): void {
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('activity_log.revert'), Permission::findOrCreate('Update:Language'));

    $language = Language::factory()->createOne([
        'name' => 'French',
        'code' => 'fr',
    ]);

    $activity = activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais', 'code' => 'fra'],
            'attributes' => ['name' => 'French', 'code' => 'fr'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->callAction('revertActivity', [
            'selectedPaths' => ['name'],
        ])
        ->assertNotified(__('capell-admin::activity.reverted'));

    expect($language->refresh()->name)->toBe('Francais')
        ->and($language->code)->toBe('fr');
});

it('shows skipped field summaries from modal revert notifications', function (): void {
    test()->authenticatedUser()->givePermissionTo(Permission::findOrCreate('activity_log.revert'), Permission::findOrCreate('Update:Language'));

    $language = Language::factory()->createOne(['name' => 'French']);

    $activity = activity()
        ->performedOn($language)
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    $language->update(['name' => 'French updated again']);

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->callAction('revertActivity', [
            'selectedPaths' => ['name'],
        ])
        ->assertNotified(__('capell-admin::activity.revert_failed'));
});

it('renders package change set builders in the activity modal', function (): void {
    PackageActivityChangeSetBuilderForListTest::$buildCount = 0;
    app()->tag([PackageActivityChangeSetBuilderForListTest::class], ActivityChangeSetBuilder::TAG);

    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->assertMountedActionModalSee('Package summary')
        ->assertMountedActionModalSee('Package Headline');
});

it('extracts nested JSON differences in the activity modal', function (): void {
    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => [
                'nodes' => [
                    [
                        'title' => 'Publishing model',
                        'route' => 'platform',
                    ],
                ],
            ],
            'attributes' => [
                'nodes' => [
                    [
                        'title' => 'Editor journey',
                        'route' => 'platform',
                    ],
                    [
                        'title' => 'Reusable layouts',
                        'route' => 'layout-builder',
                    ],
                ],
            ],
        ])
        ->log('updated section');

    Livewire::test(ListActivities::class)
        ->mountTableAction('viewActivity', $activity)
        ->assertMountedActionModalSeeHtml('data-capell-activity-details')
        ->assertMountedActionModalSee(__('capell-admin::activity.changed_inside'))
        ->assertMountedActionModalSee('Nodes / #1 / Title')
        ->assertMountedActionModalSee('Publishing model')
        ->assertMountedActionModalSee('Editor journey')
        ->assertMountedActionModalSee('Nodes / #2 / Title')
        ->assertMountedActionModalSee('Reusable layouts');
});

it('caches change sets per activity row during table rendering', function (): void {
    Activity::query()->delete();
    PackageActivityChangeSetBuilderForListTest::$buildCount = 0;
    app()->tag([PackageActivityChangeSetBuilderForListTest::class], ActivityChangeSetBuilder::TAG);

    activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->assertSuccessful()
        ->assertSee('Package summary')
        ->assertSee('Package resource');

    expect(PackageActivityChangeSetBuilderForListTest::$buildCount)->toBe(1);
});

it('hides delete actions from users without the activity log delete permission', function (): void {
    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    Livewire::test(ListActivities::class)
        ->assertTableActionHidden('deleteActivity', record: $activity);
});

it('deletes activity log entries from the table for permitted users', function (): void {
    Permission::findOrCreate('activity_log.delete');
    test()->authenticatedUser()->givePermissionTo('activity_log.delete');

    $activity = activity()
        ->performedOn(Language::factory()->createOne(['name' => 'French']))
        ->event('updated')
        ->withProperties([
            'old' => ['name' => 'Francais'],
            'attributes' => ['name' => 'French'],
        ])
        ->log('updated language');

    assert($activity instanceof Activity);

    Livewire::test(ListActivities::class)
        ->assertTableActionVisible('deleteActivity', record: $activity)
        ->callTableAction('deleteActivity', record: $activity)
        ->assertNotified(__('capell-admin::activity.deleted'));

    expect(Activity::query()->whereKey($activity->getKey())->exists())->toBeFalse();
});

it('labels the activity trail as an activity log', function (): void {
    expect(ActivityResource::getNavigationLabel())->toBe('Activity Log')
        ->and(ActivityResource::getPluralModelLabel())->toBe('activity log');
});

it('badges workspace activity in navigation', function (): void {
    activity()
        ->event('updated')
        ->withProperties(['workspace_id' => 123])
        ->log('updated workspace draft');

    activity()
        ->event('updated')
        ->withProperties(['workspace_id' => null])
        ->log('updated public page');

    expect(ActivityResource::getNavigationBadge())->toBe('1')
        ->and(ActivityResource::getNavigationBadgeColor())->toBe('warning');
});

/**
 * The activity tiles as a person sees them: label => [count, link query].
 *
 * @return array<string, array{count: string, query: array<int|string, mixed>}>
 */
function activityListKitTiles(): array
{
    Cache::flush();

    $html = Livewire::test(ListKitStatsWidget::class, ['resource' => ActivityResource::class])->html();
    $tiles = [];

    foreach (RenderedListKitTiles::counts($html) as $label => $count) {
        $tiles[$label] = ['count' => $count, 'query' => RenderedListKitTiles::linkQuery($html, $label)];
    }

    return $tiles;
}

it('keeps the system entries out of the list until they are asked for', function (): void {
    $mine = activity()->causedBy(auth()->user())->log('edited by a person');
    $system = activity()->causedByAnonymous()->log('scheduled task ran');

    Livewire::test(ListActivities::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$system])
        ->filterTable('source', ActivitiesTable::SOURCE_SYSTEM)
        ->assertCanSeeTableRecords([$system])
        ->assertCanNotSeeTableRecords([$mine]);
});

it('counts today, mine and system activity on the tiles and opens the list they counted', function (): void {
    $other = test()->createUser();
    Activity::query()->delete();

    $mine = activity()->causedBy(auth()->user())->log('edited by me');
    $otherEdit = activity()->causedBy($other)->log('edited by someone else');
    $system = activity()->causedByAnonymous()->log('scheduled task ran');
    $old = activity()->causedBy(auth()->user())->log('edited last month');
    assert($old instanceof Activity);
    $old->forceFill(['created_at' => now()->subMonth()])->save();

    $tiles = activityListKitTiles();

    expect(array_map(static fn (array $tile): string => $tile['count'], $tiles))->toBe([
        __('capell-admin::activity.tiles.today') => '3',
        __('capell-admin::activity.tiles.mine') => '2',
        __('capell-admin::activity.tiles.system') => '1',
    ]);

    Livewire::withQueryParams($tiles[__('capell-admin::activity.tiles.mine')]['query'])
        ->test(ListActivities::class)
        ->assertCanSeeTableRecords([$mine, $old])
        ->assertCanNotSeeTableRecords([$otherEdit, $system]);

    Livewire::withQueryParams($tiles[__('capell-admin::activity.tiles.system')]['query'])
        ->test(ListActivities::class)
        ->assertCanSeeTableRecords([$system])
        ->assertCanNotSeeTableRecords([$mine, $otherEdit]);

    Livewire::withQueryParams($tiles[__('capell-admin::activity.tiles.today')]['query'])
        ->test(ListActivities::class)
        ->assertCanSeeTableRecords([$mine, $otherEdit, $system])
        ->assertCanNotSeeTableRecords([$old]);
});

it('filters the list by person and by area', function (): void {
    $language = Language::factory()->createOne(['name' => 'French']);
    $someone = test()->createUser();
    $byMe = activity()->causedBy(auth()->user())->performedOn($language)->log('edited a language');
    $byOther = activity()->causedBy($someone)->log('edited something else');

    Livewire::test(ListActivities::class)
        ->filterTable('person', (string) $someone->getKey())
        ->assertCanSeeTableRecords([$byOther])
        ->assertCanNotSeeTableRecords([$byMe])
        ->removeTableFilters()
        ->filterTable('area', $language->getMorphClass())
        ->assertCanSeeTableRecords([$byMe])
        ->assertCanNotSeeTableRecords([$byOther]);
});
