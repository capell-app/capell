<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class InstallOutOfMemoryException extends RuntimeException implements ShouldntReport
{
    public static function atStep(string $label, string $limit): self
    {
        return new self((string) __('capell-core::install.memory.ran_out', ['step' => $label, 'limit' => $limit]));
    }
}
