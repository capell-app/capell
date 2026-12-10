<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Extensions;

use Spatie\LaravelData\Data;

/**
 * One bundle on the Extensions screen: a site type or an extension-only group, with the packages
 * it adds and where each one stands on this site.
 */
final class ExtensionBundleData extends Data
{
    /**
     * @param  list<string>  $installable  Registered here and not installed yet: one click installs them.
     * @param  list<string>  $toDownload  Not in this application yet: Composer has to add them first.
     * @param  list<string>  $installed  Already installed.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $description,
        public readonly array $installable,
        public readonly array $toDownload,
        public readonly array $installed,
    ) {}

    public function isComplete(): bool
    {
        return $this->installable === [] && $this->toDownload === [];
    }

    /** The commands that add the packages this site cannot install itself. */
    public function downloadCommand(): ?string
    {
        if ($this->toDownload === []) {
            return null;
        }

        return 'composer require ' . implode(' ', $this->toDownload) . "\n"
            . implode("\n", array_map(
                static fn (string $package): string => 'php artisan capell:extension-install ' . $package,
                $this->toDownload,
            ));
    }
}
