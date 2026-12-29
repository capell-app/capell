<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallInputFactory;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Install\PackageWorkflowPlanner;

it('preserves selected theme key from console input', function (): void {
    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromResolvedConsoleInput(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        selectedThemeKey: 'corporate',
    );

    expect($inputData->selectedThemeKey)->toBe('corporate');
});

it('defaults web package selection to all core packages', function (): void {
    bindCachedCatalogue([defaultThemeCatalogueEntry()]);
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/frontend');
    CapellCore::registerPackage('capell-app/marketplace');
    CapellCore::registerPackage('capell-app/blog');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'packages' => ['capell-app/blog'],
        'extra_packages' => ['capell-app/remote-extension'],
    ]);

    expect($inputData->packages)->toBe(['capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'])
        ->and($inputData->extraPackages)->toBe(['capell-app/remote-extension', 'capell-app/theme-foundation']);
});

it('allows custom web package selection to install no packages', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/frontend');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'package_selection_mode' => 'custom',
        'packages' => [],
        'theme' => 'none',
    ]);

    expect($inputData->packages)->toBe([])
        ->and($inputData->extraPackages)->toBe([]);
});

it('treats web-selected install-time admin as an admin install package', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'package_selection_mode' => 'custom',
        'packages' => [],
        'extra_packages' => ['capell-app/admin'],
        'theme' => 'none',
        'admin_panel_changes_mode' => 'auto',
    ]);

    expect($inputData->packages)->toBe([])
        ->and($inputData->extraPackages)->toBe(['capell-app/admin'])
        ->and($inputData->integrateAdminPanel)->toBeTrue()
        ->and($inputData->adminAddColors)->toBeTrue()
        ->and($inputData->adminAddWidgets)->toBeTrue()
        ->and($inputData->adminAddNavigation)->toBeTrue();
});

it('keeps web theme selection empty when no theme is selected', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'theme' => 'none',
    ]);

    expect($inputData->selectedThemeKey)->toBeNull()
        ->and($inputData->extraPackages)->toBe([]);
});

it('does not include package default selected optional packages in the all core web package selection', function (): void {
    bindCachedCatalogue([defaultThemeCatalogueEntry()]);
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/filamentors', defaultSelected: true);
    CapellCore::registerPackage('capell-app/blog');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'packages' => ['capell-app/blog'],
    ]);

    $customInputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'package_selection_mode' => 'custom',
        'packages' => ['capell-app/blog'],
    ]);

    expect($inputData->packages)->toBe(['capell-app/admin'])
        ->and($inputData->extraPackages)->toBe(['capell-app/theme-foundation'])
        ->and($customInputData->packages)->toBe(['capell-app/blog'])
        ->and($customInputData->extraPackages)->toBe(['capell-app/theme-foundation']);
});

it('includes configured default package names in the default web package selection', function (): void {
    bindCachedCatalogue([defaultThemeCatalogueEntry()]);
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/filamentors');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
    ], defaultPackageNames: ['capell-app/filamentors']);

    expect($inputData->packages)->toBe(['capell-app/admin', 'capell-app/filamentors'])
        ->and($inputData->extraPackages)->toBe(['capell-app/theme-foundation']);
});

it('matches console demo defaults for web installer input', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/layout-builder');
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::registerPackage('vendor/demo-package');
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    CapellCore::getPackage('vendor/demo-package')->requirements = ['capell-app/layout-builder', 'capell-app/navigation'];

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'demo_content' => true,
        'seed_default_data' => false,
        'theme' => 'none',
    ]);

    expect($inputData->demoContent)->toBeTrue()
        ->and($inputData->seedDefaultData)->toBeTrue()
        ->and($inputData->demoLanguages)->toBe(['en'])
        ->and($inputData->demoSites)->toBe([InstallSiteName::fallback()])
        ->and($inputData->packages)->toContain('capell-app/layout-builder')
        ->and($inputData->packages)->toContain('capell-app/navigation')
        ->and($inputData->packages)->toContain('vendor/demo-package');
});

it('preserves installed demo requirements when web input requests a fresh install', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/layout-builder');
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::registerPackage('vendor/demo-package');
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    CapellCore::getPackage('vendor/demo-package')->requirements = ['capell-app/layout-builder', 'capell-app/navigation'];
    CapellCore::forcePackageInstalled('capell-app/layout-builder');
    CapellCore::forcePackageInstalled('capell-app/navigation');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'demo_content' => true,
        'fresh_install' => true,
        'theme' => 'none',
    ]);

    expect($inputData->freshInstall)->toBeFalse()
        ->and($inputData->packages)->not->toContain('capell-app/layout-builder')
        ->and($inputData->packages)->not->toContain('capell-app/navigation')
        ->and($inputData->packages)->toContain('vendor/demo-package');
});

it('includes independent demo packages instead of requiring them through demo kit', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/frontend');
    CapellCore::registerPackage('capell-app/layout-builder');
    CapellCore::registerPackage('capell-app/seo-suite');
    CapellCore::registerPackage('capell-app/demo-kit');
    CapellCore::getPackage('capell-app/demo-kit')->demo = true;
    CapellCore::getPackage('capell-app/demo-kit')->requirements = ['capell-app/admin', 'capell-app/frontend'];
    CapellCore::getPackage('capell-app/layout-builder')->demo = true;
    CapellCore::getPackage('capell-app/layout-builder')->requirements = ['capell-app/admin'];
    CapellCore::getPackage('capell-app/seo-suite')->demo = true;
    CapellCore::getPackage('capell-app/seo-suite')->requirements = ['capell-app/frontend'];

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'demo_content' => true,
        'theme' => 'none',
    ]);

    expect($inputData->packages)->toContain('capell-app/demo-kit')
        ->and($inputData->packages)->toContain('capell-app/layout-builder')
        ->and($inputData->packages)->toContain('capell-app/seo-suite');
});

it('does not include demo packages when web demo content is disabled', function (): void {
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('vendor/demo-package');
    CapellCore::getPackage('vendor/demo-package')->demo = true;

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'demo_content' => false,
        'theme' => 'none',
    ]);

    expect($inputData->demoContent)->toBeFalse()
        ->and($inputData->demoLanguages)->toBeNull()
        ->and($inputData->demoSites)->toBeNull()
        ->and($inputData->packages)->not->toContain('vendor/demo-package');
});

it('supports all and custom web package selection modes', function (): void {
    bindCachedCatalogue([defaultThemeCatalogueEntry()]);
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');
    CapellCore::registerPackage('capell-app/blog');

    $factory = new InstallInputFactory(new PackageWorkflowPlanner);
    $baseInput = [
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
    ];

    $allInputData = $factory->fromWebInput(array_merge($baseInput, [
        'package_selection_mode' => 'all',
        'extra_packages' => ['capell-app/remote-extension'],
    ]));

    $customInputData = $factory->fromWebInput(array_merge($baseInput, [
        'package_selection_mode' => 'custom',
        'packages' => ['capell-app/blog'],
        'extra_packages' => ['capell-app/remote-extension'],
    ]));

    expect($allInputData->packages)->toBe(['capell-app/admin', 'capell-app/blog'])
        ->and($allInputData->extraPackages)->toBe(['capell-app/remote-extension', 'capell-app/theme-foundation'])
        ->and($customInputData->packages)->toBe(['capell-app/blog'])
        ->and($customInputData->extraPackages)->toBe(['capell-app/remote-extension', 'capell-app/theme-foundation']);
});

it('falls back to the configured filament-shield super-admin role name for example users', function (): void {
    $originalRoles = config('capell.roles');
    $originalShieldRole = config('filament-shield.super_admin.name');
    $roles = is_array($originalRoles) ? $originalRoles : [];
    unset($roles['super_admin']);

    config([
        'capell.roles' => $roles,
        'filament-shield.super_admin.name' => 'shield-super-admin',
    ]);

    try {
        $exampleUsers = new InstallInputFactory(new PackageWorkflowPlanner)->exampleRoleUsers('password123');

        expect($exampleUsers[0]->roleName)->toBe('shield-super-admin');
    } finally {
        config([
            'capell.roles' => $originalRoles,
            'filament-shield.super_admin.name' => $originalShieldRole,
        ]);
    }
});

it('resolves the developer tooling package and the declared legacy tables while the plan is built', function (): void {
    bindCachedCatalogue([
        defaultThemeCatalogueEntry(),
        ['name' => 'capell-app/catalogue-tooling', 'type' => 'plugin', 'roles' => ['developer-tooling']],
        [
            'name' => 'vendor/needs-tags',
            'type' => 'plugin',
            'legacyTables' => [['name' => 'catalogue_tags', 'configKey' => 'tags.catalogue_tags.table_name', 'migration' => 'create_tag_tables']],
        ],
    ]);
    CapellCore::clearPackages();
    CapellCore::registerPackage('capell-app/core');
    CapellCore::registerPackage('capell-app/admin');

    $inputData = new InstallInputFactory(new PackageWorkflowPlanner)->fromWebInput([
        'site_url' => 'https://example.test',
        'language' => 'en',
        'admin_user_mode' => 'create',
        'new_user_name' => 'Admin',
        'new_user_email' => 'admin@example.test',
        'new_user_password' => 'password123',
        'packages' => ['capell-app/admin'],
        'extra_packages' => ['vendor/needs-tags'],
        'install_developer_tooling' => true,
    ]);

    expect($inputData->developerToolingPackage)->toBe('capell-app/catalogue-tooling')
        ->and(array_column($inputData->legacyTables, 'name'))->toBe(['catalogue_tags']);
});
