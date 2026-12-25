<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\PublicRead;

/**
 * Implemented by a KeepsRecordsOutOfLists that can say cheaply whether any
 * record stays out of lists. While none does, a list that would have to be
 * read piece by piece can be counted and paged as usual. Without this
 * interface the answer is taken to be yes.
 *
 * @experimental
 */
interface KnowsWhetherRecordsStayOutOfLists
{
    /** @param  int|null  $siteId  only records of this site; null for every site */
    public function anyStayOutOfLists(?int $siteId = null): bool;
}
