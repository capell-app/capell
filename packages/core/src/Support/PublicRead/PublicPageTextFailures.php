<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Throwable;

/**
 * Reports a package that cannot say whether text is hidden once for each
 * request, job or command, however many pages it is asked about.
 */
final class PublicPageTextFailures
{
    /** @var array<string, true> */
    private array $reported = [];

    public function report(string $contributor, Throwable $throwable): void
    {
        if (isset($this->reported[$contributor])) {
            return;
        }

        $this->reported[$contributor] = true;
        report($throwable);
    }
}
