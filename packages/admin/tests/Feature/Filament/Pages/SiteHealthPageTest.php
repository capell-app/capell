<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Diagnostics\SiteAwareSiteHealthReportExtender;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthStatusFilamentWidget;
use Capell\Admin\Support\Diagnostics\ExtensionHealthSiteHealthWidget;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Enums\PackageCapability;
use Capell\Core\Models\SecurityScanRun;
use Capell\Core\Models\SecurityWeaknessFinding;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Security\SecurityEvidence;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class)->group('diagnostics');

function grantSiteHealthPageAccess(): void
{
    Permission::create(['name' => 'View:SiteHealthPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
}

function fakeOptimizerRuntimeProcesses(): void
{
    resolve(CapellPackageRegistry::class)->register(CapellManifestData::fromArray(capellManifestV3Array(name: 'test/optimizer', overrides: ['capabilities' => [PackageCapability::FrontendOptimizer->value]])));
    $nodeProcess = Mockery::mock(Process::class);
    $nodeProcess->shouldReceive('run')->atLeast()->once();
    $nodeProcess->shouldReceive('isSuccessful')->atLeast()->once()->andReturnTrue();
    $nodeProcess->shouldReceive('getOutput')->atLeast()->once()->andReturn("v22.0.0\n");

    $playwrightProcess = Mockery::mock(Process::class);
    $playwrightProcess->shouldReceive('run')->atLeast()->once();
    $playwrightProcess->shouldReceive('isSuccessful')->atLeast()->once()->andReturnTrue();
    $playwrightProcess->shouldReceive('getOutput')->atLeast()->once()->andReturn("Version 1.52.0\n");

    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldReceive('make')->with(['node', '--version'], base_path())->atLeast()->once()->andReturn($nodeProcess);
    $factory->shouldReceive('make')->with(['npx', 'playwright', '--version'], base_path())->atLeast()->once()->andReturn($playwrightProcess);
    app()->instance(ProcessFactoryInterface::class, $factory);
}

function createSiteScopedHealthUser(Site $site): Authenticatable
{
    $user = new class extends Authenticatable implements FilamentUser
    {
        /** @use HasFactory<Factory<self>> */
        use HasFactory;

        public int $siteId;

        public function canAccessPanel(Panel $panel): bool
        {
            return true;
        }

        // @phpstan-ignore missingType.iterableValue (The authorization fake accepts Laravel's intentionally mixed ability payload.)
        public function can(mixed $abilities, mixed $arguments = []): bool
        {
            return $abilities === 'View:SiteHealthPage';
        }

        public function isGlobalAdmin(): bool
        {
            return false;
        }

        /** @return SupportCollection<int, int> */
        public function getAssignedSiteIds(): SupportCollection
        {
            return collect([$this->siteId]);
        }
    };
    $user->siteId = $site->getKey();

    $user->forceFill([
        'name' => 'Site Health Scoped User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);

    return $user;
}

it('uses site health navigation labels', function (): void {
    expect(SiteHealthPage::getNavigationLabel())->toBe(__('capell-admin::navigation.site_health'))
        ->and(resolve(SiteHealthPage::class)->getTitle())->toBe(__('capell-admin::generic.site_health'))
        ->and(resolve(SiteHealthPage::class)->getSubheading())->toBe(__('capell-admin::generic.site_health_info'));
});

it('registers site health in the settings group', function (): void {
    grantSiteHealthPageAccess();

    expect(SiteHealthPage::shouldRegisterNavigation())->toBeTrue()
        ->and(SiteHealthPage::getNavigationGroup())->toBe(NavigationGroupEnum::Settings);
});

it('can not render site health page without permission', function (): void {
    test()->actingAsUser();

    get(SiteHealthPage::getUrl())->assertForbidden();
});

it('renders site health diagnostics for authorized admins', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();

    Site::factory()->createOne();

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.site_health_site'))
        ->assertSee(__('capell-admin::generic.site_health_site_helper'))
        ->assertSee(__('capell-admin::generic.site_health_optimizer'))
        ->assertSee(__('capell-admin::generic.site_health_environment'));
});

it('lists failing checks first with a Fix it link and counts every check', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();
    Site::factory()->createOne();

    $counts = fn (): array => collect(Livewire::test(SiteHealthPage::class)->instance()->summary())->pluck('value', 'label')->all();
    $before = $counts();

    app()->bind('tests.site-health-fix-extender', fn (): SiteHealthReportExtender => new class implements SiteHealthReportExtender
    {
        /** @return list<DiagnosticSectionData> */
        public function sections(): array
        {
            return [new DiagnosticSectionData('Mail', [
                new DiagnosticCheckData(status: 'green', label: 'Mail transport', detail: 'Mail is sending'),
                new DiagnosticCheckData(status: 'amber', label: 'Mail from address', detail: 'Uses the default sender'),
                new DiagnosticCheckData(status: 'red', label: 'Mail queue', detail: 'Mail jobs are failing', remediation: 'Restart the queue worker', fixUrl: 'https://example.test/admin/settings'),
            ])];
        }
    });
    app()->tag('tests.site-health-fix-extender', SiteHealthReportExtender::TAG);

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSeeInOrder(['Mail queue', 'Mail from address'])
        ->assertSee('Fix it')
        ->assertSee('https://example.test/admin/settings')
        ->assertSee('Mail transport');

    $failing = __('capell-admin::list_kit.health.failing');
    $warnings = __('capell-admin::list_kit.health.warnings');
    $passing = __('capell-admin::list_kit.health.passing');
    $after = $counts();

    expect($after[$failing])->toBe($before[$failing] + 1)
        ->and($after[$warnings])->toBe($before[$warnings] + 1)
        ->and($after[$passing])->toBe($before[$passing] + 1);
});

it('shows only a quiet security link on a site with no open security findings', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();
    Site::factory()->createOne();

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertDontSee(__('capell-admin::security.open_security'))
        ->assertSee(__('capell-admin::security.health_quiet_link'))
        ->assertSee(SecurityPage::getUrl());
});

it('links to the security findings only for people who can open them', function (): void {
    Permission::create(['name' => 'View:SiteHealthPage', 'guard_name' => 'web']);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
    fakeOptimizerRuntimeProcesses();
    Site::factory()->createOne();
    $scan = SecurityScanRun::query()->create(['id' => 'health-scan', 'started_at' => now(), 'finished_at' => now(), 'findings_count' => 1, 'source' => 'system:console']);
    SecurityWeaknessFinding::query()->create([
        'weakness_id' => 'test.weakness', 'fingerprint' => hash('sha256', 'health'), 'source' => 'builtin', 'severity' => 'low',
        'status' => 'open', 'title' => 'Test weakness', 'summary' => 'Review this', 'remediable' => false,
        'first_detected_at' => now(), 'last_detected_at' => now(), 'last_detected_scan_id' => $scan->id,
        'evidence' => [], 'evidence_hash' => SecurityEvidence::hash([]),
    ]);

    Livewire::test(SiteHealthPage::class)
        ->assertDontSee(__('capell-admin::security.open_security'))
        ->assertDontSee(__('capell-admin::security.health_quiet_link'));

    Permission::create(['name' => 'View:SecurityPage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SecurityPage');

    Livewire::test(SiteHealthPage::class)
        ->assertSee(trans_choice('capell-admin::security.health_attention', 1, ['count' => 1]))
        ->assertSee(__('capell-admin::security.open_security'))
        ->assertSee(SecurityPage::getUrl());
});

it('shows setup guidance when no sites are available for health checks', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSet('selectedSiteId', null)
        ->assertSee(__('capell-admin::generic.no_sites'))
        ->assertSee(__('capell-admin::generic.site_health_no_sites_description'));
});

it('shows the clean extension health state on the developer dashboard', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();

    expect(collect(resolve(SiteHealthPage::class)->siteHealthWidgets())
        ->contains(fn (mixed $widget): bool => $widget instanceof ExtensionHealthSiteHealthWidget))->toBeTrue();

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::dashboard.extensions_health_all_good'));
});

it('normalises tampered site health selections before report extenders receive them', function (): void {
    $assignedSite = Site::factory()->createOne(['name' => 'Assigned site']);
    $otherSite = Site::factory()->createOne(['name' => 'Other site']);
    test()->actingAs(createSiteScopedHealthUser($assignedSite));
    fakeOptimizerRuntimeProcesses();

    app()->bind('tests.site-health-extender', fn (): SiteHealthReportExtender => new class implements SiteAwareSiteHealthReportExtender
    {
        /** @return list<DiagnosticSectionData> */
        public function sections(): array
        {
            return $this->sectionsForSite(null);
        }

        /** @return list<DiagnosticSectionData> */
        public function sectionsForSite(?int $siteId): array
        {
            return [
                new DiagnosticSectionData(
                    label: 'Scoped diagnostics',
                    checks: [
                        new DiagnosticCheckData(
                            status: 'green',
                            label: 'Selected site',
                            detail: 'Site ' . $siteId,
                        ),
                    ],
                ),
            ];
        }
    });
    app()->tag('tests.site-health-extender', SiteHealthReportExtender::TAG);

    Livewire::test(SiteHealthPage::class)
        ->set('selectedSiteId', $otherSite->getKey())
        ->assertSet('selectedSiteId', $assignedSite->getKey())
        ->assertSee('Site ' . $assignedSite->getKey())
        ->assertDontSee('Site ' . $otherSite->getKey());
});

it('uses configured super admin role names for global site health access', function (): void {
    config()->set('capell.roles.super_admin', 'platform-admin');

    $user = new class extends Authenticatable
    {
        /** @use HasFactory<Factory<self>> */
        use HasFactory;

        public function hasRole(string $role): bool
        {
            return $role === 'platform-admin';
        }
    };

    expect(SiteScope::isGlobalActor($user))->toBeTrue();
});

it('shows site domain context in site health site options', function (): void {
    grantSiteHealthPageAccess();

    $site = Site::factory()->createOne(['name' => 'London']);
    SiteDomain::factory()->createOne([
        'site_id' => $site->getKey(),
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => '/uk',
        'default' => true,
    ]);

    expect(resolve(SiteHealthPage::class)->siteOptions()[$site->getKey()])
        ->toBe('London (https://example.test/uk)');
});

it('renders a useful optimizer artifact location without a local home directory', function (): void {
    grantSiteHealthPageAccess();
    fakeOptimizerRuntimeProcesses();
    config(['app.debug' => false]);
    $originalStorage = storage_path();
    $directory = storage_path('framework/testing/site-health-capture-path');
    app()->useStoragePath($directory);
    File::ensureDirectoryExists(storage_path('app/capell/frontend-optimizer'));
    File::put(storage_path('app/capell/frontend-optimizer/profile.css'), 'body { color: #111; }');

    try {
        Livewire::test(SiteHealthPage::class)
            ->assertSuccessful()
            ->assertSee('storage/app/capell/frontend-optimizer/profile.css')
            ->assertDontSee(base_path(), false);
    } finally {
        app()->useStoragePath($originalStorage);
        File::deleteDirectory($directory);
    }
});

it('authorises the healthy status widget through the health page without adding it to dashboard discovery', function (): void {
    expect(ExtensionHealthStatusFilamentWidget::canView())->toBeFalse();

    grantSiteHealthPageAccess();

    expect(ExtensionHealthStatusFilamentWidget::canView())->toBeTrue()
        ->and(ExtensionHealthStatusFilamentWidget::isDiscovered())->toBeFalse()
        ->and(ExtensionHealthFilamentWidget::canView())->toBeFalse();
});
