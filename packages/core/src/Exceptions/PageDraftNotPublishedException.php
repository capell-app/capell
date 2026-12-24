<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** Nothing of the draft went live. */
final class PageDraftNotPublishedException extends RuntimeException
{
    /** @param  array<string, string>  $changedSince  what changed on the live page since the draft was started, by the key that accepts it */
    public function __construct(string $message, public readonly array $changedSince = [])
    {
        parent::__construct($message);
    }
}
