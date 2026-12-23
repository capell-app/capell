<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\GrantCapellDefaultRolePermissionsAction;
use Capell\Admin\Actions\Navigation\BuildSettingsScreensAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Actions\Shield\ResolveDefaultRolePermissionsAction;
use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Core\Models\Site;
use Filament\Facades\Filament;

use function Pest\Laravel\get;

use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    // A fresh install: Capell's permissions and its default roles, and one site.
    EnsureCapellPermissionsAction::run();
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Install);
    SeedDefaultRolesAction::run();
    // The menus package's permissions, as when it is installed.
    foreach (['ViewAny:Navigation', 'View:Navigation'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    Site::factory()->createOne();
});

/** @return array<string, list<string>> sidebar group label => item labels, in display order */
function editorSidebar(): array
{
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();

    $sidebar = [];
    foreach (Filament::getNavigation() as $group) {
        $label = (string) PlainLabel::from($group->getLabel() ?? '');
        foreach (collect($group->getItems()) as $item) {
            $sidebar[$label][] = (string) PlainLabel::from($item->getLabel());
            foreach (collect($item->getChildItems()) as $child) {
                if ($child->isVisible()) {
                    $sidebar[$label][] = (string) PlainLabel::from($child->getLabel());
                }
            }
        }
    }

    return $sidebar;
}

/** @return array<string, list<string>> heading on the Settings screen => the screens under it */
function settingsScreensOf(): array
{
    return collect(BuildSettingsScreensAction::run())
        ->mapWithKeys(fn (SettingsHubGroupData $group): array => [$group->group->getLabel() => array_column($group->entries, 'label')])
        ->all();
}

it('shows an editor only the writing and publishing screens', function (): void {
    test()->actingAsRole('editor');

    expect(editorSidebar())->toBe([
        '' => [(string) __('capell-admin::navigation.group_dashboard')],
        'Website' => ['Pages', 'Media'],
    ]);

    // Menus are site structure: a fresh install's editor role does not get them.
    expect(ResolveDefaultRolePermissionsAction::run('editor', 'web'))->not->toContain('ViewAny:Navigation')->not->toContain('View:Navigation');

    // Site-wide figures are not reachable by address either.
    get(DashboardToolsPage::getUrl())->assertForbidden();
});

it('shows an administrator Pages and Media first, then the tools for running the site', function (): void {
    test()->actingAsAdmin();

    $sidebar = editorSidebar();

    expect($sidebar['Website'])->toBe(['Pages', 'Media'])
        ->and($sidebar['Settings'])->toContain('Settings', 'Site health', 'Users')
        ->and(settingsScreensOf())->toMatchArray([
            'Web addresses' => ['Redirects'],
            'Languages' => ['Translations', 'Languages'],
            'Running the site' => ['Charts and figures'],
        ]);

    get(DashboardToolsPage::getUrl())->assertOk();
});

it('keeps site-wide figures for the administrator role', function (): void {
    test()->actingAsRole('administrator');

    expect(editorSidebar()['Website'])->toBe(['Pages', 'Media'])
        ->and(settingsScreensOf())->toBe(['Web addresses' => ['Redirects'], 'Running the site' => ['Charts and figures']]);
});
