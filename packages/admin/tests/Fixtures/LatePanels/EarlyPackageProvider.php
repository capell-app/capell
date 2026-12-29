<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
use Illuminate\Support\ServiceProvider;
use Override;

/** A package that registers between Core and Admin and adds its screen at once. */
final class EarlyPackageProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(EarlyHelpPage::class));
    }
}
