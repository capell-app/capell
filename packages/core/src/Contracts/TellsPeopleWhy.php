<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

use Throwable;

/**
 * An expected refusal that can say, in the words of the person at the screen, why it refused and what to do next.
 * The admin shows this sentence as it is. Any other exception is a fault: the person gets a reference, and the
 * exception goes to the log under that reference.
 */
interface TellsPeopleWhy extends Throwable
{
    /** Plain text in the person's language: no table, class or file names. */
    public function whyForPeople(): string;
}
