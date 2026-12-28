<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Render;

use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers "not found" for a page number after the last page of a list.
 *
 * Only the list knows, while it is drawn, and by then the answer has begun as a found page. So the list leaves a note on
 * the request, and the answer gets its status once the whole page is drawn. It keeps what it says: the sentence and the
 * link to the first page.
 */
final class PastLastPageResponse
{
    private const string PAST_LAST_PAGE = 'capell.frontend.list_past_last_page';

    private const string HAS_ENTRIES = 'capell.frontend.list_page_has_entries';

    public static function notePastLastPage(Request $request): void
    {
        $request->attributes->set(self::PAST_LAST_PAGE, true);

        // Anybody can ask for any number, and a stored answer would hide the page once the list has grown that far.
        PrivateFrontendResponse::mark($request);
    }

    /** Lists on one page can share the page number. When one of them reaches that far, the page is there. */
    public static function noteEntries(Request $request): void
    {
        $request->attributes->set(self::HAS_ENTRIES, true);
    }

    public static function applyTo(Request $request, Response $response): void
    {
        if ($request->attributes->get(self::PAST_LAST_PAGE) !== true || $response->getStatusCode() !== Response::HTTP_OK) {
            return;
        }

        PrivateFrontendResponse::applyHeaders($response);

        if ($request->attributes->get(self::HAS_ENTRIES) !== true) {
            $response->setStatusCode(Response::HTTP_NOT_FOUND);
        }
    }
}
