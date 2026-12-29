<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\SettingsSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Filament\Pages\PeoplePage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Support\Embedded\CapellScreen;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use ReflectionClass;

/**
 * The one rule for which screens the Website and Settings groups of the sidebar show, and which are
 * reached from the Settings screen instead.
 *
 * Website holds what an editor uses in a normal week. Settings holds the screens below. Every
 * other screen of those two groups is listed on the Settings screen, under a plain heading. The
 * site's own screens are never moved: its developer chose their place.
 */
final readonly class SettingsScreens
{
    /** @var list<class-string> what the Settings group itself shows */
    public const array SETTINGS_GROUP = [
        SettingsPage::class,
        SiteResource::class,
        UserResource::class,
        PeoplePage::class,
        ExtensionsPage::class,
        SiteHealthPage::class,
    ];

    /** @var array<class-string, SettingsSectionEnum> Core screens listed on the Settings screen, by heading */
    private const array CORE_SECTIONS = [
        RedirectResource::class => SettingsSectionEnum::WebAddresses,
        TranslationBoardPage::class => SettingsSectionEnum::Languages,
        LanguageResource::class => SettingsSectionEnum::Languages,
        DashboardToolsPage::class => SettingsSectionEnum::RunningTheSite,
        NotificationSettingsPage::class => SettingsSectionEnum::People,
    ];

    public function __construct(private NavigationGroupResolver $resolver) {}

    /**
     * What a package says about its own screen in a static settingsScreen() method. It is a plain
     * method and not an interface, so the same package also runs on a Core without this rule.
     *
     * @return array{section: ?SettingsSectionEnum, about: ?string, words: ?string}|null
     */
    public static function describedBy(string $screen): ?array
    {
        if (! class_exists($screen) || ! method_exists($screen, 'settingsScreen')) {
            return null;
        }

        $described = $screen::settingsScreen();

        if (! is_array($described)) {
            return null;
        }

        $text = static fn (string $key): ?string => is_string($described[$key] ?? null) && $described[$key] !== '' ? $described[$key] : null;

        return [
            'section' => SettingsSectionEnum::tryFrom($text('section') ?? ''),
            'about' => $text('about'),
            'words' => $text('words'),
        ];
    }

    /** The heading of a screen that names its place on the Settings screen, whatever group it is in. */
    public function namedSection(NavigationItem $item): ?SettingsSectionEnum
    {
        $key = $item->getKey();
        $replaced = array_search($key, CapellAdmin::getNavigationReplacements(), true);
        $section = self::CORE_SECTIONS[is_string($replaced) ? $replaced : $key] ?? null;

        if ($section !== null || self::describedBy($key) === null) {
            return $section;
        }

        return self::describedBy($key)['section'] ?? $this->defaultSection($item);
    }

    /**
     * Splits one sidebar group's items, already in display order, into those it shows and those the
     * Settings screen lists.
     *
     * @param  list<NavigationItem>  $items
     * @return array{list<NavigationItem>, list<array{SettingsSectionEnum, NavigationItem}>}
     */
    public function split(NavigationGroupEnum $group, array $items): array
    {
        if (! in_array($group, [NavigationGroupEnum::Website, NavigationGroupEnum::Settings], true)) {
            return [$items, []];
        }

        $kept = $group === NavigationGroupEnum::Website ? $this->websiteKeys($items) : null;
        $shown = [];
        $listed = [];

        foreach ($items as $index => $item) {
            $stays = $this->isTheSitesOwn($item)
                || ($kept === null ? $this->isInSettingsGroup($item) : isset($kept[$index]));

            if ($stays) {
                $shown[] = $item;

                continue;
            }

            $listed[] = [$this->namedSection($item) ?? $this->defaultSection($item), $item];
        }

        return [$shown, $listed];
    }

    /**
     * A whole group's items for the Settings screen, each with its heading.
     *
     * @param  list<NavigationItem>  $items
     * @return list<array{SettingsSectionEnum, NavigationItem}>
     */
    public function listed(NavigationGroupEnum $group, array $items): array
    {
        $default = $group === NavigationGroupEnum::Design ? SettingsSectionEnum::Content : SettingsSectionEnum::RunningTheSite;

        return array_map(fn (NavigationItem $item): array => [$this->namedSection($item) ?? $default, $item], $items);
    }

    /**
     * The Website items that stay, up to the limit. Capell's own screens come first, so a package
     * from outside can never push Menus or Articles out.
     *
     * @param  list<NavigationItem>  $items
     * @return array<int, true>
     */
    private function websiteKeys(array $items): array
    {
        $capell = [];
        $outside = [];

        foreach ($items as $index => $item) {
            if ($this->isTheSitesOwn($item)) {
                continue;
            }

            if ($this->namedSection($item) instanceof SettingsSectionEnum) {
                continue;
            }

            CapellScreen::isCapellClass($item->getKey()) ? $capell[] = $index : $outside[] = $index;
        }

        return array_fill_keys(array_slice([...$capell, ...$outside], 0, NavigationLimits::maxWebsiteItems()), true);
    }

    private function isInSettingsGroup(NavigationItem $item): bool
    {
        $key = $item->getKey();

        // A package may serve its own version of a Core screen under the same name.
        return array_any(
            self::SETTINGS_GROUP,
            static fn (string $core): bool => $key === $core
                || (is_subclass_of($key, $core) && $key::getNavigationLabel() === $core::getNavigationLabel()),
        );
    }

    private function defaultSection(NavigationItem $item): SettingsSectionEnum
    {
        return SettingsSectionEnum::forNavigationGroup($this->resolver->resolve($item->getGroup()));
    }

    /** A link the site added itself, or a screen whose class lives in the site and not in a package. */
    private function isTheSitesOwn(NavigationItem $item): bool
    {
        $key = $item->getKey();

        if (! is_subclass_of($key, Page::class) && ! is_subclass_of($key, Resource::class)) {
            return ! CapellScreen::isCapellClass($key);
        }

        $file = new ReflectionClass($key)->getFileName();

        return is_string($file)
            && ! CapellScreen::isCapellClass($key)
            && str_starts_with($file, base_path() . DIRECTORY_SEPARATOR)
            && ! str_starts_with($file, base_path('vendor') . DIRECTORY_SEPARATOR);
    }
}
