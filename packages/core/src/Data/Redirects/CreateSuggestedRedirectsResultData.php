<?php

declare(strict_types=1);

namespace Capell\Core\Data\Redirects;

use Capell\Core\Actions\Redirects\CreateSuggestedRedirectsAction;

/**
 * What {@see CreateSuggestedRedirectsAction} did: the addresses it redirected, and each one it
 * left alone with the reason.
 */
final readonly class CreateSuggestedRedirectsResultData
{
    /**
     * @param  list<string>  $created  the source addresses now redirected
     * @param  list<array{url: string, reason: string}>  $skipped
     */
    public function __construct(
        public array $created,
        public array $skipped,
    ) {}
}
