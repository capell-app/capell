<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Extensions;

use Composer\InstalledVersions;

/**
 * Whether this site has the Capell Marketplace package, which lets the Extensions page find and install new extensions.
 * It asks Composer rather than Capell's extension records, because a package Composer has never installed is exactly
 * the case the Extensions page's setup guide is for.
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
