<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Diagnostics;

use Capell\Core\Data\Diagnostics\RequestSubjectData;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names the page or screen of a request that was slow. Asked only after the answer has gone, and only for a slow one.
 *
 * @internal
 */
interface NamesRequestSubject
{
    public const string TAG = 'capell.slow-pages.request-subject';

    /** Null leaves the request to the next one, and at last to its route. */
    public function subject(Request $request, Response $response): ?RequestSubjectData;
}
