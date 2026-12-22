<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Override;

/** Its package keeps it out of the menu, whoever is signed in. */
final class UnlistedLedgerScreen extends PackageScreen
{
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
