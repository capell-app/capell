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

    public static function emptyPanel(string $page): self
    {
        return new self(sprintf('The panel named for the view replacement of [%s] is empty. Name a panel id, or pass null to replace the view in every panel.', $page));
    }

    public static function rendersItsOwnView(string $page, string $declaringClass, string $method): self
    {
        return new self(sprintf('[%s] chooses its view in %s::%s(), so a replacement would be ignored. Replace the view in that page class instead.', $page, $declaringClass, $method));
    }
}
