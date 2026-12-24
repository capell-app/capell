<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildPackageCacheAction;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Composer\Autoload\ClassLoader;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

beforeEach(function (): void {
    $this->originalBootstrapPath = app()->bootstrapPath();
    $this->originalEnvironment = app()->environment();
    $this->root = storage_path('framework/testing/package-cache-freshness-' . bin2hex(random_bytes(6)));
    $this->installedPath = $this->root . '/vendor/composer/installed.json';

    // A copy of Composer's install record, so a test can change it without touching the real vendor tree.
    File::ensureDirectoryExists(dirname($this->installedPath));
    File::copy(dirname((string) new ReflectionClass(ClassLoader::class)->getFileName()) . '/installed.json', $this->installedPath);
    File::ensureDirectoryExists($this->root . '/bootstrap/cache');
    app()->useBootstrapPath($this->root . '/bootstrap');
    config()->set('filament.cache_path', $this->root . '/bootstrap/cache/filament');
    app()->bind(PackageCacheFreshness::class, fn (): PackageCacheFreshness => new PackageCacheFreshness(
        new Filesystem,
        $this->root,
        $this->root . '/bootstrap/cache',
    ));

    // What `->withRouting(health: '/up')` registers in an application's bootstrap/app.php.
    Route::get('/up', HealthCheck::class);
    config()->set('app.debug', false);
    app()->instance('env', 'production');
});

afterEach(function (): void {
    app()->instance('env', $this->originalEnvironment);
    app()->useBootstrapPath($this->originalBootstrapPath);
    File::deleteDirectory($this->root);
});

/** @return array<string, mixed> */
function packageCacheDoctorCheck(string $root): array
{
    $reportPath = $root . '/doctor-report.json';
    Artisan::call('capell:doctor', ['--report-json' => $reportPath]);

    /** @var array{checks: list<array<string, mixed>>} $report */
    $report = json_decode((string) file_get_contents($reportPath), true, flags: JSON_THROW_ON_ERROR);

    $check = collect($report['checks'])->firstWhere('id', 'core.packages.cache-fresh');

    expect($check)->toBeArray();
    assert(is_array($check));

    return $check;
}

function requireComposerPackage(string $installedPath): void
{
    /** @var array{packages: list<array<string, mixed>>} $installed */
    $installed = json_decode((string) file_get_contents($installedPath), true, flags: JSON_THROW_ON_ERROR);
    $installed['packages'][] = ['name' => 'acme/newly-required', 'version' => '1.0.0', 'type' => 'library'];
    file_put_contents($installedPath, json_encode($installed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

it('fails Doctor and /up in production when Composer changed the packages after the cache was built, until it is rebuilt', function (): void {
    expect(Artisan::call('capell:package-cache'))->toBe(0);

    expect(packageCacheDoctorCheck($this->root))->toMatchArray(['passed' => true, 'outcome' => 'passed']);
    $this->get('/up')->assertOk();

    // `composer install --no-scripts`, or a vendor tree unpacked after the cache was built.
    requireComposerPackage($this->installedPath);

    $stale = packageCacheDoctorCheck($this->root);
    expect($stale)->toMatchArray(['passed' => false, 'severity' => 'critical', 'outcome' => 'failed'])
        ->and($stale['remediation'])->toContain('php artisan capell:package-cache');
    $this->get('/up')->assertStatus(500);

    expect(Artisan::call('capell:package-cache'))->toBe(0);

    expect(packageCacheDoctorCheck($this->root))->toMatchArray(['passed' => true, 'outcome' => 'passed']);
    $this->get('/up')->assertOk();
});

it('fails Doctor and /up when a removal was cut off after the files of a listed package were gone', function (): void {
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    $list = $this->root . '/bootstrap/cache/' . PackageCacheFreshness::CACHE_FILE;
    File::put($list, '<?php return ' . var_export([
        ...(array) require $list,
        'acme/gone' => ['name' => 'acme/gone', 'installPath' => $this->root . '/vendor/acme/gone'],
    ], return: true) . ';');

    $this->get('/up')->assertStatus(500);
    expect(packageCacheDoctorCheck($this->root))->toMatchArray(['passed' => false, 'outcome' => 'failed']);
});

it('records a failed automatic rebuild after package:discover so Doctor names it and /up fails', function (): void {
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    requireComposerPackage($this->installedPath);
    BuildPackageCacheAction::shouldRun()->once()->andThrow(new RuntimeException('Invalid package manifest.'));
    Exceptions::fake();

    event(new CommandFinished('package:discover', new ArrayInput([]), new NullOutput, 0));

    Exceptions::assertReported(RuntimeException::class);
    expect($this->root . '/bootstrap/cache/' . PackageCacheFreshness::REBUILD_FAILED_FILE)->toBeFile();
    $failed = packageCacheDoctorCheck($this->root);
    expect($failed)->toMatchArray(['passed' => false, 'outcome' => 'failed'])
        ->and($failed['message'])->toContain(RuntimeException::class);
    $this->get('/up')->assertStatus(500);

    BuildPackageCacheAction::clearFake();
    expect(Artisan::call('capell:package-cache'))->toBe(0);

    expect($this->root . '/bootstrap/cache/' . PackageCacheFreshness::REBUILD_FAILED_FILE)->not->toBeFile()
        ->and(packageCacheDoctorCheck($this->root))->toMatchArray(['passed' => true, 'outcome' => 'passed']);
    $this->get('/up')->assertOk();
});

it('only warns outside production, where the boot rediscovers packages Composer changed', function (): void {
    app()->instance('env', 'local');
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    requireComposerPackage($this->installedPath);

    expect(packageCacheDoctorCheck($this->root))->toMatchArray(['passed' => false, 'severity' => 'warning', 'outcome' => 'warning']);
    $this->get('/up')->assertOk();
});
