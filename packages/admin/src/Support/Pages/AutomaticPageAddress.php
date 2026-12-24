<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Models\Translation;
use Illuminate\Support\Str;

/** The address a page gets by itself, for its title or name, when nobody typed one. */
final class AutomaticPageAddress
{
    /** What the web addresses table holds, for the whole address with the pages above it. */
    public const int WHOLE_ADDRESS_LENGTH = 191;

    /** One page's own part, which leaves room for the pages above it. */
    public const int LENGTH = 100;

    /**
     * From the first of these texts whose letters give an address, such as the title, then the name. Some
     * scripts give none, so the page is numbered instead: page-1, page-2 and so on.
     *
     * @param  list<mixed>  $texts
     */
    public static function make(array $texts, ?int $languageId = null, string $word = 'page'): string
    {
        foreach ($texts as $text) {
            $address = is_string($text) ? self::fromText($text) : '';

            if ($address !== '') {
                return $address;
            }
        }

        return self::numbered($languageId, $word);
    }

    /** A long text is cut after a whole word. */
    public static function fromText(string $text): string
    {
        $address = Str::slug($text);

        if (strlen($address) <= self::LENGTH) {
            return $address;
        }

        return substr((string) preg_replace('/-[^-]*$/', '', substr($address, 0, self::LENGTH + 1)), 0, self::LENGTH);
    }

    private static function numbered(?int $languageId, string $word): string
    {
        // Every site and parent counts, so the number is free wherever the page goes.
        $taken = Translation::query()
            ->when($languageId !== null, fn ($query) => $query->where('language_id', $languageId))
            ->where('meta->slug', 'like', $word . '-%')
            ->toBase()
            ->pluck('meta')
            ->map(static fn (mixed $meta): mixed => data_get(json_decode((string) $meta, true), 'slug'))
            ->flip();

        for ($number = 1; $taken->has($word . '-' . $number); $number++) {
            // The next free number is wanted.
        }

        return $word . '-' . $number;
    }
}
