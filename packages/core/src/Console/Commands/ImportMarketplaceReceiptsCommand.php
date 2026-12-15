<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Marketplace\ApplyMarketplaceIssuanceAction;
use Capell\Core\Actions\Marketplace\ReadMarketplaceReceiptBundleAction;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class ImportMarketplaceReceiptsCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:marketplace:import-receipts {bundle : Path to the bundle written by the Marketplace for this instance}';

    protected $description = 'Import Marketplace installed receipts and the commercial catalogue for an installation without network access.';

    public function handle(): int
    {
        try {
            $bundle = ReadMarketplaceReceiptBundleAction::run((string) $this->argument('bundle'));
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error($invalidArgumentException->getMessage());

            return self::FAILURE;
        }

        $result = ApplyMarketplaceIssuanceAction::run(
            receipts: $bundle->receipts,
            catalogue: $bundle->catalogue,
        );

        $this->info((string) __('capell-core::extensions.receipt_import.summary', [
            'accepted' => $result->receiptsAccepted,
            'rejected' => $result->receiptsRejected,
        ]));

        if ($result->catalogueRejected) {
            $this->warn((string) __('capell-core::extensions.receipt_import.catalogue_rejected'));
        }

        return $result->receiptsRejected > 0 || $result->catalogueRejected ? self::FAILURE : self::SUCCESS;
    }
}
