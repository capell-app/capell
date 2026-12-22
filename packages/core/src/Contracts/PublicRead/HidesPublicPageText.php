<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\PublicRead;

use Capell\Core\Contracts\Pageable;
use Illuminate\Database\Eloquent\Model;

/**
 * Says whether a page's own text is hidden from visitors.
 *
 * A page can be public while the part of it that shows its text is hidden.
 * Projections built from the stored text rather than the rendered page
 * (llms.txt, Markdown copies, search, the headless API, the page's
 * description) cannot see that, so packages that can hide it answer here.
 *
 * Answer for the whole list at once. Each page's layout is loaded beforehand,
 * and nothing else is. A layout names its widgets but does not say whether they
 * are switched on, so read them when that matters, with a fixed number of
 * queries for each call and never one for each page. The served page and the
 * pages it lists are asked about again while it renders, when no query may run,
 * so keep what was read until the request ends.
 *
 * Do not catch an error: Core withholds the text and reports it.
 *
 * @experimental
 */
interface HidesPublicPageText
{
    public function key(): string;

    /**
     * @param  list<Pageable<Model>>  $pages
     * @return list<bool> one answer per page, in order
     */
    public function hidesPublicPageText(array $pages): array;
}
