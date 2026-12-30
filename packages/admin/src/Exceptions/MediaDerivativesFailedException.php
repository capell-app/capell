<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;
use Throwable;

final class MediaDerivativesFailedException extends RuntimeException implements TellsPeopleWhy
{
    public static function afterRollback(Throwable $previous): self
    {
        return new self(__('capell-admin::media.derivatives_failed'), 0, $previous);
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
