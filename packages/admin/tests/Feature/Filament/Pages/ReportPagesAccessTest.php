<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\PageEnum;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    AssignPermissionsToRole::run(pages: PageEnum::cases());
    SeedDefaultRolesAction::run();
});

it('keeps core admin report page permissions seedable', function (): void {
    expect(Role::findByName('super_admin')->permissions()->pluck('name')->all())
        ->toContain('View:ReportsPage', 'View:SiteHealthPage', 'View:SiteAdminMetricsPage');
});
