<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;

/** Something was refused for a reason the person can do something about. The message is that reason, translated. */
final class RefusedWithReasonException extends RuntimeException implements TellsPeopleWhy
{
    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
