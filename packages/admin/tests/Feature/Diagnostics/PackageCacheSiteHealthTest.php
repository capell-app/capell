<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Core\Models\Site;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('diagnostics');

beforeEach(function (): void {
    $this->originalEnvironment = app()->environment();
    $this->root = storage_path('framework/testing/package-cache-site-health-' . bin2hex(random_bytes(6)));
    $this->installedPath = $this->root . '/vendor/composer/installed.json';
    File::ensureDirectoryExists(dirname($this->installedPath));
    File::ensureDirectoryExists($this->root . '/bootstrap/cache');
    file_put_contents($this->installedPath, json_encode(['packages' => [['name' => 'capell-app/core', 'version' => '4.0.0']]]));

    $this->freshness = new PackageCacheFreshness(new Filesystem, $this->root, $this->root . '/bootstrap/cache');
    app()->instance(PackageCacheFreshness::class, $this->freshness);

    // What `capell:package-cache` leaves behind: the cache and the install set it was built from.
    file_put_contents($this->freshness->cachePath(), '<?php return [];');
    $this->freshness->recordBuilt($this->freshness->snapshot());

    Permission::create(['name' => 'View:SiteHealthPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
    Site::factory()->createOne();
    app()->instance('env', 'production');
});

afterEach(function (): void {
    app()->instance('env', $this->originalEnvironment);
    File::deleteDirectory($this->root);
});

function composerAddedPackageAfterCacheBuild(string $installedPath): void
{
    file_put_contents($installedPath, json_encode(['packages' => [
        ['name' => 'capell-app/core', 'version' => '4.0.0'],
        ['name' => 'capell-app/blog', 'version' => '4.0.0'],
    ]]));
}

it('shows a package cache older than the installed Composer packages as a red Site Health row with the rebuild command', function (): void {
    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::diagnostics.package_cache_current'))
        ->assertDontSee(__('capell-admin::diagnostics.package_cache_stale'));

    composerAddedPackageAfterCacheBuild($this->installedPath);

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::diagnostics.package_cache_stale'))
        ->assertSee(__('capell-admin::diagnostics.package_cache_remediation'))
        ->assertDontSee(__('capell-admin::diagnostics.package_cache_current'));
});

it('names the exception when the automatic rebuild after composer install failed', function (): void {
    $this->freshness->recordRebuildFailure(new UnexpectedValueException('Invalid package manifest.'));

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::diagnostics.package_cache_rebuild_failed', ['exception' => UnexpectedValueException::class]));
});

it('raises the dashboard health card to critical when the package cache is stale in production', function (): void {
    $healthCard = fn (): string => (string) Livewire::test(DashboardAlertsFilamentWidget::class)->html();

    expect($healthCard())->not->toMatch('/data-status-card="health"\s+data-state="critical"/');

    composerAddedPackageAfterCacheBuild($this->installedPath);
    cache()->flush();

    expect($healthCard())->toMatch('/data-status-card="health"\s+data-state="critical"/');
});
