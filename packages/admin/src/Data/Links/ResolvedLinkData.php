<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Links;

use Spatie\LaravelData\Data;

/** Either the address to link to, or what is wrong with the one that was typed. */
final class ResolvedLinkData extends Data
{
    public function __construct(
        public readonly ?string $address,
        public readonly ?string $problem,
    ) {}

    public static function to(string $address): self
    {
        return new self($address, null);
    }

    public static function refused(string $problem): self
    {
        return new self(null, $problem);
    }
}
