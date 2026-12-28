<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildPackageCacheAction;
use Capell\Core\Listeners\RebuildPackageCacheAfterPackageDiscovery;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

function packageDiscoveryFinished(string $command, int $exitCode): CommandFinished
{
    return new CommandFinished($command, new ArrayInput([]), new NullOutput, $exitCode);
}

beforeEach(function (): void {
    $this->originalBootstrapPath = app()->bootstrapPath();
    $this->bootstrapPath = storage_path('framework/testing/package-discovery-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->bootstrapPath . '/cache');
    app()->useBootstrapPath($this->bootstrapPath);
    config()->set('filament.cache_path', $this->bootstrapPath . '/cache/filament');
});

afterEach(function (): void {
    app()->useBootstrapPath($this->originalBootstrapPath);
    File::deleteDirectory($this->bootstrapPath);
});

/** @param array<string, mixed> $components */
function writeCachedPanelComponents(string $panelId, array $components): string
{
    $path = config('filament.cache_path') . '/panels/' . $panelId . '.php';
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, '<?php return ' . var_export($components, true) . ';');

    return $path;
}

it('clears a cached Filament panel that names a class from a removed package, so the panel discovers again', function (): void {
    // Shaped like `filament:cache-components` output, read after `composer remove` took the page's package away.
    $stale = writeCachedPanelComponents('admin', [
        'livewireComponents' => ['capell.removed.page' => 'Capell\Removed\Filament\Pages\RemovedPackagePage'],
        'clusteredComponents' => [],
        'pages' => ['Capell\Removed\Filament\Pages\RemovedPackagePage'],
        'pageNamespaces' => ['Capell\Removed\Filament\Pages'],
        'resources' => [],
        'widgets' => [],
    ]);
    $current = writeCachedPanelComponents('site', [
        'livewireComponents' => ['capell.listener' => RebuildPackageCacheAfterPackageDiscovery::class],
        'clusteredComponents' => [RebuildPackageCacheAfterPackageDiscovery::class => [BuildPackageCacheAction::class]],
        'pages' => [BuildPackageCacheAction::class],
        'pageNamespaces' => ['Capell\Core\Gone'],
        'resources' => [],
        'widgets' => [],
    ]);

    event(packageDiscoveryFinished('package:discover', 0));

    expect($stale)->not->toBeFile()
        ->and($current)->toBeFile();
});

it('keeps cached Filament panels after other commands or a failed discovery', function (): void {
    $stale = writeCachedPanelComponents('admin', [
        'pages' => ['Capell\Removed\Filament\Pages\RemovedPackagePage'],
    ]);
    $listener = resolve(RebuildPackageCacheAfterPackageDiscovery::class);

    $listener->handle(packageDiscoveryFinished('package:discover', 1));
    $listener->handle(packageDiscoveryFinished('migrate', 0));

    expect($stale)->toBeFile();
});

it('clears a cached Filament panel that can no longer be read', function (): void {
    $path = writeCachedPanelComponents('admin', []);
    file_put_contents($path, '<?php return [');

    event(packageDiscoveryFinished('package:discover', 0));

    expect($path)->not->toBeFile();
});

it('rebuilds an existing package cache after Composer runs package:discover', function (): void {
    $cache = $this->bootstrapPath . '/cache/capell-package-manifests.php';
    file_put_contents($cache, '<?php return [];');

    event(packageDiscoveryFinished('package:discover', 0));

    expect(require $cache)->toHaveKey('capell-app/core');
});

it('reports a failed rebuild instead of failing the Composer script that ran package:discover', function (): void {
    file_put_contents($this->bootstrapPath . '/cache/capell-package-manifests.php', '<?php return [];');
    BuildPackageCacheAction::shouldRun()->once()->andThrow(new RuntimeException('Invalid package manifest.'));
    Exceptions::fake();

    resolve(RebuildPackageCacheAfterPackageDiscovery::class)->handle(packageDiscoveryFinished('package:discover', 0));

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Invalid package manifest.');
});

it('leaves the cache alone after other commands, failed discovery, or when no cache exists outside production', function (): void {
    $cache = $this->bootstrapPath . '/cache/capell-package-manifests.php';
    $listener = resolve(RebuildPackageCacheAfterPackageDiscovery::class);

    $listener->handle(packageDiscoveryFinished('package:discover', 0));

    expect($cache)->not->toBeFile();

    file_put_contents($cache, '<?php return [];');
    $listener->handle(packageDiscoveryFinished('package:discover', 1));
    $listener->handle(packageDiscoveryFinished('migrate', 0));

    expect(file_get_contents($cache))->toBe('<?php return [];');
});

it('builds the cache during a production deploy, where composer install runs package:discover in the console', function (bool $cached): void {
    $originalEnvironment = app()->environment();
    $cached && file_put_contents($this->bootstrapPath . '/cache/capell-package-manifests.php', '<?php return [];');
    app()->instance('env', 'production');

    try {
        expect(app()->environment('production'))->toBeTrue()
            ->and(app()->runningInConsole())->toBeTrue();

        // The deployed cache held no packages; the real rebuild must replace it with the installed set.
        event(packageDiscoveryFinished('package:discover', 0));

        $rebuilt = require $this->bootstrapPath . '/cache/capell-package-manifests.php';

        expect($rebuilt)->toBeArray()
            ->and($rebuilt)->toHaveKey('capell-app/core');
    } finally {
        app()->instance('env', $originalEnvironment);
    }
})->with(['over an outdated one' => true, 'when it is missing, which no web request may put right' => false]);
