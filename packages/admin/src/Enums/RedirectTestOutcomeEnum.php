<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** How a server-side test of a redirect ended. */
enum RedirectTestOutcomeEnum: string
{
    /** The chain ended on a page that answered below 400. */
    case Works = 'works';

    /** The chain ended on a page that answered 400 or above. */
    case ErrorPage = 'error_page';

    /** The source address answered without redirecting. */
    case NotRedirecting = 'not_redirecting';

    case Loop = 'loop';

    case TooManyHops = 'too_many_hops';

    /** A hop pointed at an address the outbound guard refuses, such as a private network. */
    case Blocked = 'blocked';

    /** A hop timed out or could not connect. */
    case Unreachable = 'unreachable';

    /** The redirect's site has no domain, so there is no address to request. */
    case NoDomain = 'no_domain';

    public function works(): bool
    {
        return $this === self::Works;
    }
}
