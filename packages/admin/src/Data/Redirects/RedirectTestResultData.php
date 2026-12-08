<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Redirects;

use Capell\Admin\Enums\RedirectTestOutcomeEnum;
use Spatie\LaravelData\Data;

/**
 * The result of requesting a redirect's source address from the server and following
 * where it leads, hop by hop.
 */
final class RedirectTestResultData extends Data
{
    public function __construct(
        public readonly RedirectTestOutcomeEnum $outcome,
        /** The source address that was requested, or null when the site has no domain. */
        public readonly ?string $testedUrl = null,
        /** The status code of the first response. */
        public readonly ?int $statusCode = null,
        /** The Location header of the first response. */
        public readonly ?string $location = null,
        /** The last address reached, or the address that repeated or was refused. */
        public readonly ?string $finalUrl = null,
        /** The status code of the last response, when one arrived. */
        public readonly ?int $finalStatusCode = null,
        /** Redirects followed. */
        public readonly int $hops = 0,
        /** The host the outbound guard refused. */
        public readonly ?string $blockedHost = null,
    ) {}
}
