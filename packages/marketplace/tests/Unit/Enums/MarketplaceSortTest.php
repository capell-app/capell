<?php

declare(strict_types=1);

use Capell\Marketplace\Enums\MarketplaceSort;

it('exposes translated labels for every marketplace sort option', function (): void {
    foreach (MarketplaceSort::cases() as $sort) {
        // A missing translation comes back as its own key.
        expect($sort->getLabel())
            ->not->toBe('')
            ->not->toBe($sort->value)
            ->not->toContain('capell-marketplace::');
    }

    expect(array_unique(array_map(fn (MarketplaceSort $sort): string => $sort->getLabel(), MarketplaceSort::cases())))
        ->toHaveCount(count(MarketplaceSort::cases()));
});
