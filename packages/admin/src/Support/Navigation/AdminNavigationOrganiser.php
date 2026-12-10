<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Pages\UpgradePage;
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
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Core\Contracts\Permissions\UserAccess;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Database\Eloquent\Model;

/**
 * Builds the sidebar from the fixed NavigationGroupEnum set: the dashboard
 * first and ungrouped, then each group in enum order. Core items keep a fixed
 * order (Pages and Media lead Website) and package items follow
 * alphabetically, so package sort numbers can no longer reshuffle a group.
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
        UserResource::class,
        RoleResource::class,
        ActivityResource::class,
        SettingsPage::class,
        SiteResource::class,
        LanguageResource::class,
        SiteHealthPage::class,
        ReportsPage::class,
        SecurityPage::class,
        ExtensionsPage::class,
        UpgradePage::class,
    ];

    public function __construct(
        private readonly NavigationGroupResolver $resolver,
    ) {}

    /**
     * @param  array<NavigationGroup>  $groups
     * @return list<NavigationGroup>
     */
    public function organise(array $groups): array
    {
        $ungrouped = [];
        $grouped = [];
        $entries = [];
        $parentCases = [];
        $hidden = [];
        $showDeveloperTools = $this->actorIsDeveloper();

        foreach ($groups as $group) {
            foreach (collect($group->getItems()) as $item) {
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

            if (! $case instanceof NavigationGroupEnum) {
                $ungrouped[] = $item;

                continue;
            }

            $grouped[$case->value][] = $item;
        }

        $replaced = $this->replacedKeys([...$ungrouped, ...array_merge([], ...array_values($grouped))]);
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

        foreach ($sidebar as $case) {
            $items = $this->prepare($grouped[$case->value] ?? [], $replaced);
            if ($items === []) {
                continue;
            }

            $result[] = NavigationGroup::make($case->getLabel())
                ->icon($railIcons ? $case->icon() : null)
                ->items($items)
                ->collapsed($case->isCollapsedByDefault());
        }

        return $result;
    }

    /** Developer tools are for the people who fix the site; nobody else needs them in the sidebar. */
    private function actorIsDeveloper(): bool
    {
        $actor = auth()->user();
        $role = config('capell.roles.developer', 'developer');

        if (! $actor instanceof Model) {
            return false;
        }

        $access = resolve(UserAccess::class);
        // A fresh install has no developer role yet, so the super admin must see the tools too.
        if ($access->isGlobalAdministrator($actor)) {
            return true;
        }

        return is_string($role) && $role !== '' && $access->holdsAnyRole($actor, $role);
    }

    /**
     * @param  list<NavigationItem>  $items
     * @param  array<string, true>  $replaced
     * @return list<NavigationItem>
     */
    private function prepare(array $items, array $replaced): array
    {
        $items = array_values(array_filter(
            $items,
            fn (NavigationItem $item): bool => ! isset($replaced[$item->getKey()]),
        ));

        usort($items, $this->compare(...));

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
