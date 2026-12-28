<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Marketplace\Actions\PackageIsAvailableForLifecycleAction;
use Illuminate\Support\Facades\File;

function registerPackageOnDiskForLifecycle(): void
{
    $path = lifecyclePackagePath();
    File::ensureDirectoryExists($path);
    File::put($path . '/composer.json', json_encode(['name' => 'capell-app/example'], JSON_THROW_ON_ERROR));

    CapellCore::registerPackage('capell-app/example', path: $path);
}

function lifecyclePackagePath(): string
{
    return sys_get_temp_dir() . '/capell-lifecycle-example-' . getmypid();
}

afterEach(fn (): bool => File::deleteDirectory(lifecyclePackagePath()));

it('identifies registered available packages which still need their lifecycle installed', function (): void {
    registerPackageOnDiskForLifecycle();
    CapellCore::forcePackageInstalled('capell-app/example', false);

    expect(PackageIsAvailableForLifecycleAction::run('capell-app/example'))->toBeTrue();
});

it('rejects packages whose lifecycle is already installed', function (): void {
    registerPackageOnDiskForLifecycle();
    CapellCore::forcePackageInstalled('capell-app/example');

    expect(PackageIsAvailableForLifecycleAction::run('capell-app/example'))->toBeFalse();
});

it('rejects packages whose files are not on this site', function (): void {
    CapellCore::registerPackage('capell-app/example', path: lifecyclePackagePath());
    CapellCore::forcePackageInstalled('capell-app/example', false);

    expect(PackageIsAvailableForLifecycleAction::run('capell-app/example'))->toBeFalse()
        ->and(PackageIsAvailableForLifecycleAction::run('capell-app/never-registered'))->toBeFalse();
});
