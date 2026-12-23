<?php

declare(strict_types=1);

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\RecentlyDeletedPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Filament\Resources\BlockTemplates\BlockTemplateResource;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\InboundWebhookEvents\InboundWebhookEventResource;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\NavigationLimits;
use Capell\Admin\Tests\Support\StoredWebhookEvent;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;

/** @return Collection<int, NavigationGroup> */
function bootAdminNavigation(): Collection
{
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();

    return collect(Filament::getNavigation());
}

it('places every core screen in its agreed group', function (string $class, ?NavigationGroupEnum $group): void {
    expect($class::getNavigationGroup())->toBe($group);
})->with([
    [CapellDashboard::class, null],
    [PageResource::class, NavigationGroupEnum::Website],
    [RedirectResource::class, NavigationGroupEnum::Website],
    [MediaResource::class, NavigationGroupEnum::Website],
    [LayoutResource::class, NavigationGroupEnum::Design],
    [ThemeResource::class, NavigationGroupEnum::Design],
    [BlockTemplateResource::class, NavigationGroupEnum::Design],
    [BlueprintResource::class, NavigationGroupEnum::Design],
    [AnalyticsDashboard::class, NavigationGroupEnum::Reports],
    [DashboardToolsPage::class, NavigationGroupEnum::Website],
    [UserResource::class, NavigationGroupEnum::Users],
    [ActivityResource::class, NavigationGroupEnum::Users],
    [SettingsPage::class, NavigationGroupEnum::Settings],
    [SiteResource::class, NavigationGroupEnum::Settings],
    [LanguageResource::class, NavigationGroupEnum::Settings],
    [SiteHealthPage::class, NavigationGroupEnum::Settings],
    [SecurityPage::class, NavigationGroupEnum::Settings],
    [ExtensionsPage::class, NavigationGroupEnum::Settings],
    [UpgradePage::class, NavigationGroupEnum::Settings],
    [InboundWebhookEventResource::class, NavigationGroupEnum::Developer],
]);

it('builds the administrator sidebar with the dashboard first and the fixed groups in order', function (): void {
    test()->actingAsAdmin();
    $groups = bootAdminNavigation();

    $labels = $groups->map(fn (NavigationGroup $group): ?string => PlainLabel::from($group->getLabel()))->all();
    $expectedOrder = array_map(fn (NavigationGroupEnum $case): string => $case->getLabel(), [...NavigationGroupEnum::sidebar(), NavigationGroupEnum::Developer]);

    expect($labels[0])->toBeNull()
        ->and(collect($groups->first()?->getItems())->map(fn (NavigationItem $item): string => $item->getKey())
            ->values()->all())->toBe([CapellDashboard::class])
        ->and(array_values(array_intersect($expectedOrder, $labels)))->toBe(array_values(array_filter($labels)))
        ->and(collect($groups->firstWhere(fn (NavigationGroup $group): bool => $group->getLabel() === 'Website')?->getItems())
            ->map(fn (NavigationItem $item): string => $item->getKey())->take(2)->all())
        ->toBe([PageResource::class, MediaResource::class]);
});

it('nests roles under users in the settings group', function (): void {
    test()->actingAsAdmin();
    $users = bootAdminNavigation()->firstWhere(fn (NavigationGroup $group): bool => $group->getLabel() === 'Settings');

    expect($users)->toBeInstanceOf(NavigationGroup::class);
    assert($users instanceof NavigationGroup);
    $userItem = collect($users->getItems())->first(fn (NavigationItem $item): bool => $item->getKey() === UserResource::class);
    expect(collect($userItem?->getChildItems())->map(fn (NavigationItem $item): string => $item->getKey())->all())->toContain(RoleResource::class);
});

it('moves recently deleted from the groups to the sidebar footer', function (): void {
    test()->actingAsAdmin();
    $keys = bootAdminNavigation()->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
        ->map(fn (NavigationItem $item): string => $item->getKey())->all();

    expect(RecentlyDeletedPage::shouldRegisterNavigation())->toBeFalse()
        ->and($keys)->not->toContain(RecentlyDeletedPage::class);
});

it('keeps the core sidebar within the agreed limits', function (): void {
    test()->actingAsAdmin();
    $groups = bootAdminNavigation()->filter(fn (NavigationGroup $group): bool => $group->getLabel() !== null);

    expect($groups->count())->toBeLessThanOrEqual(NavigationLimits::maxGroups());

    expect(sidebarItemKeysByGroup($groups)['Website'])->toHaveCount(2)
        ->and(NavigationLimits::maxWebsiteItems())->toBe(6)
        ->and(count(sidebarItemKeysByGroup($groups)['Settings']))->toBeLessThanOrEqual(5);

    foreach ($groups as $group) {
        $count = collect($group->getItems())->count();
        expect($count)->toBeLessThanOrEqual(NavigationLimits::maxItemsPerGroup(), PlainLabel::from($group->getLabel()) . ' is over the item limit');

        // Developer and Grow are the groups packages fill; Core alone contributes
        // only the webhook log and the traffic page to them.
        if (in_array($group->getLabel(), [NavigationGroupEnum::Developer->getLabel(), NavigationGroupEnum::Marketing->getLabel()], true)) {
            continue;
        }

        expect($count)->toBeGreaterThanOrEqual(NavigationLimits::minItemsPerGroup(), PlainLabel::from($group->getLabel()) . ' has too few items');
    }
});

it('hides groups the person has nothing to open in', function (): void {
    test()->actingAsUser();
    $urls = bootAdminNavigation()->flatMap(fn (NavigationGroup $group): Collection => collect($group->getItems()))
        ->map(fn (NavigationItem $item): ?string => $item->getUrl())->all();

    expect($urls)->not->toContain(MediaResource::getUrl())->not->toContain(LayoutResource::getUrl());
    foreach (bootAdminNavigation() as $group) {
        expect($group->getItems())->not->toBeEmpty();
    }
});

/**
 * @param  Collection<int, NavigationGroup>  $groups
 * @return array<string, array<int, string>>
 */
function sidebarItemKeysByGroup(Collection $groups): array
{
    return $groups
        ->filter(fn (NavigationGroup $group): bool => $group->getLabel() !== null)
        ->mapWithKeys(fn (NavigationGroup $group): array => [
            PlainLabel::from($group->getLabel()) => collect($group->getItems())->map(fn (NavigationItem $item): string => $item->getKey())->values()->all(),
        ])
        ->all();
}

it('shows a super admin Settings for running the site, with the developer tools in their own group after it', function (): void {
    // Catches: a fresh install, which has no developer role, hiding the tools from the super admin.
    StoredWebhookEvent::create();
    test()->actingAsAdmin();
    $groups = sidebarItemKeysByGroup(bootAdminNavigation());

    expect($groups)->not->toHaveKey('Tools')->not->toHaveKey('System')
        ->and(array_key_last($groups))->toBe('Developer')
        ->and($groups['Settings'])->toBe([SettingsPage::class, SiteResource::class, UserResource::class, ExtensionsPage::class, SiteHealthPage::class])
        ->and($groups['Developer'])->toContain(InboundWebhookEventResource::class);
});

it('shows a developer the developer tools in their own group, not under Settings', function (): void {
    StoredWebhookEvent::create();
    $this->actingAsDeveloper();
    $groups = sidebarItemKeysByGroup(bootAdminNavigation());

    expect($groups['Developer'])->toContain(InboundWebhookEventResource::class)
        ->and($groups['Settings'])->not->toContain(InboundWebhookEventResource::class);
});

it('lets a site owner without developer permissions run the site from Settings and shows no Developer group', function (): void {
    $permissions = ['ViewAny:Site', 'ViewAny:Language', 'View:SiteHealthPage'];
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAs(test()->createUserWithPermission($permissions));
    $groups = sidebarItemKeysByGroup(bootAdminNavigation());

    expect($groups)->toHaveKey('Settings')->not->toHaveKey('Developer')
        ->and($groups['Settings'])->toBe([SettingsListPage::class, SiteResource::class, SiteHealthPage::class]);
});

it('shows cluster and resource sub-navigation as tabs above the content so tables keep the full width', function (): void {
    test()->actingAsAdmin();
    bootAdminNavigation();

    expect(Filament::getSubNavigationPosition())->toBe(SubNavigationPosition::Top);
});

it("keeps Redirects out of an editor's sidebar and shows it to people who may delete redirects", function (): void {
    // Catches: an editor, who holds PageUrl permissions to edit a page's own URLs, being offered Redirects.
    foreach (['ViewAny:PageUrl', 'View:PageUrl', 'Create:PageUrl', 'Update:PageUrl', 'Delete:PageUrl'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    test()->actingAs(test()->createUserWithPermission(['ViewAny:PageUrl', 'View:PageUrl', 'Create:PageUrl', 'Update:PageUrl']));
    $editor = RedirectResource::shouldRegisterNavigation();

    test()->actingAs(test()->createUserWithPermission(['ViewAny:PageUrl', 'Delete:PageUrl']));
    $manager = RedirectResource::shouldRegisterNavigation();

    expect($editor)->toBeFalse()->and($manager)->toBeTrue();
});
