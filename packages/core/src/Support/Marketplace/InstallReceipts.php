<?php

declare(strict_types=1);

namespace Capell\Core\Support\Marketplace;

use Capell\Core\Data\Marketplace\MarketplaceReceiptBundleData;

/**
 * Receipts handed to an install command for packages that have no extension record yet, such as every licensed
 * package on a fresh database. They are not trusted here: the authorisation check verifies the receipt for the
 * package it is installing and only then records it.
 */
final class InstallReceipts
{
    /** @var array<string, array<string, mixed>> */
    private array $receipts = [];

    public function __construct(private readonly CommercialCatalogueStore $catalogues) {}

    /** Holds the bundle's receipts for this process and stores its catalogue. Returns false when the catalogue was refused. */
    public function hold(MarketplaceReceiptBundleData $bundle): bool
    {
        foreach ($bundle->receipts as $receipt) {
            if (is_array($receipt) && is_string($receipt['composer_name'] ?? null) && $receipt['composer_name'] !== '') {
                /** @var array<string, mixed> $receipt */
                $this->receipts[strtolower($receipt['composer_name'])] = $receipt;
            }
        }

        if ($bundle->catalogue === null) {
            return true;
        }

        return $this->catalogues->accept($bundle->catalogue);
    }

    /** @return array<string, mixed>|null */
    public function for(string $composerName): ?array
    {
        return $this->receipts[strtolower($composerName)] ?? null;
    }
}
