<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Override;

/** In the menu, but only for people this person is not one of. */
final class ForbiddenLedgerScreen extends PackageScreen
{
    #[Override]
    public static function canAccess(): bool
    {
        return false;
    }
}
