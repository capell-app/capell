<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Diagnostics\BuildSiteHealthReportAction;
use Capell\Admin\Actions\SlowPages\DescribeSlowPageAction;
use Capell\Admin\Contracts\Diagnostics\SiteHealthWidget;
use Capell\Admin\Contracts\Diagnostics\SiteHealthWidgetWithParameters;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Data\Diagnostics\SiteHealthReportData;
use Capell\Admin\Data\Diagnostics\SlowPageRowData;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Data\Reports\ReportMetricData;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ReportHomeEnum;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Actions\SlowPages\MendSlowPageAction;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Security\SecurityFindingStatus;
use Capell\Core\Models\SecurityWeaknessFinding;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Override;

final class SiteHealthPage extends Page
{
    use HasCapellPageShield;

    private const int SLOW_PAGES_SHOWN = 20;

    public int|string|null $selectedSiteId = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Heart;

    protected static ?string $slug = 'site-health';

    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = 10;

    protected string $view = 'capell-admin::filament.pages.site-health';

    /** @var array<int, string>|null */
    private ?array $siteOptionsCache = null;

    private ?SiteHealthReportData $reportCache = null;

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.site_health');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    public function mount(): void
    {
        $this->selectedSiteId = $this->normalisedSelectedSiteId();
    }

    public function updatedSelectedSiteId(): void
    {
        $this->reportCache = null;
        $this->selectedSiteId = $this->normalisedSelectedSiteId();
    }

    #[Override]
    public function getTitle(): string
    {
        return __('capell-admin::generic.site_health');
    }

    #[Override]
    public function getSubheading(): string
    {
        return __('capell-admin::generic.site_health_info');
    }

    public function getReport(): SiteHealthReportData
    {
        return $this->reportCache ??= BuildSiteHealthReportAction::run($this->normalisedSelectedSiteId());
    }

    /**
     * The checks somebody has to act on, as report findings; the shared report puts failures first.
     *
     * @return list<ReportFindingData>
     */
    public function findings(): array
    {
        $findings = [];

        foreach ($this->getReport()->sections() as $section) {
            foreach ($section->checks as $check) {
                if (! $check->fails() && ! $check->needsAttention()) {
                    continue;
                }

                $findings[] = new ReportFindingData(
                    severity: $check->fails() ? ReportFindingSeverity::Critical : ReportFindingSeverity::Warning,
                    title: $check->label,
                    description: $check->detail,
                    recordLabel: $section->label,
                    actionLabel: $check->fixUrl !== null ? $check->fixLabel ?? (string) __('capell-admin::list_kit.fix_it') : null,
                    url: $check->fixUrl,
                    remediation: $check->remediation,
                    evidence: $check->path !== null ? ['path' => $check->path] : [],
                );
            }
        }

        return $findings;
    }

    /**
     * Open security findings for people allowed to open the Security page; null for everyone else.
     * With no findings the screen shows only a quiet link, so scans, approvals and history stay reachable.
     *
     * @return array{count: int, url: string}|null
     */
    public function securityAttention(): ?array
    {
        if (! CapellAbility::allowsFor(Filament::auth()->user(), 'View:SecurityPage')) {
            return null;
        }

        $count = SecurityWeaknessFinding::query()
            ->where('status', SecurityFindingStatus::Open->value)
            ->count();

        return ['count' => $count, 'url' => SecurityPage::getUrl()];
    }

    /**
     * The site reports the person may open, listed on this screen now that reports have no sidebar item.
     *
     * @return list<ReportDefinitionData>
     */
    public function reports(): array
    {
        return CapellAdmin::getReportsForHome(ReportHomeEnum::Health);
    }

    /**
     * The slow pages of the chosen site and the screens of the admin, worst first.
     *
     * @return list<SlowPageRowData>
     */
    public function slowPages(): array
    {
        return array_map(
            DescribeSlowPageAction::run(...),
            resolve(ListSlowPagesAction::class)->forSite($this->normalisedSelectedSiteId(), self::SLOW_PAGES_SHOWN),
        );
    }

    public function slowPageCount(): int
    {
        return resolve(ListSlowPagesAction::class)->countForSite($this->normalisedSelectedSiteId());
    }

    public function showsSlowPageDetails(): bool
    {
        return DeveloperTools::shownTo(Filament::auth()->user());
    }

    /** What belongs to no single site is settled by an administrator of every site. */
    public function maySettleSharedSlowPages(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && resolve(UserAccess::class)->isGlobalAdministrator($user);
    }

    public function mendSlowPage(string $key, string $title): void
    {
        if (resolve(MendSlowPageAction::class)->handle($key, $this->normalisedSelectedSiteId(), $this->maySettleSharedSlowPages())) {
            Notification::make()->success()->title(__('capell-admin::slow_pages.marked_fixed', ['page' => Str::limit($title, 100)]))->send();
        }

        $this->reportCache = null;
    }

    /**
     * Everything that asks nothing of the owner: passing checks and notes, under the section they belong to.
     *
     * @return list<DiagnosticSectionData>
     */
    public function quietSections(): array
    {
        $sections = array_map(static fn (DiagnosticSectionData $section): DiagnosticSectionData => new DiagnosticSectionData(
            $section->label,
            array_values(array_filter($section->checks, static fn (DiagnosticCheckData $check): bool => $check->passes() || $check->isNote())),
        ), $this->getReport()->sections());

        return array_values(array_filter($sections, static fn (DiagnosticSectionData $section): bool => $section->checks !== []));
    }

    public function quietCount(): int
    {
        $counts = $this->getReport()->counts();

        return $counts['passing'] + $counts['notes'];
    }

    /**
     * Counts of what fails, what needs attention and what passes. Notes are counted on the closed part instead.
     *
     * @return list<ReportMetricData>
     */
    public function summary(): array
    {
        $counts = $this->getReport()->counts();

        return [
            new ReportMetricData((string) __('capell-admin::list_kit.health.failing'), $counts['failing']),
            new ReportMetricData((string) __('capell-admin::list_kit.health.warnings'), $counts['warnings']),
            new ReportMetricData((string) __('capell-admin::list_kit.health.passing'), $counts['passing']),
        ];
    }

    /**
     * @return array<int, string>
     */
    public function siteOptions(): array
    {
        if ($this->siteOptionsCache !== null) {
            return $this->siteOptionsCache;
        }

        /** @var Builder<Site> $query */
        $query = SiteAccess::current()->query(Site::class);

        $this->siteOptionsCache = $query
            ->with('siteDomains')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Site $site): array => [(int) $site->getKey() => $this->siteOptionLabel($site)])
            ->all();

        return $this->siteOptionsCache;
    }

    /**
     * @return list<SiteHealthWidget>
     */
    public function siteHealthWidgets(): array
    {
        return array_values(collect(app()->tagged(SiteHealthWidget::TAG))
            ->filter(fn (mixed $widget): bool => $widget instanceof SiteHealthWidget)
            ->values()
            ->all());
    }

    public function normalisedSelectedSiteId(): ?int
    {
        $siteOptions = $this->siteOptions();
        $selectedSiteId = is_numeric($this->selectedSiteId) ? (int) $this->selectedSiteId : null;

        if ($selectedSiteId !== null && array_key_exists($selectedSiteId, $siteOptions)) {
            return $selectedSiteId;
        }

        $firstSiteId = array_key_first($siteOptions);

        return is_int($firstSiteId) ? $firstSiteId : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function siteHealthWidgetParameters(SiteHealthWidget $widget): array
    {
        return $widget instanceof SiteHealthWidgetWithParameters
            ? $widget->parameters($this->normalisedSelectedSiteId())
            : [];
    }

    private function siteOptionLabel(Site $site): string
    {
        $domain = $site->siteDomains->firstWhere('default', true) ?? $site->siteDomains->first();

        if ($domain === null || $domain->domain === null || $domain->domain === '') {
            return $site->name;
        }

        $path = is_string($domain->path) && $domain->path !== '' && $domain->path !== '/'
            ? $domain->path
            : '';

        return sprintf('%s (%s://%s%s)', $site->name, $domain->scheme ?? 'https', $domain->domain, $path);
    }
}
