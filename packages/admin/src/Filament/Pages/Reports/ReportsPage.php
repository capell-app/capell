<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages\Reports;

use BackedEnum;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Facades\CapellAdmin;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Override;

/**
 * Every report the signed-in person may open, respecting the per-role report settings, with a link
 * to the report's own page. It is not in the sidebar: site reports are listed on Site health, page
 * reports on the Pages list and traffic under Grow. The address keeps working for saved links.
 */
final class ReportsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChartBar;

    protected static ?string $slug = 'reports';

    // Declared here, not inherited, so registering a plain extension page (which changes Filament's
    // shared flag) cannot put this page back in the sidebar.
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 20;

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.group_reports');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public static function canAccess(): bool
    {
        return self::listedReports() !== [];
    }

    /**
     * The reports the signed-in person may open, in navigation order.
     *
     * @return list<ReportDefinitionData>
     */
    public static function listedReports(): array
    {
        $reports = array_filter(
            CapellAdmin::getReports(),
            static fn (ReportDefinitionData $report): bool => is_subclass_of($report->pageClass, AbstractReportPage::class)
                && $report->pageClass::isListedForCurrentUser(),
        );

        usort($reports, static fn (ReportDefinitionData $a, ReportDefinitionData $b): int => [$a->navigationSort, $a->resolvedLabel()] <=> [$b->navigationSort, $b->resolvedLabel()]);

        return $reports;
    }

    #[Override]
    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components(array_map(
            static fn (ReportDefinitionData $report): Section => Section::make($report->resolvedLabel())
                ->description($report->resolvedDescription())
                ->headerActions([
                    Action::make('open_' . str_replace('.', '_', $report->key))
                        ->label(__('capell-admin::generic.open_report'))
                        ->url(self::reportUrl($report)),
                ]),
            self::listedReports(),
        ) ?: [Text::make(__('capell-admin::generic.no_reports'))]);
    }

    private static function reportUrl(ReportDefinitionData $report): ?string
    {
        $page = $report->pageClass;

        return is_subclass_of($page, AbstractReportPage::class) ? $page::getUrl() : null;
    }
}
