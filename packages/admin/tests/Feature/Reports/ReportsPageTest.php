<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Reports\AccessibilityReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PackageReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Resources\BlockTemplates\BlockTemplateResource;
use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Settings\AdminSettings;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** @return list<string> Every sidebar label the signed-in person sees, children included. */
function reportsPageSidebarLabels(): array
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();

    $labels = [];

    $label = static fn (NavigationItem $item): string => strip_tags((string) (is_string($item->getLabel()) ? $item->getLabel() : $item->getLabel()->toHtml()));

    foreach (Filament::getNavigation() as $group) {
        $items = $group instanceof NavigationGroup ? collect($group->getItems())->all() : [$group];

        foreach ($items as $item) {
            if (! $item instanceof NavigationItem) {
                continue;
            }

            $labels[] = $label($item);

            foreach (collect($item->getChildItems())->all() as $child) {
                if ($child instanceof NavigationItem) {
                    $labels[] = $label($child);
                }
            }
        }
    }

    return $labels;
}

it('keeps reports and Block templates out of the sidebar, with Site health still in it', function (): void {
    test()->actingAsAdmin();

    $labels = reportsPageSidebarLabels();

    expect($labels)->toContain(SiteHealthPage::getNavigationLabel())
        ->not->toContain(ReportsPage::getNavigationLabel())
        ->not->toContain(AccessibilityReadinessReport::getNavigationLabel())
        ->not->toContain(PublicRenderSafetyReport::getNavigationLabel())
        ->not->toContain(BlockTemplateResource::getNavigationLabel());
});

it('lists each report the person may open with a link to it', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ReportsPage::class)
        ->assertSuccessful()
        ->assertSeeText(AccessibilityReadinessReport::getNavigationLabel())
        ->assertSeeText((string) AccessibilityReadinessReport::getReportDefinition()?->resolvedDescription())
        ->assertSee(AccessibilityReadinessReport::getUrl(), false)
        ->assertSee(PublicRenderSafetyReport::getUrl(), false);
});

it("leaves out a report switched off for the person's role", function (): void {
    Role::findOrCreate('editor', 'web');
    Permission::findOrCreate('View:PublicRenderSafetyReport', 'web');
    Permission::findOrCreate('View:AccessibilityReadinessReport', 'web');
    $settings = AdminSettings::instance();
    $settings->enabled_reports_by_role = ['editor' => ['core.public_render_safety' => false]];
    $settings->save();

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo(['View:PublicRenderSafetyReport', 'View:AccessibilityReadinessReport']);

    Livewire::test(ReportsPage::class)
        ->assertSuccessful()
        ->assertSee(AccessibilityReadinessReport::getUrl(), false)
        ->assertDontSee(PublicRenderSafetyReport::getUrl(), false);
});

it('leaves out a report the person lacks permission to open', function (): void {
    Role::findOrCreate('editor', 'web');
    Permission::findOrCreate('View:PublicRenderSafetyReport', 'web');
    Permission::findOrCreate('View:AccessibilityReadinessReport', 'web');

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:AccessibilityReadinessReport');

    Livewire::test(ReportsPage::class)
        ->assertSuccessful()
        ->assertSee(AccessibilityReadinessReport::getUrl(), false)
        ->assertDontSee(PublicRenderSafetyReport::getUrl(), false);
});

it('lists the site reports on Site health with a link, and leaves page reports to the Pages list', function (): void {
    test()->actingAsAdmin();

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSeeText(__('capell-admin::generic.site_health_reports'))
        ->assertSeeText(PublicRenderSafetyReport::getNavigationLabel())
        ->assertSee(PublicRenderSafetyReport::getUrl(), false)
        ->assertDontSee(AccessibilityReadinessReport::getUrl(), false);
});

it('lists on Site health only the site reports the person may open', function (): void {
    Role::findOrCreate('editor', 'web');
    foreach (['View:SiteHealthPage', 'View:PublicRenderSafetyReport', 'View:PackageReadinessReport'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo(['View:SiteHealthPage', 'View:PackageReadinessReport']);

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSee(PackageReadinessReport::getUrl(), false)
        ->assertDontSee(PublicRenderSafetyReport::getUrl(), false);
});

it('leaves the reports list off Site health when the person may open no site report', function (): void {
    Role::findOrCreate('editor', 'web');
    Permission::findOrCreate('View:SiteHealthPage', 'web');

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');

    Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertDontSeeText(__('capell-admin::generic.site_health_reports_description'));
});

it('keeps the Reports address working for saved links', function (): void {
    test()->actingAsAdmin();

    test()->get(ReportsPage::getUrl())->assertOk();
});

it('refuses the Reports page to someone who may open no report', function (): void {
    test()->actingAsUser();

    test()->get(ReportsPage::getUrl())->assertForbidden();
});

it('links to block templates from the Blueprints list header', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ManageBlueprints::class)
        ->assertSuccessful()
        ->assertActionVisible('blockTemplates')
        ->assertActionHasUrl('blockTemplates', BlockTemplateResource::getUrl());
});
