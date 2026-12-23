<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Search;

use Spatie\LaravelData\Data;

/**
 * A screen, a settings tab, an action or a question the admin search box can open. Entries are built for the
 * person searching, so each one is already something they are allowed to open.
 */
final class AdminSearchEntryData extends Data
{
    /**
     * @param  list<string>  $keywords  extra words the entry is found by, besides its label
     * @param  string|null  $about  what it is for, shown under the label; the search does not look in it
     */
    public function __construct(
        public readonly string $label,
        public readonly string $url,
        public readonly ?string $description = null,
        public readonly array $keywords = [],
        public readonly ?string $about = null,
    ) {}

    /**
     * Whether every word of the search appears in the label, description or keywords.
     */
    public function matches(string $search): bool
    {
        // Someone asking a question may end it with a question mark.
        $words = preg_split('/[\s?]+/', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return false;
        }

        $haystack = mb_strtolower(implode(' ', [$this->label, $this->description ?? '', ...$this->keywords]));

        return array_all($words, fn (string $word): bool => str_contains($haystack, $word));
    }

    /**
     * Lower ranks first: a label that starts with the search, then one that contains it, then the rest.
     */
    public function rank(string $search): int
    {
        $label = mb_strtolower($this->label);
        $search = mb_strtolower(trim($search));

        return match (true) {
            str_starts_with($label, $search) => 0,
            str_contains($label, $search) => 1,
            default => 2,
        };
    }

    /** @return array<string> the lines shown under the label, without a name of their own */
    public function details(): array
    {
        return $this->about === null ? [] : [$this->about];
    }
}
