<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Metrics\ReadSiteAdminMetricSeriesAction;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Support\Navigation\FoundWhileOutOfMenu;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class SiteAdminMetricsPage extends Page implements FoundWhileOutOfMenu
{
    use HasCapellPageShield;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChartBarSquare;

    protected static ?string $slug = 'site-admin-metrics';

    // Declared here, not inherited, so registering a plain extension page (which silences Filament's
    // shared flag to hide itself) cannot take this page out of the sidebar.
    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = 20;

    protected string $view = 'capell-admin::filament.pages.site-admin-metrics';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.site_admin_metrics');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Reports;
    }

    #[Override]
    public static function belongsInMenu(): bool
    {
        return parent::shouldRegisterNavigation();
    }

    /** Out of the menu while nothing registers a metric; the page still opens by its address. */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return self::belongsInMenu()
            && ReadSiteAdminMetricSeriesAction::make()->hasRegisteredDefinitions();
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-admin::metrics.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-admin::metrics.description');
    }

    public function hasMetrics(): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable
            && ReadSiteAdminMetricSeriesAction::make()->hasDefinitions($actor);
    }
}
