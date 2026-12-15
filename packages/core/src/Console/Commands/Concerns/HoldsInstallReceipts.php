<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands\Concerns;

use Capell\Core\Actions\Marketplace\ReadMarketplaceReceiptBundleAction;
use Capell\Core\Support\Marketplace\InstallReceipts;
use InvalidArgumentException;

/**
 * Reads the `--receipts` bundle so licensed packages with no extension record yet (a fresh database, or a site that
 * cannot reach the Marketplace) can be installed. Each receipt is verified when its package is authorised.
 */
trait HoldsInstallReceipts
{
    /** Returns an error message when the bundle cannot be used, otherwise null. */
    protected function holdInstallReceipts(): ?string
    {
        $path = trim((string) $this->option('receipts'));
        if ($path === '') {
            return null;
        }

        try {
            $bundle = ReadMarketplaceReceiptBundleAction::run($path);
        } catch (InvalidArgumentException $invalidArgumentException) {
            return $invalidArgumentException->getMessage();
        }

        if (! resolve(InstallReceipts::class)->hold($bundle)) {
            $this->warn((string) __('capell-core::extensions.receipt_import.catalogue_rejected'));
        }

        return null;
    }
}
