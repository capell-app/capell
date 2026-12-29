<?php

declare(strict_types=1);

use Capell\Core\Actions\EnablePackageAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Components\ComponentRegistry;
use Capell\Core\Tests\Support\Fixtures\Autoload\LifecycleRecorderAction;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    CapellCore::registerPackage('test/component-cache-activation');
    CapellCore::forcePackageInstalled('test/component-cache-activation', false);
    Cache::forget('illuminate:queue:restart');
});

it('refuses activation when persisted component cache removal fails', function (string $operation, string $cache, bool $reportedSuccess): void {
    $package = CapellCore::getPackage('test/component-cache-activation');
    if ($operation === 'refresh') {
        CapellCore::markPackageInstalled($package->name);
    } elseif ($operation === 'enable') {
        CapellCore::markPackageDisabled($package->name);
    }

    $files = new Filesystem;
    $directory = base_path('bootstrap/cache/filament');
    $path = $cache === 'filament' ? $directory . '/panels/activation.php' : resolve(ComponentRegistry::class)->getComponentCachePath();
    $files->ensureDirectoryExists(dirname($path));
    $files->put($path, '<?php return [];');

    $failingFiles = Mockery::mock(Filesystem::class)->makePartial();
    $failingFiles->shouldReceive($cache === 'filament' ? 'deleteDirectory' : 'delete')
        ->with($cache === 'filament' ? $directory : $path)->andReturn($reportedSuccess);
    app()->instance(Filesystem::class, $failingFiles);

    try {
        expect(fn () => match ($operation) {
            'install' => InstallPackageAction::run($package),
            'enable' => EnablePackageAction::run($package),
            'refresh' => RefreshInstalledPackageRuntimeAction::run($package),
            default => throw new LogicException('Unknown runtime operation.'),
        })->toThrow(RuntimeException::class, __('capell-core::runtime-refresh.cache_refresh_required'));

        expect($files->exists($path))->toBeTrue()
            ->and(Cache::get('illuminate:queue:restart'))->toBeNull();
    } finally {
        app()->instance(Filesystem::class, $files);
        $files->delete($path);
        if ($cache === 'filament') {
            $files->deleteDirectory($directory);
        }
    }
})->with(['install', 'enable', 'refresh'])->with(['filament', 'capell'])->with([false, true]);

it('completes activation when persisted component caches are absent', function (string $operation): void {
    $package = CapellCore::getPackage('test/component-cache-activation');
    if ($operation === 'refresh') {
        CapellCore::markPackageInstalled($package->name);
    } elseif ($operation === 'enable') {
        CapellCore::markPackageDisabled($package->name);
    }

    $files = Mockery::mock(Filesystem::class)->makePartial();
    expect($files->exists(resolve(ComponentRegistry::class)->getComponentCachePath()))->toBeFalse()
        ->and($files->exists(base_path('bootstrap/cache/filament')))->toBeFalse();
    $files->shouldReceive('delete')->with(resolve(ComponentRegistry::class)->getComponentCachePath())->andReturnFalse();
    $files->shouldReceive('deleteDirectory')->with(base_path('bootstrap/cache/filament'))->andReturnFalse();
    app()->instance(Filesystem::class, $files);

    match ($operation) {
        'install' => InstallPackageAction::run($package),
        'enable' => EnablePackageAction::run($package),
        'refresh' => RefreshInstalledPackageRuntimeAction::run($package),
        default => throw new LogicException('Unknown runtime operation.'),
    };

    expect(resolve(ComponentRegistry::class)->hasCachedComponents())->toBeFalse();
})->with(['install', 'enable', 'refresh']);

it('finishes a failed activation on retry without repeating the install lifecycle', function (): void {
    LifecycleRecorderAction::reset();
    $package = CapellCore::getPackage('test/component-cache-activation');
    $package->installAction = LifecycleRecorderAction::class;

    $announced = [];
    Event::listen(PackageInstalled::class, function (PackageInstalled $event) use (&$announced): void {
        $announced[] = $event->package->name;

        throw_if(count($announced) === 1, RuntimeException::class, 'The listener could not finish.');
    });

    expect(fn () => InstallPackageAction::run($package))->toThrow(RuntimeException::class, 'The listener could not finish.')
        ->and(CapellCore::isPackageInstalled($package->name))->toBeTrue()
        ->and(LifecycleRecorderAction::$calls)->toHaveCount(1);

    // The retry announces the package again, but does not install it a second time.
    InstallPackageAction::run($package);

    expect($announced)->toBe([$package->name, $package->name])
        ->and(LifecycleRecorderAction::$calls)->toHaveCount(1)
        ->and(CapellCore::isPackageInstalled($package->name))->toBeTrue();
});
