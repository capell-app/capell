<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\PublicRead;

/**
 * Lets a package's page-like record be open and stay out of lists: it answers
 * at its address, and no public list names it (site map, search, sitemap,
 * feeds, related and latest pages).
 *
 * Register one for each record type with PublicListingRegistry. A record
 * whose type has none is listed whenever it may be read. A link that somebody
 * places by hand, in a text or a menu, is not a list.
 *
 * @experimental
 */
interface KeepsRecordsOutOfLists
{
    /** The morph type of the records this answers for. */
    public function pageableType(): string;

    /**
     * Asked once for a whole list, so answer with one query.
     *
     * @param  non-empty-list<int|string>  $ids
     * @return list<int|string> the ids among them that stay out of lists
     */
    public function keptOutOfLists(array $ids): array;
}
