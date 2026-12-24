<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Enums\NavigationGroupEnum;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use UnitEnum;

/**
 * Turns whatever a resource or page returns from getNavigationGroup() into a
 * NavigationGroupEnum case: the case itself, its value, its translation key or
 * its label. Anything else is a group the site named itself, which the sidebar
 * shows by that name ({@see self::ownName()}). Where only Capell's own groups
 * exist it is logged once and falls back to Settings, so the item stays reachable.
 */
final class NavigationGroupResolver
{
    /** @var array<string, true> */
    private array $reported = [];

    /**
     * Null means the item stays ungrouped at the top of the sidebar, which is
     * reserved for the dashboard. An unknown label falls back to Settings so
     * the item stays reachable.
     */
    public function resolve(string|UnitEnum|null $group): ?NavigationGroupEnum
    {
        if ($group instanceof NavigationGroupEnum) {
            return $group;
        }

        if ($group instanceof UnitEnum) {
            $group = $group->name;
        }

        if ($group === null || $group === '' || $this->isDashboardGroup($group)) {
            return null;
        }

        $case = $this->caseFor($group);
        if ($case instanceof NavigationGroupEnum) {
            return $case;
        }

        $this->reportUnknown($group);

        return NavigationGroupEnum::Settings;
    }

    /**
     * The name of a group that is not one of Capell's, as people read it. Null for Capell's own groups,
     * for no group, and for a name nobody can read: a blank one, or a translation key without its text.
     */
    public function ownName(string|UnitEnum|null $group): ?string
    {
        if ($group instanceof NavigationGroupEnum) {
            return null;
        }

        $known = $group instanceof UnitEnum ? $group->name : $group;

        if ($known === null || $this->isDashboardGroup($known) || $this->caseFor($known) instanceof NavigationGroupEnum) {
            return null;
        }

        $label = $group instanceof HasLabel ? $group->getLabel() : null;
        $name = trim($label instanceof Htmlable ? strip_tags($label->toHtml()) : $label ?? $known);

        return $name === '' || str_contains($name, '::') ? null : $name;
    }

    private function caseFor(string $group): ?NavigationGroupEnum
    {
        return NavigationGroupEnum::tryFrom($group) ?? $this->caseForLabel($group);
    }

    private function caseForLabel(string $group): ?NavigationGroupEnum
    {
        foreach (NavigationGroupEnum::cases() as $case) {
            if ($case->translationKey() === $group || $case->getLabel() === $group) {
                return $case;
            }
        }

        return null;
    }

    private function isDashboardGroup(string $group): bool
    {
        return in_array($group, ['capell-admin::navigation.group_dashboard', __('capell-admin::navigation.group_dashboard')], true);
    }

    private function reportUnknown(string $group): void
    {
        if (isset($this->reported[$group])) {
            return;
        }

        $this->reported[$group] = true;
        Log::debug('Navigation group is not a NavigationGroupEnum case; showing the item under Settings.', ['group' => $group]);
    }
}
