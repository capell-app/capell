<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Pages;

use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Clusters\FixtureCluster;
use Filament\Pages\Page;

final class FixtureClusteredPage extends Page
{
    protected static ?string $cluster = FixtureCluster::class;

    protected static ?string $slug = 'fixture-clustered-page';

    // Declared here so the test reads this page's own flag, not the one Filament's pages share.
    protected static bool $shouldRegisterNavigation = true;

    protected string $view = 'capell-admin::components.pages.recovery-center-stub';
}
