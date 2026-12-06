<?php

declare(strict_types=1);

use Capell\Marketplace\Actions\BuildMarketplaceCommercialWarningsAction;
use Capell\Marketplace\Data\MarketplaceCommercialWarningData;
use Capell\Marketplace\Enums\MarketplacePermission;
use Capell\Marketplace\Filament\Widgets\MarketplaceCommercialWarningFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();

    Permission::findOrCreate(MarketplacePermission::ViewMarketplacePage->value, 'web');
    test()->authenticatedUser()->givePermissionTo(MarketplacePermission::ViewMarketplacePage->value);
});

it('names only the most urgent licence and counts the rest', function (): void {
    BuildMarketplaceCommercialWarningsAction::shouldRun()->andReturn([
        new MarketplaceCommercialWarningData('blog', 'Blog', 'expiring_soon', 'warning', CarbonImmutable::parse('2027-01-10')),
        new MarketplaceCommercialWarningData('seo', 'SEO Suite', 'updates_expired', 'danger', null),
        new MarketplaceCommercialWarningData('forms', 'Forms', 'expiring_soon', 'warning', CarbonImmutable::parse('2027-02-01')),
    ]);

    $html = Livewire::test(MarketplaceCommercialWarningFilamentWidget::class)
        ->assertSee(__('capell-marketplace::marketplace.purchases.warning.heading'))
        ->assertSee(trans_choice('capell-marketplace::marketplace.purchases.warning.more', 2, ['count' => 2]))
        ->assertSee(__('capell-marketplace::marketplace.purchases.warning.view'))
        ->assertDontSee('Blog access ends')
        ->assertDontSee('Forms access ends')
        ->html();

    expect(substr_count($html, 'data-capell-marketplace-commercial-warning-item='))->toBe(1)
        ->and($html)->toContain('data-capell-marketplace-commercial-warning-item="seo"');
});

it('shows a single licence without a count', function (): void {
    BuildMarketplaceCommercialWarningsAction::shouldRun()->andReturn([
        new MarketplaceCommercialWarningData('blog', 'Blog', 'expiring_soon', 'warning', CarbonImmutable::parse('2027-01-10')),
    ]);

    Livewire::test(MarketplaceCommercialWarningFilamentWidget::class)
        ->assertSee('Blog access ends on Jan 10, 2027')
        ->assertDontSeeHtml('data-capell-marketplace-commercial-warning-more');
});

it('renders nothing when every licence is in order', function (): void {
    BuildMarketplaceCommercialWarningsAction::shouldRun()->andReturn([]);

    Livewire::test(MarketplaceCommercialWarningFilamentWidget::class)
        ->assertDontSee(__('capell-marketplace::marketplace.purchases.warning.heading'));
});
