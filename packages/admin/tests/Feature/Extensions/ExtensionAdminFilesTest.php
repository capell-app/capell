<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Health\ExtensionFilesHealthCheck;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->paths = [public_path(), storage_path()];
    $this->folder = storage_path('framework/testing/extension-admin-files-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($this->folder . '/public');
    app()->usePublicPath($this->folder . '/public');
    app()->useStoragePath($this->folder . '/storage');
});

afterEach(function (): void {
    app()->usePublicPath($this->paths[0]);
    app()->useStoragePath($this->paths[1]);
    File::deleteDirectory($this->folder);
});

it('puts the admin files of a plugin an extension requires in place, and names the extension when they are missing', function (): void {
    // Bug caught: an extension added a Filament plugin to the panel, and the plugin's stylesheet answered 404 in the
    // whole admin because nobody ran filament:assets after the extension was on.
    File::ensureDirectoryExists($this->folder . '/plugin');
    File::put($this->folder . '/plugin/plugin.css', '.plugin{}');
    File::ensureDirectoryExists($this->folder . '/extension');
    File::put($this->folder . '/extension/composer.json', json_encode(['require' => ['vendor/panel-plugin' => '^1.0']], JSON_THROW_ON_ERROR));
    CapellCore::registerPackage('vendor/stand-in', path: $this->folder . '/extension');
    CapellCore::markPackageInstalled('vendor/stand-in');
    FilamentAsset::register([Css::make('panel-plugin', $this->folder . '/plugin/plugin.css')], package: 'vendor/panel-plugin');
    $stylesheet = public_path('css/vendor/panel-plugin/panel-plugin.css');

    artisanCommand('capell:extension-files', ['--list' => true])->assertSuccessful();
    expect($stylesheet)->not->toBeFile()
        ->and(new ExtensionFilesHealthCheck(app())->run()->summary)->toContain('vendor/stand-in');

    artisanCommand('capell:extension-files')->assertSuccessful();
    expect(File::get($stylesheet))->toBe('.plugin{}')
        ->and(new ExtensionFilesHealthCheck(app())->run()->summary)->not->toContain('vendor/stand-in');
});
