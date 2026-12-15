<?php

declare(strict_types=1);

namespace Capell\Core\Data\Marketplace;

use Spatie\LaravelData\Data;

/**
 * A Marketplace receipt bundle issued for this installation. Its receipts are unverified until each one is checked
 * against the trusted issuer keys for the package it names.
 */
final class MarketplaceReceiptBundleData extends Data
{
    /**
     * @param  array<int|string, mixed>  $receipts
     * @param  array<string, mixed>|null  $catalogue
     */
    public function __construct(
        public readonly array $receipts,
        public readonly ?array $catalogue,
    ) {}
}
