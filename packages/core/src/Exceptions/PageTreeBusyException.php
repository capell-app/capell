<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;
use Throwable;

/**
 * Thrown when a page could not be created, moved, deleted or restored because someone else's change to
 * the pages had not finished within a short wait. Nothing was saved, and the same request can be sent again.
 */
final class PageTreeBusyException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct((string) __('capell::message.page_tree_busy'), previous: $previous);
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
