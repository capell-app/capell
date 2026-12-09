<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Reports\AccessibilityReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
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

it('shows one Reports item in the sidebar instead of one per report, and no Block templates item', function (): void {
    test()->actingAsAdmin();

    $labels = reportsPageSidebarLabels();

    expect($labels)->toContain(ReportsPage::getNavigationLabel())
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
