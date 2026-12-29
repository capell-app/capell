<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\CapellAdminManager;
use Illuminate\Support\ServiceProvider;
use Override;

/** A package that throws away the admin's list of screens once the application has started. */
final class ForgetfulPackageProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->booted(function (): void {
            $this->app->forgetInstance(AdminSurfaceContributionRegistry::class);
            $this->app->forgetInstance(CapellAdminManager::class);
        });
    }
}
