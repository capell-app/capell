<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\Navigation\ExtensionPageMenu;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Fixtures\Filament\Pages\ExampleExtensionPage;
use Capell\Tests\Fixtures\Filament\Pages\PlainRegisteredExtensionPage;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

it('adds a documentation header action when the package declares a documentation url', function (): void {
    test()->actingAsAdmin();

    CapellCore::registerPackage(
        name: 'vendor/documented-extension',
        path: __DIR__,
        version: '1.0.0',
    );
    CapellCore::getPackage('vendor/documented-extension')->documentationUrl = 'https://docs.capell.app/packages/documented-extension';
    CapellCore::forcePackageInstalled('vendor/documented-extension');

    CapellAdmin::registerExtensionPage('vendor/documented-extension', ExampleExtensionPage::class);

    Livewire::test(ExampleExtensionPage::class)
        ->assertSuccessful()
        ->assertActionVisible('extensionDocumentation')
        ->assertActionHasUrl('extensionDocumentation', 'https://docs.capell.app/packages/documented-extension')
        ->assertActionShouldOpenUrlInNewTab('extensionDocumentation');
});

it('omits the documentation header action when the package has no documentation url', function (): void {
    test()->actingAsAdmin();

    CapellCore::registerPackage(
        name: 'vendor/undocumented-extension',
        path: __DIR__,
        version: '1.0.0',
    );
    CapellCore::forcePackageInstalled('vendor/undocumented-extension');

    CapellAdmin::registerExtensionPage('vendor/undocumented-extension', ExampleExtensionPage::class);

    Livewire::test(ExampleExtensionPage::class)
        ->assertSuccessful()
        ->assertActionDoesNotExist('extensionDocumentation');
});

it('leaves the shared navigation flag alone when registering an extension page', function (): void {
    CapellAdmin::registerExtensionPage('vendor/inheriting-extension', ExampleExtensionPage::class);

    // ExampleExtensionPage inherits Filament's flag and hides itself through shouldRegisterNavigation().
    expect(ExampleExtensionPage::shouldRegisterNavigation())->toBeFalse()
        ->and(PlainRegisteredExtensionPage::shouldRegisterNavigation())->toBeTrue();
});

it('hides a plain extension page without touching the menu flag it shares', function (): void {
    expect(resolve(ExtensionPageMenu::class)->hides(PlainRegisteredExtensionPage::class))->toBeFalse();

    CapellAdmin::registerExtensionPage('vendor/plain-extension', PlainRegisteredExtensionPage::class);

    expect(resolve(ExtensionPageMenu::class)->hides(PlainRegisteredExtensionPage::class))->toBeTrue()
        ->and(PlainRegisteredExtensionPage::shouldRegisterNavigation())->toBeTrue();
});
