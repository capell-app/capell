<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** A step that failed in a process of its own, which has already reported the cause. */
final class InstallStepFailedException extends RuntimeException implements ShouldntReport {}
