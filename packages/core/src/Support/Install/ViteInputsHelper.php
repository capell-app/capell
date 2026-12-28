<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Support\Patching\JavascriptComments;

/** Tells whether a Vite configuration really uses the helper that adds Capell's build inputs. */
final class ViteInputsHelper
{
    /** True when the configuration uses the helper that Capell ships. */
    public static function isIntegrated(string $configuration): bool
    {
        return self::isUsed($configuration)
            && str_contains(JavascriptComments::blank($configuration), 'capell-vite-inputs.js');
    }

    public static function isUsed(string $configuration): bool
    {
        $code = JavascriptComments::blank($configuration);

        // A plain import adds nothing by itself. One that gives the helper another name is left in: it is used by that name.
        $withoutImports = preg_replace('/\bimport\s*\{\s*(?:\w+\s*,\s*)*\w+\s*,?\s*\}\s*from\b/', '', $code) ?? $code;

        return str_contains($withoutImports, 'capellViteInputs');
    }

    public static function isImported(string $configuration): bool
    {
        return preg_match('/\bimport\b[^;\'"]*\bcapellViteInputs\b[^;\'"]*\bfrom\b/', JavascriptComments::blank($configuration)) === 1;
    }
}
