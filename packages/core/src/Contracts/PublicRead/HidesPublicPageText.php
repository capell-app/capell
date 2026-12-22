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
 * It is asked once for each page in a list. The page's layout is loaded
 * beforehand; an implementation must not run a query of its own.
 *
 * @experimental
 */
interface HidesPublicPageText
{
    public function key(): string;

    /** @param  Pageable<Model>  $page */
    public function hidesPublicPageText(Pageable $page): bool;
}
