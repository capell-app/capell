<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageUrl;

/** Whether visitors can open a page or article now, for every place in the editor that links to it. */
final class VisitorAccess
{
    public static function isPublished(?object $page): bool
    {
        return $page instanceof Publishable
            && $page->publishVisibilityState() === PublishVisibilityStateEnum::published;
    }

    public static function canOpen(?object $page, ?PageUrl $address): bool
    {
        return self::isPublished($page) && $address?->status === true;
    }
}
