<?php

declare(strict_types=1);

use Capell\Marketplace\Contracts\MarketplaceInstalledPackageVersionResolver;
use Capell\Marketplace\Data\ExtensionListingData;
use Capell\Marketplace\Services\VersionCompatibilityChecker;

it('marks installed platform constraints as compatible or incompatible', function (): void {
    $checker = resolve(VersionCompatibilityChecker::class);

    $compatibleListing = marketplaceCompatibilityListing([
        'laravel_version_constraint' => '*',
    ]);
    $incompatibleListing = marketplaceCompatibilityListing([
        'laravel_version_constraint' => '999999.0.0',
        'filament_version_constraint' => '999999.0.0',
    ]);

    expect($checker->isCompatible($compatibleListing))->toBeTrue()
        ->and($checker->compatibilityDetails($compatibleListing)['laravel'])->toBe('ok')
        ->and($checker->isCompatible($incompatibleListing))->toBeFalse()
        ->and($checker->compatibilityDetails($incompatibleListing))->toMatchArray([
            'laravel' => 'incompatible',
            'filament' => 'incompatible',
        ]);
});

it('checks Capell constraints against the canonical installed Foundation version', function (): void {
    $listing = marketplaceCompatibilityListing([
        'capell_version_constraint' => '>=999999.0.0',
    ]);

    $checker = resolve(VersionCompatibilityChecker::class);

    expect($checker->isCompatible($listing))->toBeFalse()
        ->and($checker->compatibilityDetails($listing)['capell'])->toBe('incompatible');
});

it('treats missing constraints and unavailable package versions as non-blocking', function (): void {
    app()->instance(MarketplaceInstalledPackageVersionResolver::class, new readonly class implements MarketplaceInstalledPackageVersionResolver
    {
        #[Override]
        public function prettyVersion(string $composerName): ?string
        {
            return $composerName === 'filament/filament' ? null : '1.0.0';
        }
    });
    $listing = marketplaceCompatibilityListing([
        'filament_version_constraint' => '999999.0.0',
        'livewire_version_constraint' => null,
    ]);

    $checker = resolve(VersionCompatibilityChecker::class);

    expect($checker->isCompatible($listing))->toBeTrue()
        ->and($checker->compatibilityDetails($listing))->toMatchArray(['filament' => 'unknown', 'livewire' => 'ok']);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function marketplaceCompatibilityListing(array $overrides = []): ExtensionListingData
{
    return ExtensionListingData::fromApiResponse([
        'slug' => 'seo-suite',
        'name' => 'SEO Suite',
        'composer_name' => 'capell-app/seo-suite',
        'kind' => 'tool',
        'price_cents' => 0,
        'is_paid' => false,
        ...$overrides,
    ]);
}
