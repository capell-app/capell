<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use InvalidArgumentException;

final class ResourcePageViewReplacementException extends InvalidArgumentException
{
    public static function notAFilamentPage(string $page): self
    {
        return new self(sprintf("[%s] is not a Filament page, so its view cannot be replaced. Name a page class, such as a resource's View or Edit page.", $page));
    }

    public static function rendersItsOwnView(string $page, string $declaringClass): self
    {
        return new self(sprintf('[%s] chooses its view in %s::getView(), so a replacement would be ignored. Replace the view in that page class instead.', $page, $declaringClass));
    }

    public static function missingView(string $page, string $view): self
    {
        return new self(sprintf('The view [%s] registered to replace the view of [%s] does not exist. Check the view name and that its namespace is registered.', $view, $page));
    }
}
