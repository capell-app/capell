<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Pages;

use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Clusters\FixtureCluster;
use Filament\Pages\Page;

/**
 * A clustered page that inherits the navigation flag Filament's pages share, as package pages usually do.
 */
final class FixtureInheritingClusteredPage extends Page
{
    protected static ?string $cluster = FixtureCluster::class;

    protected static ?string $slug = 'fixture-inheriting-clustered-page';

    protected string $view = 'capell-admin::components.pages.recovery-center-stub';
}
