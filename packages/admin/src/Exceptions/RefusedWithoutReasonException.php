<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;

/** Something, such as a listener of an extension, answered no and did not say why. */
final class RefusedWithoutReasonException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(string $message = 'A listener or a model refused the change without a reason.')
    {
        parent::__construct($message);
    }

    public function whyForPeople(): string
    {
        return (string) __('capell-admin::outcome.reason.unexplained');
    }
}
