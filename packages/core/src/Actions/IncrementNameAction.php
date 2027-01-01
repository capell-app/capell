<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Lorisleiva\Actions\Action;

/**
 * Increments a trailing "(n)", or appends "(2)". Any other number is part of the name.
 */
final class IncrementNameAction extends Action
{
    public function handle(string $name, string $separator = ' '): string
    {
        // Match ' (n)' at the end, where n is a number
        if (preg_match('/^(.*) \((\d+)\)$/', $name, $matches)) {
            $base = $matches[1];
            $num = (int) $matches[2] + 1;

            return sprintf('%s (%d)', $base, $num);
        }

        // Default: add ' (2)'
        return $name . ' (2)';
    }
}
