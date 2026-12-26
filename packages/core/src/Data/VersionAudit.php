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
     * @param  bool  $addedSinceUpgrade  True when the last full upgrade finished, so a package it did not record was added after it
     */
    public function __construct(
        public readonly array $composerOnly,
        public readonly array $ledgerOnly,
        public readonly array $downgrades,
        public readonly bool $hasHistory = true,
        public readonly bool $addedSinceUpgrade = false,
    ) {}

    public function hasIssues(): bool
    {
        return $this->composerOnly !== [] || $this->ledgerOnly !== [] || $this->downgrades !== [];
    }

    /**
     * What somebody has to act on. A version that is missing for a good reason is not: the site was never upgraded,
     * or the package was added after the last upgrade. The next upgrade records it.
     */
    public function hasProblems(): bool
    {
        return $this->ledgerOnly !== []
            || $this->downgrades !== []
            || ($this->composerOnly !== [] && $this->hasHistory && ! $this->addedSinceUpgrade);
    }
}
