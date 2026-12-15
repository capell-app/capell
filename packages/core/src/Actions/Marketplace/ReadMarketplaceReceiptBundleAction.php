<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Marketplace;

use Capell\Core\Data\Marketplace\MarketplaceReceiptBundleData;
use InvalidArgumentException;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Reads a receipt bundle the Marketplace wrote for this installation. It checks the bundle's shape and that it names
 * this installation; it does not trust the receipts, which are verified one by one when they are used.
 */
final class ReadMarketplaceReceiptBundleAction
{
    use AsFake;
    use AsObject;

    /** @throws InvalidArgumentException with a message for the person running the command */
    public function handle(string $path): MarketplaceReceiptBundleData
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new InvalidArgumentException((string) __('capell-core::extensions.receipt_import.unreadable', ['path' => $path]));
        }

        try {
            $bundle = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $bundle = null;
        }

        if (! is_array($bundle) || ($bundle['bundle_version'] ?? null) !== 1
            || ! is_array($bundle['installed_receipts'] ?? null)
            || (isset($bundle['commercial_catalogue']) && ! is_array($bundle['commercial_catalogue']))) {
            throw new InvalidArgumentException((string) __('capell-core::extensions.receipt_import.invalid'));
        }

        $instanceId = config('capell.extensions.marketplace_instance_id');
        if (! is_string($instanceId) || $instanceId === '' || ($bundle['instance_id'] ?? null) !== $instanceId) {
            throw new InvalidArgumentException((string) __('capell-core::extensions.receipt_import.wrong_instance'));
        }

        /** @var array<string, mixed>|null $catalogue */
        $catalogue = $bundle['commercial_catalogue'] ?? null;

        return new MarketplaceReceiptBundleData(receipts: $bundle['installed_receipts'], catalogue: $catalogue);
    }
}
