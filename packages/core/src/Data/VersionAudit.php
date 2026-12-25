<?php

declare(strict_types=1);

namespace Capell\Core\Data;

use Spatie\LaravelData\Data;

final class VersionAudit extends Data
{
    /**
     * @param  array<int, string>  $composerOnly
     * @param  array<int, string>  $ledgerOnly
     * @param  array<string, array{from: string, to: string}>  $downgrades
     * @param  bool  $hasHistory  False on a site that has never been upgraded: its versions are recorded by the first upgrade
     */
    public function __construct(
        public readonly array $composerOnly,
        public readonly array $ledgerOnly,
        public readonly array $downgrades,
        public readonly bool $hasHistory = true,
    ) {}

    public function hasIssues(): bool
    {
        return $this->composerOnly !== [] || $this->ledgerOnly !== [] || $this->downgrades !== [];
    }
}
