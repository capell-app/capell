<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Extensions;

use Composer\InstalledVersions;

/**
 * Whether this site has the Capell Marketplace package, which lets the Extensions page find and install new extensions.
 */
final readonly class MarketplacePackageStatus
{
    public const string PACKAGE = 'capell-app/marketplace';

    public function __construct(private ?bool $installed = null) {}

    public function isInstalled(): bool
    {
        return $this->installed ?? InstalledVersions::isInstalled(self::PACKAGE);
    }
}
