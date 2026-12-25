<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

/** Reached from the tabs of its cluster, so the menu never lists it by itself. */
final class ClusteredLedgerScreen extends PackageScreen
{
    protected static ?string $cluster = LedgerCluster::class;
}
