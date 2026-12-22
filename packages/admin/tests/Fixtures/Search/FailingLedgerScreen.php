<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Override;
use RuntimeException;

/** Its access check fails, as a broken package's would. */
final class FailingLedgerScreen extends PackageScreen
{
    #[Override]
    public static function canAccess(): bool
    {
        throw new RuntimeException('Package screen failed');
    }
}
