<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Dashboard;

use Capell\Core\Models\Page;

/**
 * An extension that takes pages for review says which drafts wait, so "Your work" does not call them unfinished.
 *
 * @experimental
 */
interface DraftsSentForReview
{
    /**
     * @param  list<Page>  $pages
     * @return list<int> the keys of those that wait for review
     */
    public function waitingAmong(array $pages): array;
}
