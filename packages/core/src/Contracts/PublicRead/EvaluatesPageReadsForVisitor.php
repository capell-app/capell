<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\PublicRead;

use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Illuminate\Http\Request;

/**
 * Implemented by a public-read eligibility contributor that can also answer
 * for the visitor who is asking, by the same rules as the page itself.
 *
 * Asked for a list on a page that is itself closed to strangers: the list
 * follows the same access check as the page, for the same visitor, and is not
 * stored. Every other list holds what everybody may open, and asks
 * arePubliclyReadable().
 *
 * @experimental
 */
interface EvaluatesPageReadsForVisitor
{
    /**
     * Asked once for a whole list, so read what is needed together and never
     * once for each page. Return false whenever the answer cannot be
     * determined safely.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates  with absolute URLs
     * @return list<bool> one decision per candidate, in order
     */
    public function areReadableBy(Request $visitor, array $candidates): array;
}
