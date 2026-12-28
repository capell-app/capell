<?php

declare(strict_types=1);

namespace Capell\Frontend\Exceptions;

/**
 * The page needs files of a build that does not exist, as on a new site before its styles are built.
 */
final class FrontendStylesNotBuiltException extends FrontendResourcePlanException {}
