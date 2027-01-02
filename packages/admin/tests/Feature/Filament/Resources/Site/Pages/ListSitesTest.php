<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\Table\ReplicateSiteAction;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Livewire\Livewire;

use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertSoftDeleted;

uses(CreatesAdminUser::class)
    ->group('site');

beforeEach(function (): void {
    test()->actingAsAdmin();
    Blueprint::factory()->site()->default()->create();
});

it('can list sites', function (): void {
    $sites = Site::factory()->count(5)->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->assertSee(__('capell-admin::table.site_type'))
        ->assertCanSeeTableRecords($sites);
});

it('can list a site when its theme has been deleted', function (): void {
    $site = Site::factory()->createOne();
    $site->theme->delete();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->toggleAllTableColumns()
        ->assertCanSeeTableRecords([$site]);
});

it('escapes site translation previews before rendering content column', function (): void {
    Site::factory()
        ->withTranslations(data: [
            'title' => 'Title <script>alert(1)</script>',
            'content' => 'Content <script>alert(2)</script>',
        ])
        ->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->toggleAllTableColumns()
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('<script>alert(2)</script>');
});

it('can search sites', function (): void {
    $sites = Site::factory()
        ->sequence(fn (Sequence $sequence): array => ['name' => sprintf('Language(%d)', $sequence->index)])
        ->count(3)
        ->create();

    $name = $sites->random()->name;

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->searchTable($name)
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords($sites->where('name', $name))
        ->assertCanNotSeeTableRecords($sites->where('name', '!=', $name));
});

it('can sort sites', function (): void {
    $sites = Site::factory()
        ->sequence(fn (Sequence $sequence): array => [
            'name' => sprintf('Site %02d', $sequence->index),
        ])
        ->count(5)
        ->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->assertCountTableRecords(5)
        ->sortTable('name')
        ->assertCanSeeTableRecords($sites->sortBy('name'), inOrder: true);
});

it('says before a site is copied what the copy shares and what stays behind', function (string $locale, array $shared, array $behind): void {
    app()->setLocale($locale);
    $site = Site::factory()->createOne();

    Livewire::test(ListSites::class)
        ->mountAction(TestAction::make(ReplicateSiteAction::class)->table($site))
        ->assertMountedActionModalSee([...$shared, ...$behind]);
})->with([
    'English' => ['en', ['ayouts', 'ections'], ['rticles']],
    'German' => ['de', ['ayouts', 'bschnitte'], ['rtikel']],
]);

it('can replicate site', function (): void {
    $site = Site::factory()->createOne();

    $language = Language::factory()->createOne();

    $name = fake()->unique()->name();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(
            TestAction::make(ReplicateSiteAction::class)->table($site),
            data: [
                'name' => $name,
                'language_id' => $site->language_id,
                'languages' => [$language->getKey()],
            ],
        )
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->fillForm([
            'site_domains' => [
                [
                    'url' => 'http://localhost',
                    'language_id' => $site->language_id,
                    'default' => true,
                ],
                [
                    'url' => 'http://example.test',
                    'language_id' => $language->getKey(),
                    'default' => false,
                ],
            ],
        ])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(2);

    expect(Site::query()->count())->toBe(2)
        ->and(Site::query()->firstWhere('name', $name))
        ->toBeInstanceOf(Site::class)
        ->name->toBe($name)
        ->language_id->toBe($site->language_id)
        ->siteDomains->count()->toBe(2)
        ->siteDomains->firstWhere('default', true)
        ->domain->toBe('localhost')
        ->language_id->toBe($site->language_id);
});

it('groups related theme and blueprint editing actions for sites', function (): void {
    $theme = Theme::factory()->createOne(['name' => 'Site theme']);
    $blueprint = Blueprint::factory()->site()->createOne(['name' => 'Site blueprint']);
    $site = Site::factory()->theme($theme)->type($blueprint)->createOne();

    $component = Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->mountTableAction('edit-theme', $site)
        ->assertMountedActionModalSee(__('capell-admin::button.edit_theme'));

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->mountTableAction('edit-blueprint', $site)
        ->assertMountedActionModalSee('Edit Site Blueprint');

    $groupedActions = collect($component->instance()->getTable()->getRecordActions())
        ->whereInstanceOf(ActionGroup::class)
        ->flatMap(fn (ActionGroup $group): array => array_keys($group->getFlatActions()))
        ->all();

    expect($groupedActions)->toContain('edit-theme', 'edit-blueprint');
});

it('saves the theme and the page type opened from a site row, and leaves the site alone', function (): void {
    Blueprint::factory()->theme()->default()->create();
    $theme = Theme::factory()->createOne(['name' => 'Site theme']);
    $blueprint = Blueprint::factory()->site()->createOne(['name' => 'Site blueprint']);
    $site = Site::factory()->theme($theme)->type($blueprint)->createOne(['name' => 'Harbour']);

    Livewire::test(ListSites::class)
        ->callTableAction('edit-theme', $site, ['name' => 'Renamed theme'])
        ->assertHasNoTableActionErrors()
        ->callTableAction('edit-blueprint', $site, ['name' => 'Renamed blueprint'])
        ->assertHasNoTableActionErrors();

    expect($theme->refresh()->name)->toBe('Renamed theme')
        ->and($blueprint->refresh()->name)->toBe('Renamed blueprint')
        ->and($blueprint->getRawOriginal('type'))->toBe('site')
        ->and($site->refresh()->name)->toBe('Harbour');
});

it('keeps the colour changed in the theme opened from a site row', function (): void {
    Blueprint::factory()->theme()->default()->create();
    $theme = Theme::factory()->createOne(['meta' => ['editor' => ['brand' => ['primaryColor' => '#1d4ed8', 'accentColor' => '#b91c1c']]]]);
    $site = Site::factory()->theme($theme)->createOne();

    Livewire::test(ListSites::class)
        ->mountTableAction('edit-theme', $site)
        ->assertSchemaStateSet(['meta.editor.brand.primaryColor' => '#1d4ed8', 'meta.editor.brand.accentColor' => '#b91c1c'])
        ->fillForm(['meta' => ['editor' => ['brand' => ['primaryColor' => '#123456']]]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(data_get($theme->refresh()->meta, 'editor.brand.primaryColor'))->toBe('#123456')
        ->and(data_get($theme->meta, 'editor.brand.accentColor'))->toBe('#b91c1c');
});

it('can delete site', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(TestAction::make(DeleteAction::class)->table($site))
        ->assertHasNoFormErrors()
        ->assertCountTableRecords(0);

    assertSoftDeleted($site, ['id' => $site->id]);
});

it('site delete modal warns about affected pages', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    Page::factory()->site($site)->layout($layout)->withTranslations()->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->mountAction(TestAction::make(DeleteAction::class)->table($site))
        ->assertMountedActionModalSee('1 page');
});

it('bulk site delete modal warns about aggregate affected pages', function (): void {
    $sites = Site::factory()->count(2)->withTranslations()->create();

    $sites->each(function (Site $site): void {
        $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);

        Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    });

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->selectTableRecords($sites)
        ->mountAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertMountedActionModalSee('2 pages');
});

it('site table delete action cascades through site-owned records', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $layout = Layout::factory()->createOne(['site_id' => $site->getKey()]);
    $page = Page::factory()->site($site)->layout($layout)->withTranslations()->create();
    $pageUrl = PageUrl::factory()
        ->site($site)
        ->page($page)
        ->state(['language_id' => $site->language_id])
        ->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->callAction(TestAction::make(DeleteAction::class)->table($site))
        ->assertHasNoFormErrors();

    assertSoftDeleted($site);
    assertSoftDeleted($layout);
    assertSoftDeleted($page);
    assertSoftDeleted($pageUrl);
});

it('can group delete sites', function (): void {
    $site = Site::factory()->default()->create();
    $sites = Site::factory()->count(5)->create();

    Livewire::test(ListSites::class)
        ->assertSuccessful()
        ->selectTableRecords($sites)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertHasNoFormErrors();

    assertModelExists($site);

    foreach ($sites as $deletedSite) {
        assertSoftDeleted($deletedSite, ['id' => $deletedSite->id]);
    }
});
