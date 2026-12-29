<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Another installation holds the application. Nothing failed: this one has not started. */
final class InstallAlreadyRunningException extends RuntimeException implements ShouldntReport {}
