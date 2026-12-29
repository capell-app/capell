<?php

declare(strict_types=1);

use Capell\Admin\Data\Dashboard\DashboardScopePreferenceData;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('follows the header site rather than a saved or tampered site filter', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $user = test()->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardScope($user, new DashboardScopePreferenceData($other->id, null));

    session()->put('capell.current_site_id', $site->id);

    Livewire::test(CapellDashboard::class)
        ->assertSet('filters.site_id', $site->id)
        ->set('filters.site_id', 'invalid')
        ->assertSet('filters.site_id', $site->id);
    expect($store->dashboardScope($user)?->siteId)->toBe($site->id);
});

it('offers only languages belonging to the selected site', function (): void {
    test()->actingAsAdmin();
    $english = Language::factory()->createOne(['code' => 'en', 'name' => 'English', 'status' => true]);
    $welsh = Language::factory()->createOne(['code' => 'cy', 'name' => 'Welsh', 'status' => true]);
    $french = Language::factory()->createOne(['code' => 'fr', 'name' => 'French', 'status' => true]);
    $site = Site::factory()->createOne(['language_id' => $english->id]);
    SiteDomain::factory()->site($site)->createOne(['language_id' => $welsh->id]);
    Site::factory()->createOne(['language_id' => $french->id]);
    session()->put('capell.current_site_id', $site->id);

    $field = Livewire::test(CapellDashboard::class)->instance()->getFiltersForm()->getFlatFields()['language'] ?? null;
    assert($field instanceof Select);

    expect($field->getOptions())->toHaveKeys(['en', 'cy'])->not->toHaveKey('fr');
});

it('reads the workspace scope and pinned links with one schema lookup', function (): void {
    $this->actingAsAdmin();
    $actor = $this->authenticatedUser();
    $store = resolve(AdminWorkspacePreferenceStore::class);
    $store->saveDashboardScope($actor, new DashboardScopePreferenceData(17, 'en'));
    $store->togglePin($actor, 'pages', ['pages']);

    app()->forgetScopedInstances();

    $connection = DB::connection();
    $connection->enableQueryLog();
    $connection->flushQueryLog();

    expect(resolve(AdminWorkspacePreferenceStore::class)->dashboardScope($actor)?->siteId)->toBe(17);
    $firstReadQueryCount = count($connection->getQueryLog());
    expect($firstReadQueryCount)->toBeGreaterThan(0);

    expect(resolve(AdminWorkspacePreferenceStore::class)->read($actor)['pinned'])->toBe(['pages'])
        ->and(resolve(AdminWorkspacePreferenceStore::class)->dashboardScope($actor)?->language)->toBe('en');

    expect($connection->getQueryLog())->toHaveCount($firstReadQueryCount);
});
