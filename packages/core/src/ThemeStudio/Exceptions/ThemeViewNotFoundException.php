<?php

declare(strict_types=1);

namespace Capell\Core\ThemeStudio\Exceptions;

use InvalidArgumentException;
use Throwable;

/** A theme was asked to show a page whose layout names a view that neither the theme nor its parents have. */
class ThemeViewNotFoundException extends InvalidArgumentException
{
    public static function forLayout(string $themeKey, string $layoutName, string $view, ?Throwable $previous = null): self
    {
        return new self(sprintf('Theme [%s] has no view [%s] for the layout [%s].', $themeKey, $view, $layoutName), previous: $previous);
    }
}
