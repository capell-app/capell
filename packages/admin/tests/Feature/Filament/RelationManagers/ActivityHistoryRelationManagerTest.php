<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Activity\ActivityChangeSetBuilder;
use Capell\Admin\Data\Activity\ActivityChangeSetData;
use Capell\Admin\Filament\RelationManagers\ActivityHistoryRelationManager;
use Capell\Admin\Filament\RelationManagers\EventSourcedHistoryRelationManager;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Support\Activity\DefaultActivityChangeSetBuilder;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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

function siteEditorWhoSeesActivity(Site $site): void
{
    Permission::findOrCreate('ViewAny:Activity');
    $editor = test()->createUserWithPermission(['ViewAny:Activity']);
    $editor->assignedSiteIds = collect([$site->id]);

    test()->actingAs($editor);
}

function activityTimeline(Page|Site $record): Testable
{
    return Livewire::test(ActivityHistoryRelationManager::class, ['ownerRecord' => $record, 'pageClass' => $record instanceof Page ? EditPage::class : EditSite::class]);
}

afterEach(function (): void {
    FilamentTimezone::set();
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

it('shows older changes on request, with the same number of questions to the database however many there are', function (bool $isAdministrator): void {
    $site = Site::factory()->withTranslations()->createOne();
    Activity::query()->delete();

    if (! $isAdministrator) {
        siteEditorWhoSeesActivity($site);
    }

    $questions = function () use ($site): int {
        // A request of its own, which remembers what it asked about this person until something is written.
        DB::connection()->forgetRecordModificationState();
        $request = Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST);
        $request->headers->set('X-Livewire', 'true');
        $request->setRouteResolver(static fn (): Route => new Route('POST', '/livewire/update', []));

        app()->instance('request', $request);
        DB::flushQueryLog();
        DB::enableQueryLog();
        activityTimeline(Site::query()->whereKey($site->id)->sole());
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $rename = function (int $from, int $to) use ($site): void {
        foreach (range($from, $to) as $number) {
            $site->update(['name' => sprintf('Name%03d', $number)]);
            $site->translations()->sole()->update(['title' => sprintf('Title%03d', $number)]);
        }
    };

    $rename(1, 2);
    // The first request also fills what is remembered between requests.
    $questions();
    $few = $questions();
    $rename(3, 15);

    expect($questions())->toBe($few);

    activityTimeline($site)
        ->assertSee('Title015')
        ->assertDontSee('Name003')
        ->call('showMore')
        ->assertSee('Name001')
        ->assertDontSee(__('capell-admin::activity.show_older'));
})->with(['an administrator' => true, 'an editor of the site' => false]);

it('names the language of words, also of a language that was taken away', function (): void {
    [$german, $french] = [Language::factory()->createOne(['name' => 'German']), Language::factory()->createOne(['name' => 'French'])];
    $site = Site::factory()->withTranslations([$german, $french])->createOne();
    Activity::query()->delete();
    $site->translations()->where('language_id', $french->id)->sole()->update(['title' => 'Bonjour']);
    $site->translations()->where('language_id', $german->id)->sole()->update(['title' => 'Moin']);
    $site->translations()->where('language_id', $german->id)->sole()->delete();
    siteEditorWhoSeesActivity($site);

    activityTimeline($site)->assertSeeInOrder([
        __('capell-admin::activity.language_removed', ['language' => 'German']), '(German)', 'Moin', '(French)', 'Bonjour',
    ]);
});

it('still tells what happened after a language is deleted', function (bool $wordsWereTakenAway): void {
    // Bug caught: the timeline ended in an error, because the words named a language that is gone.
    $language = Language::factory()->createOne(['name' => 'German']);
    $site = Site::factory()->withTranslations([$language])->createOne();
    Activity::query()->delete();
    $words = $site->translations()->where('language_id', $language->id)->sole();
    $words->update(['title' => 'Moin']);

    if ($wordsWereTakenAway) {
        $words->delete();
    }

    $language->delete();

    activityTimeline($site)->assertSee('Moin');
})->with(['with its words' => true, 'and its words stayed' => false]);

it('leaves out an entry that the builder of an extension refuses, and shows the others', function (): void {
    $language = Language::factory()->createOne(['name' => 'German']);
    $site = Site::factory()->withTranslations([$language])->createOne();
    Activity::query()->delete();
    $words = $site->translations()->where('language_id', $language->id)->sole();
    $words->update(['title' => 'Moin']);
    $words->delete();

    $site->update(['name' => 'Harbour']);

    app()->bind('tests.builder', fn (): ActivityChangeSetBuilder => new class implements ActivityChangeSetBuilder
    {
        public function supports(Activity $activity): bool
        {
            return $activity->subject_type === (new Translation)->getMorphClass();
        }

        public function priority(): int
        {
            return 1000;
        }

        public function build(Activity $activity): ActivityChangeSetData
        {
            return resolve(DefaultActivityChangeSetBuilder::class)->build($activity);
        }
    });
    app()->tag('tests.builder', ActivityChangeSetBuilder::TAG);
    siteEditorWhoSeesActivity($site);

    activityTimeline($site)->assertSee('Harbour')->assertDontSee('Moin');
});

it('tells the day and the time in the time zone of the panel', function (): void {
    FilamentTimezone::set('America/New_York');
    $this->travelTo('2027-03-10 02:00:00');
    $site = Site::factory()->createOne();
    Activity::query()->delete();
    $site->update(['name' => 'Late in the evening']);
    $this->travelTo('2027-03-10 12:00:00');

    activityTimeline($site)->assertSeeInOrder([__('capell-admin::generic.yesterday'), '21:00']);
});

it('closes the timeline to somebody who may no longer see activity', function (): void {
    $site = Site::factory()->createOne();
    $timeline = activityTimeline($site)->assertSuccessful();
    test()->authenticatedUser()->syncRoles([])->syncPermissions([]);

    $timeline->call('showMore')->assertForbidden();
});
