<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Capell\Core\Facades\CapellCore;
use Override;

/** Asks about another package that is not on this site, to choose the entry it belongs under. */
final class FailingParentScreen extends PackageScreen
{
    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return CapellCore::getPackage('vendor/not-on-this-site')->isInstalled() ? 'Articles' : null;
    }
}
