<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

use Illuminate\Contracts\Support\Htmlable;

/**
 * Turns a Filament label, which may be a string or Htmlable, into plain text
 * for sorting, comparing and building identifiers.
 */
final class PlainLabel
{
    /**
     * @return ($label is null ? null : string)
     */
    public static function from(string|Htmlable|null $label): ?string
    {
        if ($label instanceof Htmlable) {
            return strip_tags($label->toHtml());
        }

        return $label;
    }
}
