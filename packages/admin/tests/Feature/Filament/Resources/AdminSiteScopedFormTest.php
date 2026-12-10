<?php

declare(strict_types=1);
use Capell\Admin\Actions\Redirects\BuildRedirectAdviceAction;
use Capell\Admin\Filament\Actions\Page\CreatePageAction;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\PageUrls\Pages\ManagePageUrls;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Tests\Fixtures\Models\SiteScopedFormTestUser;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/** @param SupportCollection<int, int> $assignedSiteIds */
function createScopedUserForAdminSiteScopedFormTest(SupportCollection $assignedSiteIds): Authenticatable
{
    config()->set('auth.providers.users.model', SiteScopedFormTestUser::class);

    $user = new SiteScopedFormTestUser;
    $user->forceFill([
        'name' => 'Scoped Form User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);
    $user->save();

    SiteScopedFormTestUser::rememberAssignedSiteIds((int) $user->getKey(), $assignedSiteIds);

    return $user->refresh();
}

beforeEach(function (): void {
    Gate::before(fn (): bool => true);
});

it('rejects creating page urls for unassigned sites', function (): void {
    $assignedSite = Site::factory()->withTranslations()->create();
    $otherLanguage = Language::factory()->createOne();
    $otherSite = Site::factory()
        ->language($otherLanguage)
        ->has(SiteDomain::factory()->state(['language_id' => $otherLanguage->getKey()]))
        ->withTranslations($otherLanguage)
        ->create();
    $otherPage = Page::factory()->recycle($otherSite)->withTranslations($otherLanguage)->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    Livewire::test(ManagePageUrls::class)
        ->assertSuccessful()
        ->callAction('create', data: [
            'site_id' => $otherSite->getKey(),
            'language_id' => $otherLanguage->getKey(),
            'pageable_type' => $otherPage->getMorphClass(),
            'pageable_id' => $otherPage->getKey(),
            'url' => '/unassigned-page-url',
        ])
        ->assertHasFormErrors(['site_id']);
});

it('rejects creating redirects for unassigned sites', function (): void {
    $assignedSite = Site::factory()->withTranslations()->create();
    $otherLanguage = Language::factory()->createOne();
    $otherSite = Site::factory()
        ->language($otherLanguage)
        ->has(SiteDomain::factory()->state(['language_id' => $otherLanguage->getKey()]))
        ->withTranslations($otherLanguage)
        ->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->callAction('create', data: [
            'site_id' => $otherSite->getKey(),
            'language_id' => $otherLanguage->getKey(),
            'url' => '/unassigned-redirect',
            'target_url' => '/target',
            'status_code' => 301,
        ])
        ->assertHasFormErrors(['site_id']);
});

it('rejects creating redirects when the language is not attached to the selected site', function (): void {
    $siteLanguage = Language::factory()->createOne();
    $otherLanguage = Language::factory()->createOne();
    $site = Site::factory()
        ->language($siteLanguage)
        ->has(SiteDomain::factory()->state(['language_id' => $siteLanguage->getKey()]))
        ->withTranslations($siteLanguage)
        ->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$site->getKey()])));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->callAction('create', data: [
            'site_id' => $site->getKey(),
            'language_id' => $otherLanguage->getKey(),
            'url' => '/wrong-language-redirect',
            'target_url' => '/target',
            'status_code' => 301,
        ])
        ->assertHasFormErrors(['language_id']);
});

it('rejects creating redirects with unsafe target urls', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $language = $site->language;

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$site->getKey()])));

    Livewire::test(ManageRedirects::class)
        ->assertSuccessful()
        ->callAction('create', data: [
            'site_id' => $site->getKey(),
            'language_id' => $language->getKey(),
            'url' => '/unsafe-target-redirect',
            'target_url' => 'javascript:alert(1)',
            'status_code' => 301,
        ])
        ->assertHasFormErrors(['target_url']);
});

it('rejects creating pages with a layout owned by another site', function (): void {
    $assignedSite = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    $otherLayout = Layout::factory()->site($otherSite)->create();
    $type = Blueprint::factory()->page()->default()->create();

    $assignedPage = Page::factory()->site($assignedSite)->withTranslations()->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    Livewire::test(EditPage::class, ['record' => $assignedPage->getRouteKey()])
        ->assertSuccessful()
        ->mountAction(TestAction::make(CreatePageAction::class))
        ->set('mountedActions.0.data.translations', [])
        ->set('mountedActions.0.data.site_id', $assignedSite->getKey())
        ->set('mountedActions.0.data.layout_id', $otherLayout->getKey())
        ->set('mountedActions.0.data.blueprint_id', $type->getKey())
        ->set('mountedActions.0.data.name', 'Cross-site layout page')
        ->callMountedAction()
        ->assertHasFormErrors(['layout_id']);
});

it('ignores a parent smuggled into New page and creates a top-level draft in the assigned site', function (string $surface): void {
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    config()->set('capell-admin.dashboard.guided_setup.redirect', false);

    $assignedSite = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    Layout::factory()->site($assignedSite)->create();
    $otherParent = Page::factory()->site($otherSite)->withTranslations()->create();
    Blueprint::factory()->page()->default()->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    Livewire::test($surface)
        ->mountAction('create')
        ->set('mountedActions.0.data.parent_id', $otherParent->getKey())
        ->set('mountedActions.0.data.name', 'Smuggled parent page')
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $page = Page::query()->where('name', 'Smuggled parent page')->sole();

    expect($page->parent_id)->toBeNull()
        ->and($page->site_id)->toBe($assignedSite->getKey());
})->with(['pages list' => ListPages::class, 'dashboard' => CapellDashboard::class]);

it('refuses a New page site the editor is not assigned to', function (string $surface): void {
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    config()->set('capell-admin.dashboard.guided_setup.redirect', false);

    $assignedSite = Site::factory()->withTranslations()->create();
    $otherSite = Site::factory()->withTranslations()->create();
    Layout::factory()->site($assignedSite)->create();
    Layout::factory()->site($otherSite)->create();
    Blueprint::factory()->page()->default()->create();

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    Livewire::test($surface)
        ->mountAction('create')
        ->set('mountedActions.0.data.site_id', $otherSite->getKey())
        ->set('mountedActions.0.data.name', 'Other site page')
        ->callMountedAction()
        ->assertHasFormErrors(['site_id']);

    expect(Page::query()->where('name', 'Other site page')->exists())->toBeFalse();
})->with(['pages list' => ListPages::class, 'dashboard' => CapellDashboard::class]);

it('does not reveal redirect chain advice for sites the editor cannot access', function (): void {
    $assignedSite = Site::factory()->withTranslations()->create();
    $otherLanguage = Language::factory()->createOne();
    $otherSite = Site::factory()
        ->language($otherLanguage)
        ->has(SiteDomain::factory()->state(['language_id' => $otherLanguage->getKey()]))
        ->withTranslations($otherLanguage)
        ->create();

    PageUrl::query()->create([
        'site_id' => $otherSite->getKey(),
        'language_id' => $otherLanguage->getKey(),
        'url' => '/middle',
        'target_url' => '/secret-destination',
        'status_code' => 301,
        'status' => true,
        'type' => UrlTypeEnum::Redirect->value,
        'is_manual' => true,
    ]);

    test()->actingAs(createScopedUserForAdminSiteScopedFormTest(collect([$assignedSite->getKey()])));

    expect(BuildRedirectAdviceAction::run('/old', '/middle', $otherSite->getKey(), $otherLanguage->getKey()))->toBe([]);
});
