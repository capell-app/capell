<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** The process of a step ended without saying how the step went. */
final class InstallStepCutOffException extends RuntimeException {}
