<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\SettingsSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Filament\Resources\BlockTemplates\BlockTemplateResource;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Core\Support\Permissions\DeveloperTools;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

/**
 * Builds the sidebar from the fixed NavigationGroupEnum set: the dashboard
 * first and ungrouped, then each group in enum order, then the groups that the
 * site or a package from outside Capell named itself. Core items keep a fixed
 * order (Pages and Media lead Website) and package items follow
 * alphabetically, so package sort numbers can no longer reshuffle a group.
 * Website and Settings stay short: {@see SettingsScreens} says which of their
 * screens are reached from the Settings screen instead.
 */
final class AdminNavigationOrganiser
{
    /** @var list<class-string> */
    public const array CORE_ORDER = [
        CapellDashboard::class,
        PageResource::class,
        MediaResource::class,
        TranslationBoardPage::class,
        RedirectResource::class,
        LayoutResource::class,
        ThemeResource::class,
        BlockTemplateResource::class,
        BlueprintResource::class,
        AnalyticsDashboard::class,
        SiteAdminMetricsPage::class,
        DashboardToolsPage::class,
        SettingsPage::class,
        SettingsListPage::class,
        SiteResource::class,
        UserResource::class,
        RoleResource::class,
        PeoplePage::class,
        NotificationSettingsPage::class,
        ExtensionsPage::class,
        SiteHealthPage::class,
        LanguageResource::class,
        ActivityResource::class,
        ReportsPage::class,
        SecurityPage::class,
        UpgradePage::class,
    ];

    /** Marks a group of the site's own for the script in own-groups-initial-state. */
    private const string OWN_GROUP_ATTRIBUTE = 'data-capell-own-group';

    public function __construct(
        private readonly NavigationGroupResolver $resolver,
        private readonly SettingsScreens $settingsScreens,
    ) {}

    /**
     * @param  array<NavigationGroup>  $groups
     * @return list<NavigationGroup>
     */
    public function organise(array $groups): array
    {
        return $this->arrange($groups)[0];
    }

    /**
     * The sidebar's groups, and the screens reached from the Settings screen instead, each with its heading.
     *
     * @param  array<NavigationGroup>  $groups
     * @return array{list<NavigationGroup>, list<array{SettingsSectionEnum, NavigationItem}>}
     */
    public function arrange(array $groups): array
    {
        $keepsMenuShort = $this->keepsMenuShort();
        $isGuest = $this->isGuestInAHostsPanel();
        $ungrouped = [];
        $grouped = [];
        $own = [];
        $ownIcons = [];
        $entries = [];
        $parentCases = [];
        $hidden = [];
        $showDeveloperTools = $this->actorIsDeveloper();

        foreach ($groups as $group) {
            $items = array_values(collect($group->getItems())->all());

            foreach ($keepsMenuShort ? $this->withListedChildrenApart($items) : $items as $item) {
                $ownName = $this->ownGroupName($item, $group);

                if ($ownName !== null) {
                    $ownIcons[$ownName] ??= $group->getIcon();
                    $entries[] = [$item, $ownName];
                    if ($item->getParentItem() === null) {
                        $parentCases[$item->getKey()] = $ownName;
                        $parentCases[(string) $item->getLabel()] = $ownName;
                    }

                    continue;
                }

                $case = $this->resolver->resolve($item->getGroup() ?? $group->getLabel());

                if ($case instanceof NavigationGroupEnum && $case->isDeveloperOnly() && ! $showDeveloperTools) {
                    $hidden[$item->getKey()] = true;

                    continue;
                }

                $case = $case?->sidebarGroup();
                $entries[] = [$item, $case];
                if ($item->getParentItem() === null) {
                    $parentCases[$item->getKey()] = $case;
                    $parentCases[(string) $item->getLabel()] = $case;
                }
            }
        }

        foreach ($entries as [$item, $case]) {
            // A child with no group of its own follows its parent, so Filament
            // dropping it from a different group cannot hide it.
            $parentKey = $item->getParentItem();
            if ($parentKey !== null && isset($hidden[$parentKey])) {
                continue;
            }

            if ($parentKey !== null && $item->getGroup() === null && array_key_exists($parentKey, $parentCases)) {
                $case = $parentCases[$parentKey];
            }

            if (is_string($case)) {
                $own[$case][] = $item;

                continue;
            }

            if (! $case instanceof NavigationGroupEnum) {
                $ungrouped[] = $item;

                continue;
            }

            $grouped[$case->value][] = $item;
        }

        $replaced = $this->replacedKeys([...$ungrouped, ...array_merge([], ...array_values($grouped), ...array_values($own))]);
        $result = [];

        $ungrouped = $this->prepare($ungrouped, $replaced);
        if ($ungrouped !== []) {
            $result[] = NavigationGroup::make()->items($ungrouped);
        }

        // Filament shows a group's icon in the collapsed rail with its items in a
        // flyout; without one it lists every item, as an icon or a dot. Group icons
        // are only valid alongside item icons when the rail is in use.
        $railIcons = Filament::getCurrentOrDefaultPanel()?->isSidebarCollapsibleOnDesktop() ?? false;

        // Developers get a fifth, collapsed group of their own so their tools never
        // push Settings past its item limit; nobody else is shown it.
        $sidebar = $showDeveloperTools ? [...NavigationGroupEnum::sidebar(), NavigationGroupEnum::Developer] : NavigationGroupEnum::sidebar();

        $prepared = [];
        $listed = [];
        foreach ($sidebar as $case) {
            $items = $this->prepare($grouped[$case->value] ?? [], $replaced);
            [$prepared[$case->value], $groupListed] = match (true) {
                // A host's menu gives Capell one group, so screens for building a site are on the Settings screen there.
                $isGuest && in_array($case, [NavigationGroupEnum::Design, NavigationGroupEnum::Developer], true) => [[], $this->settingsScreens->listed($case, $items)],
                $keepsMenuShort => $this->settingsScreens->split($case, $items),
                default => [$items, []],
            };
            array_push($listed, ...$this->withChildren($groupListed));
        }

        $prepared[NavigationGroupEnum::Settings->value] = $this->withSettingsLink($prepared[NavigationGroupEnum::Settings->value] ?? [], $listed);

        foreach ($sidebar as $case) {
            $items = $prepared[$case->value] ?? [];
            if ($items === []) {
                continue;
            }

            $result[] = NavigationGroup::make($case->getLabel())
                ->icon($railIcons ? $case->icon() : null)
                ->items($items)
                ->collapsed($case->isCollapsedByDefault());
        }

        foreach ($this->ownGroups($own, $replaced) as $name => $items) {
            // PHP turns a name of digits, such as a year, into a number.
            $result[] = NavigationGroup::make((string) $name)
                ->icon($railIcons ? $ownIcons[$name] ?? Heroicon::OutlinedFolder : null)
                ->items($items)
                ->collapsed()
                ->extraSidebarAttributes([self::OWN_GROUP_ATTRIBUTE => true]);
        }

        return [$result, $listed];
    }

    /**
     * The name of the group the site, or a package from outside Capell, made for this item. A name that a
     * Capell package still uses from an earlier release makes no group.
     */
    private function ownGroupName(NavigationItem $item, NavigationGroup $group): ?string
    {
        if (CapellScreen::isCapellClass($item->getKey())) {
            return null;
        }

        $label = PlainLabel::from($group->getLabel());
        $name = $this->resolver->ownName($item->getGroup() ?? $label);

        // The panel may have registered the group under a short key, with the label to show.
        return $name === null ? null : $label ?? $name;
    }

    /**
     * These groups hold no Capell screens, so nothing here has to be kept in its place: the site's own sort
     * numbers count, as in any Filament panel, and names decide between equal ones.
     *
     * @param  array<string, non-empty-list<NavigationItem>>  $own
     * @param  array<string, true>  $replaced
     * @return array<string, list<NavigationItem>>
     */
    private function ownGroups(array $own, array $replaced): array
    {
        $groups = [];
        $positions = [];

        foreach ($own as $name => $items) {
            $prepared = $this->prepare($items, $replaced, keepSort: true);

            if ($prepared === []) {
                continue;
            }

            $groups[$name] = $prepared;
            $positions[$name] = min(array_map(static fn (NavigationItem $item): int => $item->getSort(), $items));
        }

        uksort($groups, static fn (string $first, string $second): int => [$positions[$first], mb_strtolower($first)] <=> [$positions[$second], mb_strtolower($second)]);

        return $groups;
    }

    /** Only a panel with Capell's Settings screen has somewhere to move links to, and a menu of the owner's own making stays as it is. */
    private function keepsMenuShort(): bool
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel === null
            || $panel->hasNavigationBuilder()
            || ! $panel->hasPlugin(CapellAdminPlugin::ID)
            || ! in_array(SettingsListPage::class, $panel->getPages(), true)) {
            return false;
        }

        return $panel->getPlugin(CapellAdminPlugin::ID) instanceof CapellAdminPlugin;
    }

    /** Whether Capell is one group in a menu that belongs to the application. */
    private function isGuestInAHostsPanel(): bool
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $plugin = $panel?->hasPlugin(CapellAdminPlugin::ID) === true ? $panel->getPlugin(CapellAdminPlugin::ID) : null;

        return $plugin instanceof CapellAdminPlugin && $plugin->isEmbedded();
    }

    /**
     * Filament nests a screen under its parent before this runs. One that belongs on the Settings
     * screen, such as a list under Articles, is taken out so it is listed there.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function withListedChildrenApart(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            $apart = [];
            $children = [];

            foreach (collect($item->getChildItems()) as $child) {
                if ($this->settingsScreens->namedSection($child) instanceof SettingsSectionEnum) {
                    $apart[] = $child;
                } else {
                    $children[] = $child;
                }
            }

            array_push($result, $apart === [] ? $item : (clone $item)->childItems($children), ...$apart);
        }

        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->getParentItem() !== null && $this->settingsScreens->namedSection($item) instanceof SettingsSectionEnum
                ? (clone $item)->parentItem(null)
                : $item,
            $result,
        );
    }

    /**
     * A listed screen no longer opens a branch of the sidebar, so the screens under it are listed beside it.
     *
     * @param  list<array{SettingsSectionEnum, NavigationItem}>  $listed
     * @return list<array{SettingsSectionEnum, NavigationItem}>
     */
    private function withChildren(array $listed): array
    {
        $result = [];

        foreach ($listed as [$section, $item]) {
            $result[] = [$section, $item];

            foreach (collect($item->getChildItems()) as $child) {
                $result[] = [$this->settingsScreens->namedSection($child) ?? $section, $child];
            }
        }

        return $result;
    }

    /**
     * Settings is the marked entry while one of the screens it lists is open. Someone who may not open
     * the Settings screen itself gets a Settings link to the same list, holding only their own screens.
     *
     * @param  list<NavigationItem>  $items
     * @param  list<array{SettingsSectionEnum, NavigationItem}>  $listed
     * @return list<NavigationItem>
     */
    private function withSettingsLink(array $items, array $listed): array
    {
        if ($listed === []) {
            return $items;
        }

        $settings = array_find($items, static fn (NavigationItem $item): bool => $item->getKey() === SettingsPage::class);
        $opened = $settings ?? SettingsListPage::getNavigationItems()[0];
        $screens = array_column($listed, 1);
        $link = (clone $opened)->isActiveWhen(static fn (): bool => $opened->isActive()
            || array_any($screens, static fn (NavigationItem $item): bool => $item->isActive()));

        return $settings instanceof NavigationItem
            ? array_map(static fn (NavigationItem $item): NavigationItem => $item === $settings ? $link : $item, $items)
            : [$link, ...$items];
    }

    /** Developer tools are for the people who fix the site: the super admin and anyone with "Show developer tools" on. */
    private function actorIsDeveloper(): bool
    {
        return DeveloperTools::shownTo(auth()->user());
    }

    /**
     * @param  list<NavigationItem>  $items
     * @param  array<string, true>  $replaced
     * @return list<NavigationItem>
     */
    private function prepare(array $items, array $replaced, bool $keepSort = false): array
    {
        $items = array_values(array_filter(
            $items,
            fn (NavigationItem $item): bool => ! isset($replaced[$item->getKey()]),
        ));

        usort($items, $this->compare(...));

        if ($keepSort) {
            // usort() keeps equal ones in the order they had.
            usort($items, static fn (NavigationItem $first, NavigationItem $second): int => $first->getSort() <=> $second->getSort());
        }

        return $this->nestParentItems($items);
    }

    /**
     * Keys of core items whose replacement is present in the navigation.
     *
     * @param  list<NavigationItem>  $items
     * @return array<string, true>
     */
    private function replacedKeys(array $items): array
    {
        $present = [];
        foreach ($items as $item) {
            $present[$item->getKey()] = true;
        }

        $replaced = [];
        foreach (CapellAdmin::getNavigationReplacements() as $replacedKey => $replacementKey) {
            if (isset($present[$replacementKey])) {
                $replaced[$replacedKey] = true;
            }
        }

        return $replaced;
    }

    private function compare(NavigationItem $first, NavigationItem $second): int
    {
        $firstPosition = $this->corePosition($first);
        $secondPosition = $this->corePosition($second);

        if ($firstPosition !== $secondPosition) {
            return $firstPosition <=> $secondPosition;
        }

        return strnatcasecmp(PlainLabel::from($first->getLabel()), PlainLabel::from($second->getLabel()));
    }

    private function corePosition(NavigationItem $item): int
    {
        $position = array_search($this->replacedCoreKey($item->getKey()), self::CORE_ORDER, true);

        return $position === false ? PHP_INT_MAX : $position;
    }

    /** A replacement item takes the slot of the core item it replaces. */
    private function replacedCoreKey(string $key): string
    {
        $replacedKey = array_search($key, CapellAdmin::getNavigationReplacements(), true);

        return is_string($replacedKey) ? $replacedKey : $key;
    }

    /**
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function nestParentItems(array $items): array
    {
        $parents = [];
        foreach ($items as $item) {
            if ($item->getParentItem() === null) {
                $parents[$item->getKey()] = clone $item;
            }
        }

        foreach ($items as $item) {
            $parentKey = $item->getParentItem();
            if ($parentKey === null) {
                continue;
            }

            $parent = $parents[$parentKey] ?? collect($parents)->first(fn (NavigationItem $candidate): bool => $candidate->getLabel() === $parentKey);
            if ($parent instanceof NavigationItem) {
                $parent->childItems([...collect($parent->getChildItems())->all(), clone $item]);
            } else {
                $parents[$item->getKey()] = clone $item;
            }
        }

        return array_values($parents);
    }
}
