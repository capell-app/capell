<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;

/** Raised when a change would delete the last super admin's account. */
final class ProtectedAccountException extends RuntimeException implements TellsPeopleWhy
{
    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
