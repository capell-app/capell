<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Marketplace\Enums\MarketplaceConnectionMode;
use Capell\Marketplace\Filament\Pages\MarketplacePage;
use Capell\Marketplace\Models\MarketplaceInstance;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('places the account status above the catalogue instead of in a sidebar beside it', function (): void {
    Permission::findOrCreate('View:ExtensionsPage', 'web');
    Permission::findOrCreate(ExtensionsPage::MANAGE_PERMISSION, 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo(['View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION]);
    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-marketplace-page-layout',
        'signing_secret_encrypted' => 'secret-value',
        'connection_mode' => MarketplaceConnectionMode::AccountLinked,
        'account_id' => 'acct_123',
        'last_heartbeat_at' => now(),
    ]);

    $html = Livewire::test(MarketplacePage::class)->assertSuccessful()->html();

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    $status = $xpath->query('//*[@id="capell-marketplace-status-title"]');
    $statusInsideAside = $xpath->query('//aside//*[@id="capell-marketplace-status-title"]');

    expect($status instanceof DOMNodeList ? $status->length : null)->toBe(1)
        ->and($statusInsideAside instanceof DOMNodeList ? $statusInsideAside->length : null)->toBe(0)
        ->and(mb_strpos($html, 'capell-marketplace-status-title'))
        ->toBeLessThan(mb_strpos($html, 'capell-marketplace-browser-modal-footer'));
});

it('shows only the not connected banner, with one set up button, until an account is connected', function (): void {
    Permission::findOrCreate('View:ExtensionsPage', 'web');
    Permission::findOrCreate(ExtensionsPage::MANAGE_PERMISSION, 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo(['View:ExtensionsPage', ExtensionsPage::MANAGE_PERMISSION]);
    config(['capell-marketplace.marketplace.base_url' => 'https://marketplace.test/api']);

    $html = Livewire::test(MarketplacePage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-marketplace::marketplace.marketplace.status.not_connected.title'))
        ->assertSee('Set up your Capell account to browse and install extensions here.')
        ->assertDontSee('Marketplace browsing is available.')
        ->assertDontSee(__('capell-marketplace::marketplace.filters.loading_heading'))
        ->assertDontSeeLivewire('capell-marketplace.marketplace-extensions-browser')
        ->html();

    expect(mb_substr_count((string) $html, e(__('capell-marketplace::marketplace.marketplace.connect_account_button'))))->toBe(1);
});
