<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Search;

use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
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
use Capell\Admin\Support\Filament\PlainLabel;
use Capell\Admin\Support\Navigation\MenuScreens;
use Capell\Admin\Support\Navigation\SettingsScreens;
use Capell\Admin\Support\PaletteAccess;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Lists every screen in the menu that the person may open, for the admin search box. A package's
 * screen is here because it is in the menu. Core's own screens are also found by the everyday words
 * in the `search_screens` language file.
 */
final class BuildScreenSearchEntriesAction
{
    use AsFake;
    use AsObject;

    /** @var array<class-string, array{string, string}> each Core screen, what it is for and the words that find it */
    public const array SCREEN_TEXT = [
        CapellDashboard::class => ['capell-admin::search_screens.dashboard.about', 'capell-admin::search_screens.dashboard.words'],
        PageResource::class => ['capell-admin::search_screens.pages.about', 'capell-admin::search_screens.pages.words'],
        MediaResource::class => ['capell-admin::search_screens.media.about', 'capell-admin::search_screens.media.words'],
        TranslationBoardPage::class => ['capell-admin::search_screens.translations.about', 'capell-admin::search_screens.translations.words'],
        RedirectResource::class => ['capell-admin::search_screens.redirects.about', 'capell-admin::search_screens.redirects.words'],
        LayoutResource::class => ['capell-admin::search_screens.layouts.about', 'capell-admin::search_screens.layouts.words'],
        ThemeResource::class => ['capell-admin::search_screens.themes.about', 'capell-admin::search_screens.themes.words'],
        BlockTemplateResource::class => ['capell-admin::search_screens.block_templates.about', 'capell-admin::search_screens.block_templates.words'],
        BlueprintResource::class => ['capell-admin::search_screens.blueprints.about', 'capell-admin::search_screens.blueprints.words'],
        AnalyticsDashboard::class => ['capell-admin::search_screens.analytics.about', 'capell-admin::search_screens.analytics.words'],
        SiteAdminMetricsPage::class => ['capell-admin::search_screens.site_metrics.about', 'capell-admin::search_screens.site_metrics.words'],
        DashboardToolsPage::class => ['capell-admin::search_screens.dashboard_tools.about', 'capell-admin::search_screens.dashboard_tools.words'],
        UserResource::class => ['capell-admin::search_screens.users.about', 'capell-admin::search_screens.users.words'],
        RoleResource::class => ['capell-admin::search_screens.roles.about', 'capell-admin::search_screens.roles.words'],
        ActivityResource::class => ['capell-admin::search_screens.activity.about', 'capell-admin::search_screens.activity.words'],
        SettingsPage::class => ['capell-admin::search_screens.settings.about', 'capell-admin::search_screens.settings.words'],
        SettingsListPage::class => ['capell-admin::settings_screens.list_subheading', 'capell-admin::search_screens.settings.words'],
        NotificationSettingsPage::class => ['capell-admin::search_screens.notification_settings.about', 'capell-admin::search_screens.notification_settings.words'],
        SiteResource::class => ['capell-admin::search_screens.sites.about', 'capell-admin::search_screens.sites.words'],
        LanguageResource::class => ['capell-admin::search_screens.languages.about', 'capell-admin::search_screens.languages.words'],
        SiteHealthPage::class => ['capell-admin::search_screens.site_health.about', 'capell-admin::search_screens.site_health.words'],
        ReportsPage::class => ['capell-admin::search_screens.reports.about', 'capell-admin::search_screens.reports.words'],
        SecurityPage::class => ['capell-admin::search_screens.security.about', 'capell-admin::search_screens.security.words'],
        UpgradePage::class => ['capell-admin::search_screens.upgrade.about', 'capell-admin::search_screens.upgrade.words'],
        ExtensionsPage::class => ['capell-admin::search_screens.extensions.about', 'capell-admin::search_screens.extensions.words'],
        InboundWebhookEventResource::class => ['capell-admin::search_screens.webhook_events.about', 'capell-admin::search_screens.webhook_events.words'],
    ];

    /** @return list<AdminSearchEntryData> */
    public function handle(): array
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null) {
            return [];
        }

        // Access is checked in the site the person is working in, as for the command palette.
        return resolve(PaletteAccess::class)->inSiteScope(
            function () use ($panel): array {
                $menu = resolve(MenuScreens::class);
                $entries = [];

                // The menu comes first, so a screen that stands in both keeps the name it has there.
                foreach ([...$menu->all($panel), ...$menu->ofExtensions($panel)] as $item) {
                    $entries[(string) $item->getUrl()] ??= $this->entry($item);
                }

                return array_values($entries);
            },
            [],
        );
    }

    /** One line saying what a screen is for: the package's own, or Core's for a Core screen. */
    public function about(string $screen): ?string
    {
        $about = $this->text($screen)[0] ?? null;

        return SettingsScreens::describedBy($screen)['about'] ?? ($about === null ? null : (string) __($about));
    }

    private function entry(NavigationItem $item): AdminSearchEntryData
    {
        $words = $this->text($item->getKey())[1] ?? null;
        $words = $words === null ? SettingsScreens::describedBy($item->getKey())['words'] ?? null : (string) __($words);

        return new AdminSearchEntryData(
            label: PlainLabel::from($item->getLabel()),
            url: (string) $item->getUrl(),
            keywords: $words === null ? [] : [$words],
            about: $this->about($item->getKey()),
        );
    }

    /**
     * The text for a Core screen, or for a package screen that takes its place.
     *
     * @return array{string, string}|null
     */
    private function text(string $screen): ?array
    {
        $replaced = array_search($screen, CapellAdmin::getNavigationReplacements(), true);
        $screen = is_string($replaced) ? $replaced : $screen;

        // A package may serve its own version of a Core screen under the same name, such as Layouts. One with a
        // name of its own, such as Articles, is a different screen even when it is built on Core's Pages.
        return self::SCREEN_TEXT[$screen] ?? array_find(
            self::SCREEN_TEXT,
            static fn (array $text, string $core): bool => is_subclass_of($screen, $core)
                && $screen::getNavigationLabel() === $core::getNavigationLabel(),
        );
    }
}
