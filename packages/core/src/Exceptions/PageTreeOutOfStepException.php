<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use LogicException;

/**
 * Thrown before a page is moved when its stored place in the tree cannot be right, so moving it would
 * spread the damage. The tree is rebuilt from each page's parent and the move is tried again.
 *
 * @internal
 */
final class PageTreeOutOfStepException extends LogicException {}
