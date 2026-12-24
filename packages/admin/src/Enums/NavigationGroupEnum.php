<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use Override;

/**
 * The fixed set of groups Core and Capell's packages choose from; neither can
 * add a group of its own. The sidebar shows only four of them (Website, Design,
 * Grow and Settings): {@see self::sidebarGroup()} folds the rest into those,
 * so a package keeps choosing the area that describes it. A site may name
 * groups of its own, which follow these.
 */
enum NavigationGroupEnum: string implements HasLabel
{
    case Website = 'website';
    case Design = 'design';
    case Marketing = 'marketing';
    case Business = 'business';
    case Reports = 'reports';
    case Users = 'users';
    case Settings = 'settings';
    case Developer = 'developer';

    /**
     * The four sidebar groups, in display order.
     *
     * @return list<self>
     */
    public static function sidebar(): array
    {
        return [self::Website, self::Design, self::Marketing, self::Settings];
    }

    #[Override]
    public function getLabel(): string
    {
        // Literal keys keep every group label visible to the translation drift check.
        return (string) match ($this) {
            self::Website => __('capell-admin::navigation.group_website'),
            self::Design => __('capell-admin::navigation.group_design'),
            self::Marketing => __('capell-admin::navigation.group_marketing'),
            self::Business => __('capell-admin::navigation.group_business'),
            self::Reports => __('capell-admin::navigation.group_reports'),
            self::Users => __('capell-admin::navigation.group_users'),
            self::Settings => __('capell-admin::navigation.group_settings'),
            self::Developer => __('capell-admin::navigation.group_developer'),
        };
    }

    /**
     * Shown only when the sidebar collapses to an icon rail: each group then
     * shows one icon that opens its items, instead of every item's icon or dot.
     */
    public function icon(): Heroicon
    {
        return match ($this) {
            self::Website => Heroicon::OutlinedGlobeAlt,
            self::Design => Heroicon::OutlinedPaintBrush,
            self::Marketing => Heroicon::OutlinedMegaphone,
            self::Business => Heroicon::OutlinedBriefcase,
            self::Reports => Heroicon::OutlinedChartBar,
            self::Users => Heroicon::OutlinedUsers,
            self::Settings => Heroicon::OutlinedCog6Tooth,
            self::Developer => Heroicon::OutlinedCommandLine,
        };
    }

    /**
     * Where an item chosen for this case appears in the sidebar: Marketing and
     * Business share Grow (the Marketing case), reports sit with Grow, and
     * users sit under Settings. Developer tools keep their own Developer
     * group, shown only to developers and the super admin.
     */
    public function sidebarGroup(): self
    {
        return match ($this) {
            self::Website => self::Website,
            self::Design => self::Design,
            self::Marketing, self::Business, self::Reports => self::Marketing,
            self::Users, self::Settings => self::Settings,
            self::Developer => self::Developer,
        };
    }

    /** Developer tools show only to someone with "Show developer tools" switched on, and to the super admin. */
    public function isDeveloperOnly(): bool
    {
        return $this === self::Developer;
    }

    public function translationKey(): string
    {
        return 'capell-admin::navigation.group_' . $this->value;
    }

    public function isCollapsedByDefault(): bool
    {
        return $this !== self::Website;
    }
}
