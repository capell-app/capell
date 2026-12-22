<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Capell\Admin\Enums\NavigationGroupEnum;
use Override;

/** A developer tool, which the menu shows only to developers. */
final class DeveloperLedgerScreen extends PackageScreen
{
    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Developer;
    }
}
