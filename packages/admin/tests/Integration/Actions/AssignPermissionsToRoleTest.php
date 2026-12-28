<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('assigns permissions to a role', function (): void {
    // Call action with enums as expected by signature; it perform-builder side effects and returns void
    AssignPermissionsToRole::run(
        resources: [ResourceEnum::User],
        pages: [PageEnum::SettingsPage],
        widgets: [FilamentWidgetEnum::SiteStatsOverviewFilamentWidget],
    );

    expect(Permission::query()->where('name', 'View:SettingsPage')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'View:SiteStatsOverviewFilamentWidget')->exists())->toBeTrue()
        ->and(Role::findByName('super_admin')->permissions()->pluck('name')->all())
        ->toContain('View:SettingsPage')
        ->toContain('View:SiteStatsOverviewFilamentWidget');
});

it('creates no permission when no screen is given', function (): void {
    $before = Permission::query()->pluck('name')->all();

    AssignPermissionsToRole::run();

    expect(Permission::query()->pluck('name')->all())->toEqualCanonicalizing($before);
});
