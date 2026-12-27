<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Extensions\Actions\MarketplaceSetupGuideAction;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Extensions\MarketplacePackageStatus;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Testing\Constraints\SeeInOrder;
use Livewire\Livewire;
use PHPUnit\Framework\Assert;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('extension');

function actAsExtensionsUser(bool $canManage): void
{
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    $canManage ? test()->actingAsAdmin() : test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');

    if ($canManage) {
        Permission::create(['name' => ExtensionsPage::MANAGE_PERMISSION, 'guard_name' => 'web']);
        test()->authenticatedUser()->givePermissionTo(ExtensionsPage::MANAGE_PERMISSION);
    }
}

it('shows people who manage extensions how to add the Marketplace when it is missing', function (): void {
    app()->instance(MarketplacePackageStatus::class, new MarketplacePackageStatus(installed: false));
    actAsExtensionsUser(canManage: true);

    $page = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionVisible(MarketplaceSetupGuideAction::NAME)
        ->assertSee('Get more extensions')
        ->mountAction(MarketplaceSetupGuideAction::NAME)
        ->assertMountedActionModalSee([
            'Install extensions from the Capell Marketplace',
            'Browse extensions on capell.app',
        ])
        ->assertMountedActionModalSeeHtml('href="https://capell.app/marketplace"');

    // The queue worker reads its settings when it starts, so it comes after the .env change and the reload.
    Assert::assertThat([
        'composer require capell-app/marketplace',
        'php artisan capell:upgrade',
        'CAPELL_SERVER_SIDE_TOOLING=true',
        'php artisan config:clear',
        'php -d memory_limit=640M artisan queue:work --queue=capell-marketplace --memory=512',
    ], new SeeInOrder($page->getMountedActionModalHtml()));
});

it('hides the setup guide once the Marketplace is installed', function (): void {
    app()->instance(MarketplacePackageStatus::class, new MarketplacePackageStatus(installed: true));
    actAsExtensionsUser(canManage: true);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionHidden(MarketplaceSetupGuideAction::NAME)
        ->assertDontSee('Get more extensions');
});

it('hides the setup guide from people who cannot install extensions', function (): void {
    app()->instance(MarketplacePackageStatus::class, new MarketplacePackageStatus(installed: false));
    actAsExtensionsUser(canManage: false);

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertActionHidden(MarketplaceSetupGuideAction::NAME)
        ->assertDontSee('Get more extensions');
});

it('reads the Marketplace package from Composer when nothing overrides it', function (): void {
    // The foundation repository ships the Marketplace package, so Composer reports it installed.
    expect((new MarketplacePackageStatus)->isInstalled())->toBeTrue();
});
