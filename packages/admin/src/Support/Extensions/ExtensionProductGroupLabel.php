<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Extensions;

use Illuminate\Support\Str;

/**
 * Turns a package's product group key ("capell-ai", "capell-search-seo") into the
 * words an editor reads: no "Capell" prefix, and acronyms in capitals.
 */
final class ExtensionProductGroupLabel
{
    /** @var array<string, string> */
    private const array ACRONYMS = [
        'Ai' => 'AI',
        'Crm' => 'CRM',
        'Seo' => 'SEO',
        'Cms' => 'CMS',
        'Api' => 'API',
    ];

    public static function for(?string $productGroup): ?string
    {
        if ($productGroup === null || mb_trim($productGroup) === '') {
            return null;
        }

        $words = Str::of($productGroup)->replace(['-', '_'], ' ')->headline()->explode(' ')->filter();

        if ($words->count() > 1 && $words->first() === 'Capell') {
            $words = $words->slice(1);
        }

        return $words
            ->map(fn (string $word): string => self::ACRONYMS[$word] ?? $word)
            ->implode(' ');
    }
}
