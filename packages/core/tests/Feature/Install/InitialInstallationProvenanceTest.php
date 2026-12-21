<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\DetectInitialInstallationAction;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallInputFactory;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\PackageDemoLifecycle;
use Capell\Core\Support\Install\PackageWorkflowPlanner;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    InstallRunState::completeInitialInstallation();
    CapellExtension::query()->whereIn('composer_name', ['capell-app/core', 'capell-app/admin'])->delete();
});

it('does not classify an older empty installed admin as a first installation', function (): void {
    expect(DetectInitialInstallationAction::run())->toBeTrue();
    CapellExtension::query()->create(['composer_name' => 'capell-app/admin', 'name' => 'Admin', 'status' => ExtensionStatusEnum::Enabled]);

    expect(Site::query()->exists())->toBeFalse()
        ->and(DetectInitialInstallationAction::run())->toBeFalse();
});

it('retains the captured origin through saved installer input after package metadata changes', function (): void {
    $factory = new InstallInputFactory(new PackageWorkflowPlanner);
    $input = $factory->fromResolvedConsoleInput(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
    $saved = $input->toArray();
    expect($input->freshInstall)->toBeFalse()->and($input->initialInstallation)->toBeTrue();
    CapellExtension::query()->create(['composer_name' => 'capell-app/admin', 'name' => 'Admin', 'status' => ExtensionStatusEnum::Enabled]);

    expect(DetectInitialInstallationAction::run())->toBeFalse()
        ->and(InstallInputData::from($saved)->initialInstallation)->toBeTrue();
    unset($saved['initialInstallation']);
    expect(InstallInputData::from($saved)->initialInstallation)->toBeFalse();
});

it('captures a fresh non-destructive browser install independently of the fresh-reset option', function (): void {
    $input = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test', 'language' => 'en', 'admin_user_mode' => 'create',
        'new_user_name' => 'Admin', 'new_user_email' => 'admin@example.test', 'new_user_password' => 'password123',
        'package_selection_mode' => 'custom', 'packages' => [], 'theme' => 'none',
    ]);

    expect($input->freshInstall)->toBeFalse()->and($input->initialInstallation)->toBeTrue();
});

afterEach(function (): void {
    InstallRunState::completeInitialInstallation();
});

it('retains first installation provenance across a new console invocation until successful completion', function (): void {
    expect(DetectInitialInstallationAction::run())->toBeTrue();
    InstallRunState::rememberInitialInstallation(true);
    Site::factory()->create();
    CapellExtension::query()->create(['composer_name' => 'capell-app/admin', 'name' => 'Admin', 'status' => ExtensionStatusEnum::Enabled]);
    InstallRunState::checkpointInitialInstallation();
    $factory = new InstallInputFactory(new PackageWorkflowPlanner);
    $retry = $factory->fromResolvedConsoleInput(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
    expect($retry->initialInstallation)->toBeTrue();
    InstallRunState::completeInitialInstallation();
    expect(DetectInitialInstallationAction::run())->toBeFalse();
});

it('does not reuse an abandoned first-install marker after the database contents change', function (): void {
    InstallRunState::rememberInitialInstallation(true);
    Site::factory()->create();
    expect(DetectInitialInstallationAction::run())->toBeFalse();
});

it('treats a SQLite database the installer has yet to create as a first installation', function (): void {
    $original = config('database.default');
    $path = sys_get_temp_dir() . '/capell-not-created-' . bin2hex(random_bytes(6)) . '.sqlite';
    config(['database.connections.not_created' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => ''], 'database.default' => 'not_created']);

    try {
        expect(file_exists($path))->toBeFalse()
            ->and(DetectInitialInstallationAction::run())->toBeTrue();
    } finally {
        config(['database.default' => $original]);
        DB::purge('not_created');
    }
});

it('does not treat a database it cannot read as a first installation', function (): void {
    $original = config('database.default');
    $path = sys_get_temp_dir() . '/capell-unreadable-' . bin2hex(random_bytes(6)) . '.sqlite';
    file_put_contents($path, str_repeat('not a database ', 100));
    config(['database.connections.unreadable' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => ''], 'database.default' => 'unreadable']);

    try {
        expect(DetectInitialInstallationAction::run())->toBeFalse();
    } finally {
        config(['database.default' => $original]);
        DB::purge('unreadable');
        unlink($path);
    }
});

it('skips the theme demo on a re-run onto an installed site, but runs it when the install is fresh', function (): void {
    CapellCore::registerPackage(name: 'capell-app/foundation-theme', type: PackageTypeEnum::Theme);
    $package = CapellCore::getPackage('capell-app/foundation-theme');
    $package->themeKey = 'foundation';
    $package->demoCommand = 'capell:foundation-theme-demo';

    CapellExtension::query()->create(['composer_name' => 'capell-app/admin', 'name' => 'Admin', 'status' => ExtensionStatusEnum::Enabled]);

    $build = fn (bool $fresh): InstallInputData => new InstallInputFactory(new PackageWorkflowPlanner)->fromResolvedConsoleInput(
        siteUrl: 'https://example.test',
        packages: ['capell-app/foundation-theme'],
        languages: ['en'],
        demoContent: true,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        freshInstall: $fresh,
        selectedThemeKey: 'foundation',
    );

    expect($build(false)->initialInstallation)->toBeFalse()
        ->and(PackageDemoLifecycle::shouldRunDemo($build(false), $package))->toBeFalse()
        ->and($build(true)->initialInstallation)->toBeFalse()
        ->and(PackageDemoLifecycle::shouldRunDemo($build(true), $package))->toBeTrue();
});
