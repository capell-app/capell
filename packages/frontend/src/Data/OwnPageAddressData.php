<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

/** The address a page is published at, found for a path that spells it differently. */
final readonly class OwnPageAddressData
{
    public function __construct(
        public string $url,
        /** Whether the page's address ends in a wildcard, so the last part of the path belongs to the visitor. */
        public bool $isWildcard = false,
        /** Whether only that last part is written differently, so no other page can answer for the path as typed. */
        public bool $onlyLastPartDiffers = false,
    ) {}
}
