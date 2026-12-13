<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\PackageInstallRoot;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->originalBasePath = base_path();
    $this->applicationRoot = storage_path('framework/testing/install-root-' . bin2hex(random_bytes(6)));
    $this->outsideRoot = $this->applicationRoot . '-outside/packages/widget';
    File::ensureDirectoryExists($this->applicationRoot . '/vendor/capell-app/capell/packages/widget');
    File::ensureDirectoryExists($this->outsideRoot);
    app()->setBasePath($this->applicationRoot);
    CapellCore::registerPackage('capell-app/widget', path: $this->applicationRoot . '/vendor/capell-app/capell/packages/widget');
});

afterEach(function (): void {
    app()->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->applicationRoot);
    File::deleteDirectory($this->applicationRoot . '-outside');
});

it('finds a package inside the capell-app/capell aggregate when it has no vendor directory of its own', function (): void {
    expect(PackageInstallRoot::relativeToApplication('capell-app/widget', 'resources/js/entry.js'))
        ->toBe('vendor/capell-app/capell/packages/widget/resources/js/entry.js');
});

it('keeps the package vendor directory of a split install', function (): void {
    File::ensureDirectoryExists($this->applicationRoot . '/vendor/capell-app/widget');

    expect(PackageInstallRoot::relativeToApplication('capell-app/widget', 'resources/js/entry.js'))
        ->toBe('vendor/capell-app/widget/resources/js/entry.js');
});

it('never points application files at a package source outside the application', function (): void {
    CapellCore::getPackage('capell-app/widget')->path = $this->outsideRoot;

    expect(PackageInstallRoot::relativeToApplication('capell-app/widget', 'resources/js/entry.js'))
        ->toBe('vendor/capell-app/widget/resources/js/entry.js')
        ->and(PackageInstallRoot::relativeToApplication('capell-app/unregistered', 'resources/js/entry.js'))
        ->toBe('vendor/capell-app/unregistered/resources/js/entry.js');
});
