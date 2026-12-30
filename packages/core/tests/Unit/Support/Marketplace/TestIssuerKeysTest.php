<?php

declare(strict_types=1);

use Capell\Core\Support\Marketplace\TrustedMarketplaceIssuerKeys;

it('starts every test without issuer keys, so a test brings its own', function (): void {
    expect(app()->bound(TrustedMarketplaceIssuerKeys::class))->toBeTrue()
        ->and(resolve(TrustedMarketplaceIssuerKeys::class)->all())->toBe([]);
});
