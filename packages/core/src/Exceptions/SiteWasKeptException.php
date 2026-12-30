<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** Undoes the deletion of a site that a rule of the site or of an extension stopped. It never leaves the action. */
final class SiteWasKeptException extends RuntimeException {}
