<?php

declare(strict_types=1);

namespace Capell\Core\Enums;

enum ActivityBucketSubjectEnum: string
{
    case PageView = 'page_view';
    case SearchTerm = 'search_term';
    case Click = 'click';
    /** A request the site answered with its not-found page, keyed by the requested path. */
    case NotFound = 'not_found';
}
