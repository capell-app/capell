<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Dashboard\BuildPersonalDraftsAction;
use Capell\Admin\Actions\Dashboard\BuildRecentlyUpdatedAction;
use Capell\Admin\Actions\Dashboard\BuildWorkFirstPublishingAction;
use Capell\Admin\Actions\Dashboard\RestoreFirstRunChecklistAction;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardAudienceWidget;
use Capell\Admin\Contracts\Dashboard\DashboardWorkDataProvider;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\Dashboard\DashboardAnalyticsSnapshotData;
use Capell\Admin\Data\Dashboard\DashboardFilterStateData;
use Capell\Admin\Data\Dashboard\DashboardScopePreferenceData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum;
use Capell\Admin\Enums\DashboardDateRangeEnum;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\Page\NewPageAction;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsInsightsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsRecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsTrendFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellAccountFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellInfoFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\HowItWentFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\ListPagesFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\NeedsAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ApprovalsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\AttentionWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PopularPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PublishingHealthWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RecentlyUpdatedWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RisingPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\TeamActivityWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\UrgentSummaryWidget;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Dashboard\AdminDashboardDataRequestCache;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Support\Navigation\ExtensionPageMenu;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\SettleStrandedGuidedSetupAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Override;

class CapellDashboard extends Dashboard
{
    use HasFiltersForm {
        updatedFilters as filtersFormUpdatedFilters;
        mountHasFilters as filtersFormMountHasFilters;
    }

    /** Query flag the Help menu uses to bring back a hidden getting-started list. */
    public const string SHOW_FIRST_RUN_CHECKLIST_QUERY = 'getting-started';

    /** The four lists the work-first dashboard opens with, in their default order. */
    private const array WORK_LISTS = [
        PersonalDraftsWidget::class,
        DashboardApprovalsTable::class,
        DashboardScheduledPublishingTable::class,
        DashboardRecentChangesTable::class,
    ];

    /**
     * Widgets the earlier Edit dashboard never offered, so layouts saved with it never list them.
     * A saved layout keeps them unless the person hid them; every save now hides the ones left out.
     */
    private const array EARLIER_UNLISTED_WIDGETS = [
        DashboardAlertsFilamentWidget::class,
        DashboardKpisFilamentWidget::class,
        UrgentSummaryWidget::class,
    ];

    /** Cards with a place of their own that come and go by themselves, so no personal layout holds them. */
    private const array PLACED_BY_THE_DASHBOARD = [
        FirstRunChecklistFilamentWidget::class,
        HowItWentFilamentWidget::class,
    ];

    /** The groups the Edit dashboard slide-over lists widgets under, in order. */
    private const array WIDGET_GROUPS = ['work', 'content', 'performance', 'system', 'extensions'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = -100;

    /** @var list<string>|null */
    private ?array $layoutWidgetKeysCache = null;

    /** @var list<class-string<Widget>>|null */
    private ?array $defaultWorkFirstWidgetsCache = null;

    /** @var list<class-string<Widget>>|null */
    private ?array $leadingSetupWidgetsCache = null;

    /** @var array<string, string>|null */
    private ?array $dashboardWidgetLabelsCache = null;

    /**
     * Restoring a hidden checklist comes first and ends in one redirect to the plain
     * dashboard address. A site nobody has set up yet then opens guided setup instead
     * of an empty dashboard, for people who may edit it; only one redirect is ever sent.
     */
    public function mount(): void
    {
        $actor = auth()->user();
        if (request()->query(self::SHOW_FIRST_RUN_CHECKLIST_QUERY) !== null && $actor instanceof Model) {
            RestoreFirstRunChecklistAction::run($actor);
            resolve(AdminDashboardDataRequestCache::class)->forgetFirstRunState($actor);

            // Drop the flag so a reload or a shared link does not restore the list again.
            $this->redirect(self::getUrl());

            return;
        }

        if (config('capell-admin.dashboard.guided_setup.redirect', true) && GuidedSetup::isOwed()) {
            $this->redirect(GuidedSetup::getUrl());

            return;
        }

        // Setup created pages before it kept what it built, so its Publish cannot run: settle it once and say so.
        $stranded = $actor instanceof Authenticatable ? ResolveGuidedSetupStateAction::make()->strandedSetup($actor) : null;

        if ($stranded instanceof Site && SiteResource::canEdit($stranded) && SettleStrandedGuidedSetupAction::run($stranded)) {
            Notification::make('guided-setup-stranded')
                ->warning()
                ->title((string) __('capell-admin::setup.stranded'))
                ->body((string) __('capell-admin::setup.stranded_body'))
                ->persistent()
                ->send();
        }

        // Pages setup created wait to be published: say so and offer it, without keeping anyone off the dashboard.
        if (GuidedSetup::mayPublishAwaitingSite()) {
            GuidedSetup::awaitingPublicationNotice()->send();
        }
    }

    public function filtersForm(Schema $schema): Schema
    {
        if ($this->isHomeDashboard()) {
            $schema->columns(['default' => 1, 'md' => 3, 'xl' => 4]);
        }

        return $schema->components([
            // On the work-first dashboard the site comes from the header site switcher, as on every other screen.
            ...($this->isHomeDashboard() ? [] : [SiteSelect::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->default(null)
                ->placeholder(__('capell-admin::dashboard.filter_all_sites'))
                ->selectablePlaceholder()]),
            Select::make('language')
                ->label(__('capell-admin::form.language'))
                ->options(fn (): array => $this->isHomeDashboard() ? $this->workFirstLanguages() : Language::query()
                    ->enabled()
                    ->orderByDesc('default')
                    ->orderBy('name')
                    ->pluck('name', 'code')
                    ->all())
                ->visible(fn (): bool => ! $this->isHomeDashboard() || count($this->workFirstLanguages()) > 1)
                ->default(null)
                ->placeholder(__('capell-admin::dashboard.filter_all_languages'))
                ->selectablePlaceholder(),
            // The work-first period sits beside the panels it changes (periodFilterForm).
            ...($this->isHomeDashboard() ? [] : [$this->periodSelect()]),
        ]);
    }

    /**
     * The work-first period control, rendered directly above the first visit
     * panel instead of in the top bar, so it reads as part of those figures.
     */
    public function periodFilterForm(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->live()
            ->statePath('filters')
            ->components([$this->periodSelect()]);
    }

    public function mountHasFilters(): void
    {
        $actor = auth()->user();
        if ($this->isHomeDashboard() && $this->filters === null && $actor instanceof Model) {
            $scope = resolve(AdminWorkspacePreferenceStore::class)->dashboardScope($actor);
            if ($scope !== null) {
                $this->filters = ['language' => $scope->language, 'date_range' => DashboardDateRangeEnum::Last30Days->value];
            }
        }

        $this->filtersFormMountHasFilters();
        $this->followHeaderSite();

        // The top bar no longer holds the period, so its own form supplies the default.
        if ($this->isHomeDashboard()) {
            $filters = is_array($this->filters) ? $this->filters : [];
            $filters['date_range'] ??= $this->defaultDashboardPeriod();
            $this->filters = $filters;
            $this->getSchema('periodFilterForm')?->fill($this->filters ?? []);
        }
    }

    public function updatedFilters(): void
    {
        $this->layoutWidgetKeysCache = null;
        $this->defaultWorkFirstWidgetsCache = null;
        $this->cacheSchema('content', null);
        $actor = auth()->user();
        if ($this->isHomeDashboard() && $actor instanceof Model && is_array($this->filters)) {
            $language = $this->filters['language'] ?? null;
            if (is_string($language) && ! array_key_exists($language, $this->workFirstLanguages())) {
                $this->filters['language'] = null;
            }

            $this->followHeaderSite();
            $state = DashboardFilterStateData::fromFilters($this->filters ?? []);
            resolve(AdminWorkspacePreferenceStore::class)->saveDashboardScope($actor, new DashboardScopePreferenceData($this->workFirstSiteFilter(), $state->language));
        }

        $this->followHeaderSite();
        $this->filtersFormUpdatedFilters();
        $filters = is_array($this->filters) ? $this->filters : [];
        $state = DashboardFilterStateData::fromFilters($filters);

        $this->dispatch(
            'dashboardFilterChanged',
            period: $state->period->value,
            siteId: $this->isHomeDashboard() ? $this->workFirstSiteFilter() : $state->siteId,
            language: $state->language,
            refresh: $state->refresh,
        );
    }

    /**
     * @return array<string, int>
     */
    #[Override]
    public function getColumns(): array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    #[Override]
    public function getFiltersFormContentComponent(): Component
    {
        return parent::getFiltersFormContentComponent()
            ->columnSpanFull();
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $widgets = $this->getWidgets();
        if ($this->dashboardEnum() === DashboardEnum::NotInstalled) {
            return $schema->components([
                Grid::make($this->getColumns())->schema($this->getWidgetsSchemaComponents($widgets))->columnSpanFull(),
            ]);
        }

        return $this->workFirstContent($schema, $widgets);
    }

    /**
     * @param  array<string | WidgetConfiguration>  $widgets
     * @param  array<string, mixed>  $data
     * @return array<Component | Action | ActionGroup>
     */
    #[Override]
    public function getWidgetsSchemaComponents(array $widgets, array $data = []): array
    {
        return collect($widgets)
            ->values()
            ->filter(function (string|WidgetConfiguration $widget): bool {
                /** @var class-string<Widget>|WidgetConfiguration $widget */
                $widgetClass = $this->normalizeWidgetClass($widget);

                return $this->workFirstClassEnabled($widgetClass) && $widgetClass::canView();
            })
            ->map(function (string|WidgetConfiguration $widget, int $widgetKey) use ($data): Livewire {
                /** @var class-string<Widget>|WidgetConfiguration $widget */
                $widgetClass = $this->normalizeWidgetClass($widget);

                return Livewire::make(
                    $widgetClass,
                    fn (): array => [
                        ...$this->getWidgetData(),
                        ...$data,
                        ...(($widget instanceof WidgetConfiguration) ? [
                            ...$widget->widget::getDefaultProperties(),
                            ...$widget->getProperties(),
                        ] : $widget::getDefaultProperties()),
                        ...$this->widgetLoadingProperties($widget),
                        ...(property_exists($widgetClass, 'pageFilters') ? ['pageFilters' => $this->filters] : []),
                        ...($this->isHomeDashboard() && property_exists($widgetClass, 'dashboardSize') ? ['dashboardSize' => $this->dashboardWidgetOptions()['sizes'][$widgetClass] ?? 'standard'] : []),
                        ...($this->isHomeDashboard() && property_exists($widgetClass, 'attentionVisible') ? ['attentionVisible' => $this->isWorkFirstAttentionVisible()] : []),
                        ...($this->isHomeDashboard() && property_exists($widgetClass, 'workFirstLayout') ? ['workFirstLayout' => true] : []),
                    ],
                )->key(sprintf('%s-%d%s', $widgetClass, $widgetKey, property_exists($widgetClass, 'pageFilters') ? '-' . hash('xxh128', json_encode($this->filters, JSON_THROW_ON_ERROR)) : ''))->liberatedFromContainerGrid();
            })
            ->all();
    }

    /**
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    #[Override]
    public function getWidgets(): array
    {
        if (! CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled()
            || ! resolve(RuntimeSchemaState::class)->hasTable((new Site)->getTable())
            || ! Site::query()->exists()) {
            return CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::NotInstalled);
        }

        // The account and framework cards repeat the user menu and add nothing for editors.
        return array_values(array_filter($this->configuredDashboardFilamentWidgets(array_values(array_unique([
            ...($this->isHomeDashboard() ? [...$this->defaultWorkFirstWidgets(), UrgentSummaryWidget::class, PersonalDraftsWidget::class, ApprovalsWidget::class, AttentionWidget::class, PageViewsWidget::class, PopularPagesWidget::class, RisingPagesWidget::class, TeamActivityWidget::class, PublishingHealthWidget::class, ContentStatusWidget::class, RecentlyUpdatedWidget::class] : []),
            ...CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main),
            ...($this->isHomeDashboard() ? [] : CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::MarketingStudio)),
        ], SORT_REGULAR))), fn (string|WidgetConfiguration $widget): bool => ! $this->isWelcomeWidget($widget)));
    }

    protected function isFirstRun(): bool
    {
        return $this->dashboardEnum() === DashboardEnum::Main && FirstRunChecklistFilamentWidget::replacesDashboard();
    }

    /**
     * Visit panels appear only once the analytics source has recorded something,
     * so a new site shows one plain sentence instead of empty charts.
     */
    protected function analyticsReportsData(): bool
    {
        return $this->analyticsSnapshot()?->hasRecordedVisits() ?? false;
    }

    /**
     * The one sentence shown in place of hidden visit panels: why there is
     * nothing to show for the selected period, without implying zero visits
     * when the source could not report.
     */
    protected function analyticsNotice(): ?string
    {
        return match ($this->analyticsSnapshot()?->availability) {
            DashboardAnalyticsAvailabilityEnum::Available => (string) __('capell-admin::dashboard.analytics_no_visits_yet'),
            DashboardAnalyticsAvailabilityEnum::Unavailable => (string) __('capell-admin::dashboard.analytics_unavailable_description'),
            DashboardAnalyticsAvailabilityEnum::NotConfigured => (string) __('capell-admin::dashboard.analytics_not_configured_description'),
            null => null,
        };
    }

    /** The snapshot for the period, site and language the dashboard filters select. */
    protected function analyticsSnapshot(): ?DashboardAnalyticsSnapshotData
    {
        $actor = auth()->user();
        if (! $actor instanceof Authenticatable) {
            return null;
        }

        $filters = DashboardFilterStateData::fromFilters(is_array($this->filters) ? $this->filters : []);

        return resolve(AdminDashboardDataRequestCache::class)
            ->analyticsSnapshot($actor, $filters->period->value, $filters->siteId, $filters->language);
    }

    /** @param class-string<Widget>|WidgetConfiguration $widget */
    protected function isWorkFirstAnalyticsWidget(string|WidgetConfiguration $widget): bool
    {
        return in_array($this->normalizeWidgetClass($widget), [
            PageViewsWidget::class,
            PopularPagesWidget::class,
            RisingPagesWidget::class,
        ], true);
    }

    /** @param class-string<Widget>|WidgetConfiguration $widget */
    protected function isWelcomeWidget(string|WidgetConfiguration $widget): bool
    {
        $class = $this->normalizeWidgetClass($widget);

        return is_a($class, AccountWidget::class, true) || is_a($class, FilamentInfoWidget::class, true);
    }

    protected function periodFilterLabel(): string
    {
        return (string) ($this->isHomeDashboard() ? __('capell-admin::dashboard.work_first_analytics_period') : __('capell-admin::dashboard.performance_period'));
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    #[Override]
    protected function getHeaderActions(): array
    {
        $overflow = $this->overflowActions();

        return array_values(array_filter([
            $this->upgradeAction(),
            $this->isHomeDashboard() && $this->dashboardEnum() === DashboardEnum::Main ? $this->newPageAction() : null,
            $overflow === [] ? null : ActionGroup::make($overflow)
                ->label(__('capell-admin::list_kit.more_actions'))
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->color('gray')
                ->button(),
        ]));
    }

    /**
     * Widgets a dashboard page built on this one puts on everyone's dashboard there, ahead of the role's own.
     * The welcome tour uses it for its onboarding checklist. A layout the person saved keeps them unless they hid them.
     *
     * @return list<class-string<Widget>>
     */
    protected function pageDefaultWidgets(): array
    {
        return [];
    }

    /**
     * Edit dashboard, the reports and what packages add (the welcome tour, through the DashboardMoreActions zone) sit
     * in one More actions menu, so the header holds only what needs someone now (review upgrades). Each entry is a
     * divided section of the menu.
     *
     * @return list<Action|ActionGroup>
     */
    private function overflowActions(): array
    {
        $contributed = $this->dashboardEnum() === DashboardEnum::Main ? array_values(array_filter(
            resolve(AdminZoneRegistry::class)->resolve(AdminZone::DashboardMoreActions, new AdminZoneContextData(
                zone: AdminZone::DashboardMoreActions,
                surface: static::class,
                user: auth()->user(),
                subject: $this,
            )),
            static fn (mixed $action): bool => $action instanceof Action || $action instanceof ActionGroup,
        )) : [];

        return array_values(array_filter([
            $this->isHomeDashboard() && $this->dashboardEnum() === DashboardEnum::Main ? ActionGroup::make([$this->addWidgetAction(), $this->editWorkFirstLayoutAction()])->dropdown(false) : null,
            $this->reportsAction()?->dropdown(false),
            $contributed === [] ? null : ActionGroup::make($contributed)->dropdown(false),
        ]));
    }

    /**
     * Filament widgets lazy-load when they scroll into view, which never fires for a widget whose
     * placeholder is empty or already off-screen, leaving a blank bordered box. Panels the visitor
     * can see load as soon as the page does, together in one request rather than one boot each.
     *
     * @param  class-string<Widget>|WidgetConfiguration  $widget
     * @return array<string, mixed>
     */
    private function widgetLoadingProperties(string|WidgetConfiguration $widget): array
    {
        $widgetClass = $this->normalizeWidgetClass($widget);

        if (! $widgetClass::isLazy()) {
            return [];
        }

        // A widget says so while it has nothing kept to show and has to work it out first. The others do not wait for it.
        if (method_exists($widgetClass, 'loadsAlone') && $widgetClass::loadsAlone() === true) {
            return ['lazy' => 'on-load'];
        }

        return ['lazy' => 'on-load', 'lazy.bundle' => 'on-load'];
    }

    /**
     * @param  array<class-string<Widget>|WidgetConfiguration>  $widgets
     */
    private function workFirstContent(Schema $schema, array $widgets): Schema
    {
        if ($this->isFirstRun()) {
            // The status strip and headline figures wait until the site is live, as the visit panels do.
            $work = array_values(array_filter($this->workFirstOrderedWidgets($widgets), fn (string|WidgetConfiguration $widget): bool => ! $this->isWorkFirstAnalyticsWidget($widget)
                && ! in_array($this->normalizeWidgetClass($widget), [DashboardAlertsFilamentWidget::class, DashboardKpisFilamentWidget::class], true)));

            return $schema->components([
                Grid::make(1)->schema($this->getWidgetsSchemaComponents([FirstRunChecklistFilamentWidget::class]))->columnSpanFull(),
                ...$this->filtersContent(),
                Grid::make($this->getColumns())->schema($this->getWidgetsSchemaComponents($work))->columnSpanFull(),
            ]);
        }

        $ordered = $this->workFirstOrderedWidgets($widgets);
        $actor = auth()->user();
        $state = DashboardFilterStateData::fromFilters(is_array($this->filters) ? $this->filters : []);
        $siteId = $this->isHomeDashboard() ? $this->workFirstSiteFilter() : $state->siteId;
        // Your drafts, waiting reviews, scheduled pages and recent edits, in the person's order. A list with
        // nothing in it is left out, so the dashboard holds only what has something to act on.
        $work = array_values(array_filter($ordered, fn (string|WidgetConfiguration $widget): bool => in_array($this->normalizeWidgetClass($widget), self::WORK_LISTS, true)
            && $this->normalizeWidgetClass($widget)::canView()
            && $actor !== null
            && $this->workListHasItems($this->normalizeWidgetClass($widget), $actor, $siteId, $state->language)));
        $snapshot = $this->analyticsSnapshot();
        // The chart reads only the sites whose analytics the person may see, so a site they cannot read would
        // draw as zeros; with collection switched off a quiet period is not "no visits", so only recorded views draw.
        $readsSite = $actor !== null && DashboardTrafficChart::canViewSite($actor, $siteId);
        $showsChart = $readsSite && ($snapshot?->isAvailable() ?? false)
            && ($snapshot->collecting || DashboardTrafficChart::hasRecordedVisits($actor, $state->period->value, $siteId, $state->language));
        $audience = array_values(array_filter($ordered, function (string|WidgetConfiguration $widget) use ($actor, $siteId, $state, $showsChart): bool {
            $class = $this->normalizeWidgetClass($widget);

            if ($this->isWorkFirstAnalyticsWidget($widget)) {
                return $class::canView() && $this->analyticsReportsData();
            }

            if ($actor === null || ! is_a($class, DashboardAudienceWidget::class, true) || ! $class::canView()) {
                return false;
            }

            // The traffic chart follows $showsChart above, so a quiet period with collection on reads as a flat line;
            // panels that would only list nothing wait until a visit is recorded.
            return is_a($class, DashboardTrafficChart::class, true)
                ? $showsChart
                : $class::hasRecordedVisits($actor, $state->period->value, $siteId, $state->language);
        }));
        $setup = $this->leadingSetupWidgets();
        $other = array_values(array_filter($ordered, function (string|WidgetConfiguration $widget) use ($setup): bool {
            $class = $this->normalizeWidgetClass($widget);

            return ! in_array($class, [DashboardAlertsFilamentWidget::class, DashboardKpisFilamentWidget::class, ...self::WORK_LISTS, ...$setup], true)
                && ! is_a($class, DashboardAudienceWidget::class, true)
                && ! $this->isWorkFirstAnalyticsWidget($widget);
        }));

        // A person with a live site and a second site still being set up gets the getting-started list first; so does
        // a person with steps left in a package's own list.
        $checklist = $this->getWidgetsSchemaComponents([
            ...array_values(array_filter($widgets, fn (string|WidgetConfiguration $widget): bool => $this->normalizeWidgetClass($widget) === FirstRunChecklistFilamentWidget::class)),
            ...array_values(array_filter($ordered, fn (string|WidgetConfiguration $widget): bool => in_array($this->normalizeWidgetClass($widget), $setup, true))),
        ]);

        // Asked once after the first publish, below the person's own work.
        $howItWent = $this->isHomeDashboard() ? $this->getWidgetsSchemaComponents([HowItWentFilamentWidget::class]) : [];

        return $schema->components([
            ...($checklist === [] ? [] : [Grid::make(1)->schema($checklist)->columnSpanFull()]),
            ...$this->statusComponents(),
            ...$this->filtersContent(),
            ...($work === [] ? [$this->nothingWaitingSection()] : $this->workListRows($work)),
            ...($howItWent === [] ? [] : [Grid::make(1)->schema($howItWent)->columnSpanFull()]),
            ...($other === [] ? [] : [Grid::make($this->getColumns())->schema($this->getWidgetsSchemaComponents($other))->columnSpanFull()]),
            ...($audience === [] && (! $readsSite || ! $this->workFirstShowsPerformance()) ? [] : [
                Section::make(__('capell-admin::dashboard.audience_heading'))
                    ->contained(false)
                    ->afterHeader($this->isHomeDashboard() ? [EmbeddedSchema::make('periodFilterForm')] : [])
                    ->schema($audience === []
                        ? [Text::make($snapshot?->isAvailable() === true && ! $snapshot->collecting ? (string) __('capell-admin::dashboard.work_first_analytics_disconnected') : $this->analyticsNotice())->color('gray')]
                        : [Grid::make(count($audience) > 1 ? $this->getColumns() : 1)->schema($this->getWidgetsSchemaComponents($audience))])
                    ->columnSpanFull(),
            ]),
        ]);
    }

    /**
     * The status strip and KPI row lead the dashboard when they are in the person's layout, once the site is
     * past first run, so whether anything needs someone is the first thing read under the filters.
     *
     * @return list<Component>
     */
    private function statusComponents(): array
    {
        if ($this->isFirstRun()) {
            return [];
        }

        $registered = array_map($this->normalizeWidgetClass(...), $this->workFirstOrderedWidgets($this->getWidgets()));
        $status = array_values(array_filter(
            [DashboardAlertsFilamentWidget::class, DashboardKpisFilamentWidget::class],
            static fn (string $class): bool => in_array($class, $registered, true) && $class::canView(),
        ));

        return array_map(
            fn (string $class): Grid => Grid::make(1)->schema($this->getWidgetsSchemaComponents([$class]))->columnSpanFull(),
            $status,
        );
    }

    private function periodSelect(): Select
    {
        return Select::make('date_range')
            ->label($this->periodFilterLabel())
            ->visible(fn (): bool => ! $this->isFirstRun())
            // Beside the Audience heading, the select is read as that section's period, so its label is for screen readers only.
            ->hiddenLabel(fn (): bool => $this->isHomeDashboard())
            ->options(fn (): array => $this->isHomeDashboard() ? [
                DashboardDateRangeEnum::Today->value => __('capell-admin::dashboard.work_first_period_1'),
                DashboardDateRangeEnum::ThisWeek->value => __('capell-admin::dashboard.work_first_period_7'),
                DashboardDateRangeEnum::Last30Days->value => __('capell-admin::dashboard.work_first_period_30'),
                DashboardDateRangeEnum::ThisYear->value => __('capell-admin::dashboard.work_first_period_365'),
            ] : DashboardDateRangeEnum::options())
            ->selectablePlaceholder(false)
            ->default(fn (): string => $this->defaultDashboardPeriod());
    }

    /**
     * The filter bar, introduced by one line saying it changes what follows.
     * A bar with nothing to choose is left out, so a new or single-site
     * dashboard never shows controls that do nothing.
     *
     * @return list<Component>
     */
    private function filtersContent(): array
    {
        if ($this->isHomeDashboard() && count($this->workFirstLanguages()) <= 1) {
            return [];
        }

        return [
            Text::make(__('capell-admin::dashboard.filters_hint'))->color('gray')->columnSpanFull(),
            $this->getFiltersFormContentComponent(),
        ];
    }

    /** @param  class-string<Widget>  $class */
    private function workListHasItems(string $class, Authenticatable $actor, ?int $siteId, ?string $language): bool
    {
        return match ($class) {
            PersonalDraftsWidget::class => resolve(BuildPersonalDraftsAction::class)->handle($actor, $siteId, 1, $language)->items !== []
                || resolve(DashboardWorkDataProvider::class)->build($actor, $siteId, 1, $language)->items !== [],
            DashboardApprovalsTable::class => resolve(DashboardApprovalsDataProvider::class)->build($actor, $siteId, 1, $language)->items !== [],
            DashboardScheduledPublishingTable::class => BuildWorkFirstPublishingAction::run($actor, $siteId, $language, 14) !== [],
            DashboardRecentChangesTable::class => resolve(BuildRecentlyUpdatedAction::class)->handle($actor, $siteId, $language, 1)->items !== [],
            default => true,
        };
    }

    /**
     * Drafts, reviews and scheduled pages share rows, two to a row on large screens. Recent changes
     * is a five-column table, so it always takes a row of its own at full width; beside another list
     * its page names wrapped and its last column was cut off.
     *
     * @param  list<class-string<Widget>|WidgetConfiguration>  $work
     * @return list<Grid>
     */
    private function workListRows(array $work): array
    {
        $recent = array_values(array_filter($work, fn (string|WidgetConfiguration $widget): bool => $this->normalizeWidgetClass($widget) === DashboardRecentChangesTable::class));
        $lists = array_values(array_filter($work, fn (string|WidgetConfiguration $widget): bool => $this->normalizeWidgetClass($widget) !== DashboardRecentChangesTable::class));

        return array_values(array_filter([
            $lists === [] ? null : Grid::make(count($lists) > 1 ? $this->getColumns() : 1)->schema($this->getWidgetsSchemaComponents($lists))->columnSpanFull(),
            $recent === [] ? null : Grid::make(1)->schema($this->getWidgetsSchemaComponents($recent))->columnSpanFull(),
        ]));
    }

    /** Shown in place of the four lists when none has anything in it; New page, the header's primary action, is the first step. */
    private function nothingWaitingSection(): Section
    {
        return Section::make(__('capell-admin::dashboard.work_first_nothing_waiting'))
            ->description(__('capell-admin::dashboard.work_first_nothing_waiting_description'))
            ->schema([])
            ->columnSpanFull();
    }

    private function newPageAction(): NewPageAction
    {
        return NewPageAction::make();
    }

    /**
     * The work-first dashboard reads the site chosen in the header site switcher, so it never
     * offers a second site control. A site the person cannot reach (a stale session or a
     * tampered request) falls back to all their sites.
     */
    private function followHeaderSite(): void
    {
        if (! $this->isHomeDashboard()) {
            return;
        }

        $filters = is_array($this->filters) ? $this->filters : [];
        $filters['site_id'] = $this->headerSiteId();
        $this->filters = $filters;
    }

    private function headerSiteId(): ?int
    {
        $actor = auth()->user();
        $siteId = request()->integer('site') ?: (int) session('capell.current_site_id', 0);
        if ($actor === null || $siteId <= 0) {
            return null;
        }

        return SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)->whereKey($siteId)->exists() ? $siteId : null;
    }

    /** Whether connected audience panels need their period control and no-history notice. */
    private function workFirstShowsPerformance(): bool
    {
        return ! $this->isFirstRun() && ($this->analyticsSnapshot()?->isAvailable() ?? false)
            && array_any($this->workFirstOrderedWidgets($this->getWidgets()), fn (string|WidgetConfiguration $widget): bool => ($this->isWorkFirstAnalyticsWidget($widget) || is_a($this->normalizeWidgetClass($widget), DashboardAudienceWidget::class, true)) && $this->normalizeWidgetClass($widget)::canView());
    }

    /**
     * The widgets the person's layout selects, in order, before visit panels are
     * withheld for a site that has recorded nothing yet.
     *
     * @param  array<class-string<Widget>|WidgetConfiguration>  $widgets
     * @return list<class-string<Widget>|WidgetConfiguration>
     */
    private function workFirstOrderedWidgets(array $widgets): array
    {
        $priority = $this->defaultWorkFirstWidgets();
        $leading = [];
        foreach ($priority as $class) {
            foreach ($widgets as $widget) {
                if ($this->normalizeWidgetClass($widget) === $class) {
                    $leading[] = $widget;
                }
            }
        }

        $remaining = array_values(array_filter($widgets, fn (string|WidgetConfiguration $widget): bool => ! in_array($this->normalizeWidgetClass($widget), $priority, true)));
        $hidden = $this->dashboardWidgetOptions()['hidden'];
        $ordered = array_values(array_filter([...$leading, ...$remaining], fn (string|WidgetConfiguration $widget): bool => ! in_array($this->normalizeWidgetClass($widget), $hidden, true)));
        $saved = $this->savedDashboardLayout();
        if ($saved === null) {
            $ordered = array_values(array_filter($ordered, fn (string|WidgetConfiguration $widget): bool => in_array($this->normalizeWidgetClass($widget), $this->defaultWorkFirstWidgets(), true)));
        } else {
            $ordered = array_values(array_filter($ordered, fn (string|WidgetConfiguration $widget): bool => in_array($this->normalizeWidgetClass($widget), $saved, true)));
            $positions = array_flip($saved);
            $indexed = [];
            foreach ($ordered as $index => $widget) {
                $class = $this->normalizeWidgetClass($widget);
                $indexed[] = ['widget' => $widget, 'position' => $positions[$class] ?? count($saved) + $index];
            }

            usort($indexed, static fn (array $left, array $right): int => $left['position'] <=> $right['position']);
            $ordered = array_column($indexed, 'widget');
        }

        return array_values(array_filter($ordered, fn (string|WidgetConfiguration $widget): bool => ! in_array($this->normalizeWidgetClass($widget), self::PLACED_BY_THE_DASHBOARD, true)));
    }

    private function editWorkFirstLayoutAction(): Action
    {
        return Action::make('editWorkFirstLayout')
            ->label(__('capell-admin::dashboard.work_first_edit_layout'))
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalHeading(__('capell-admin::dashboard.work_first_edit_layout'))
            ->modalSubmitActionLabel(__('capell-admin::button.save'))
            ->slideOver()
            ->modalWidth(Width::ThreeExtraLarge)
            ->extraModalFooterActions(fn (): array => [$this->resetDashboardAction()])
            ->schema(fn (): array => [
                Tabs::make('dashboard_editor')->tabs([
                    Tab::make(__('capell-admin::dashboard.editor_tab_show'))
                        ->schema(array_map($this->showWidgetsSection(...), self::WIDGET_GROUPS)),
                    Tab::make(__('capell-admin::dashboard.editor_tab_order'))
                        ->schema([
                            Text::make(__('capell-admin::dashboard.editor_order_empty'))
                                ->visible(fn (Get $get): bool => $this->tickedWidgetKeys($get) === []),
                            Repeater::make('widgets')
                                ->hiddenLabel()
                                ->helperText(__('capell-admin::dashboard.work_first_order_help'))
                                ->schema([
                                    Hidden::make('key'),
                                    Flex::make([
                                        TextEntry::make('name')->hiddenLabel()->state(fn (Get $get): string => $this->dashboardWidgetLabel((string) $get('key'))),
                                        ToggleButtons::make('size')
                                            ->label(__('capell-admin::dashboard.work_first_widget_size'))
                                            ->hiddenLabel()
                                            ->inline()
                                            ->grow(false)
                                            ->options(['standard' => __('capell-admin::dashboard.work_first_size_standard'), 'wide' => __('capell-admin::dashboard.work_first_size_wide')])
                                            ->visible(fn (Get $get): bool => $this->supportsDashboardSize($get('key'))),
                                    ]),
                                ])
                                ->addable(false)
                                ->deletable(false)
                                ->reorderableWithButtons()
                                ->reorderableWithDragAndDrop(),
                        ]),
                ]),
            ])
            ->fillForm(fn (): array => $this->layoutFormData())
            ->action(function (array $data): void {
                $actor = auth()->user();
                if (! $this->isHomeDashboard() || ! $actor instanceof Model) {
                    return;
                }

                if (! is_array($data['widgets'] ?? null)) {
                    return;
                }

                $allowed = $this->layoutWidgetKeys();
                $selected = [];
                foreach (self::WIDGET_GROUPS as $group) {
                    $groupSelection = $data['selected_' . $group] ?? [];
                    if (! is_array($groupSelection)) {
                        return;
                    }

                    $groupAllowed = $this->groupWidgetKeys($group);
                    foreach ($groupSelection as $key) {
                        if (! is_string($key) || ! in_array($key, $groupAllowed, true) || $this->dashboardWidgetUnavailableReason($key) !== null) {
                            return;
                        }

                        $selected[] = $key;
                    }
                }

                // The order list carries exactly the ticked widgets, once each.
                $keys = array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['key'] ?? null) : null, $data['widgets']);
                $submitted = array_values(array_filter($keys, is_string(...)));
                if (count($submitted) !== count($keys)
                    || count($submitted) !== count(array_unique($submitted))
                    || count($submitted) !== count($selected)
                    || array_diff($submitted, $selected) !== []) {
                    return;
                }

                $store = resolve(AdminWorkspacePreferenceStore::class);
                $old = $this->savedDashboardLayout() ?? [];
                $options = $store->dashboardOptions($actor, $this->allSitesSelected());
                $hidden = [...array_values(array_diff($options['hidden'], $allowed)), ...array_values(array_diff($allowed, $selected))];
                $sizes = $options['sizes'];
                foreach ($data['widgets'] as $entry) {
                    $key = $entry['key'];
                    if (property_exists($key, 'dashboardSize') && in_array($entry['size'] ?? null, ['standard', 'wide'], true)) {
                        $sizes[$key] = $entry['size'];
                    }
                }

                $layout = [...$submitted, ...array_values(array_diff($old, $allowed))];
                $store->saveDashboardPreferences($actor, $this->allSitesSelected(), $layout, $this->withEarlierUnlistedHidden($layout, $hidden), $sizes);
                $this->redirect(static::getUrl(parameters: ['filters' => $this->filters]));
            });
    }

    /**
     * Adds widgets the person does not have yet, package widgets included, to the end of their dashboard. The
     * choice is saved for them alone and for the site scope they are looking at.
     */
    private function addWidgetAction(): Action
    {
        return Action::make('addDashboardWidget')
            ->label(__('capell-admin::dashboard.add_widget'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalHeading(__('capell-admin::dashboard.add_widget'))
            ->modalSubmitActionLabel(__('capell-admin::dashboard.add_widget_submit'))
            ->visible(fn (): bool => $this->addableWidgetKeys() !== [])
            ->schema([
                CheckboxList::make('widgets')
                    ->hiddenLabel()
                    ->required()
                    ->disableOptionWhen(fn (string $value): bool => $this->dashboardWidgetUnavailableReason($value) !== null)
                    ->options(fn (): array => array_combine(
                        $this->addableWidgetKeys(),
                        array_map($this->dashboardWidgetLabel(...), $this->addableWidgetKeys()),
                    ))
                    ->descriptions(fn (): array => array_combine(
                        $this->addableWidgetKeys(),
                        array_map($this->dashboardWidgetDescription(...), $this->addableWidgetKeys()),
                    )),
            ])
            ->action(function (array $data): void {
                $actor = auth()->user();
                $chosen = is_array($data['widgets'] ?? null) ? array_values(array_filter(array_intersect($this->addableWidgetKeys(), $data['widgets']), fn (string $key): bool => $this->dashboardWidgetUnavailableReason($key) === null)) : [];
                if (! $actor instanceof Model || $chosen === []) {
                    return;
                }

                $store = resolve(AdminWorkspacePreferenceStore::class);
                $allSites = $this->allSitesSelected();
                $options = $store->dashboardOptions($actor, $allSites);
                $layout = $this->savedDashboardLayout() ?? $this->defaultWorkFirstWidgets();
                $layout = [...array_values(array_diff($layout, $chosen)), ...$chosen];

                $store->saveDashboardPreferences(
                    $actor,
                    $allSites,
                    $layout,
                    $this->withEarlierUnlistedHidden($layout, array_values(array_diff($options['hidden'], $chosen))),
                    $options['sizes'],
                );
                $this->redirect(static::getUrl(parameters: ['filters' => $this->filters]));
            });
    }

    /** Puts back the widgets the person's role starts with, dropping everything they added, hid or resized. */
    private function resetDashboardAction(): Action
    {
        return Action::make('resetDashboard')
            ->label(__('capell-admin::dashboard.reset_to_default'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::dashboard.reset_to_default'))
            ->modalDescription(__('capell-admin::dashboard.reset_to_default_description'))
            ->modalSubmitActionLabel(__('capell-admin::dashboard.reset_to_default'))
            ->visible(fn (): bool => $this->hasPersonalLayout())
            ->action(function (): void {
                $actor = auth()->user();
                if (! $actor instanceof Model) {
                    return;
                }

                resolve(AdminWorkspacePreferenceStore::class)->resetDashboardLayout($actor, $this->allSitesSelected());
                $this->redirect(static::getUrl(parameters: ['filters' => $this->filters]));
            });
    }

    private function hasPersonalLayout(): bool
    {
        $actor = auth()->user();
        if (! $actor instanceof Model) {
            return false;
        }

        $store = resolve(AdminWorkspacePreferenceStore::class);
        if ($store->dashboardLayout($actor, $this->allSitesSelected()) !== null) {
            return true;
        }

        return $store->dashboardOptions($actor, $this->allSitesSelected()) !== ['hidden' => [], 'sizes' => []];
    }

    /**
     * Widgets the person may see that are not on their dashboard now.
     *
     * @return list<string>
     */
    private function addableWidgetKeys(): array
    {
        $visible = array_column(array_filter($this->layoutFormState(), static fn (array $item): bool => $item['visible']), 'key');

        return array_values(array_diff($this->layoutWidgetKeys(), $visible));
    }

    /** @return list<string> */
    private function layoutWidgetKeys(): array
    {
        if ($this->layoutWidgetKeysCache !== null) {
            return $this->layoutWidgetKeysCache;
        }

        $keys = array_values(array_map(
            $this->normalizeWidgetClass(...),
            array_filter($this->getWidgets(), fn (string|WidgetConfiguration $widget): bool => ! in_array($this->normalizeWidgetClass($widget), self::PLACED_BY_THE_DASHBOARD, true) && $this->normalizeWidgetClass($widget)::canView()),
        ));
        $saved = $this->savedDashboardLayout();

        return $this->layoutWidgetKeysCache = $saved === null ? $keys : [...array_values(array_intersect($saved, $keys)), ...array_values(array_diff($keys, $saved))];
    }

    /** @return array{hidden: list<string>, sizes: array<string, string>} */
    private function dashboardWidgetOptions(): array
    {
        $actor = auth()->user();

        return $actor instanceof Model
            ? resolve(AdminWorkspacePreferenceStore::class)->dashboardOptions($actor, $this->allSitesSelected())
            : ['hidden' => [], 'sizes' => []];
    }

    /** @return list<array{key: string, visible: bool, size: string}> */
    private function layoutFormState(): array
    {
        $options = $this->dashboardWidgetOptions();
        $saved = $this->savedDashboardLayout();

        return array_map(fn (string $key): array => [
            'key' => $key,
            'visible' => ($saved === null ? in_array($key, $this->defaultWorkFirstWidgets(), true) : in_array($key, $saved, true)) && ! in_array($key, $options['hidden'], true),
            'size' => $options['sizes'][$key] ?? 'standard',
        ], $this->layoutWidgetKeys());
    }

    /**
     * The editor opens with the ticked widgets, in the person's order, as the Order list; a widget that cannot
     * show yet is never ticked.
     *
     * @return array<string, mixed>
     */
    private function layoutFormData(): array
    {
        $items = array_values(array_filter($this->layoutFormState(), fn (array $item): bool => $item['visible'] && $this->dashboardWidgetUnavailableReason($item['key']) === null));
        $data = ['widgets' => array_map(static fn (array $item): array => ['key' => $item['key'], 'size' => $item['size']], $items)];
        foreach (self::WIDGET_GROUPS as $group) {
            $data['selected_' . $group] = array_values(array_map(
                static fn (array $item): string => $item['key'],
                array_filter($items, fn (array $item): bool => $this->dashboardWidgetGroup($item['key']) === $group),
            ));
        }

        return $data;
    }

    /** @return list<string> */
    private function groupWidgetKeys(string $group): array
    {
        return array_values(array_filter($this->layoutWidgetKeys(), fn (string $key): bool => $this->dashboardWidgetGroup($key) === $group));
    }

    /**
     * One collapsible group of the Show tab: the work group starts open, the rest closed, and the heading
     * counts what is ticked.
     */
    private function showWidgetsSection(string $group): Section
    {
        $keys = $this->groupWidgetKeys($group);

        return Section::make(fn (Get $get): string => (string) __('capell-admin::dashboard.editor_group_heading', [
            'group' => $this->dashboardWidgetGroupLabel($group),
            'selected' => count(array_intersect($keys, $this->tickedWidgetKeys($get))),
            'total' => count($keys),
        ]))
            ->collapsible()
            ->collapsed($group !== 'work')
            ->visible($keys !== [])
            ->schema([
                CheckboxList::make('selected_' . $group)
                    ->hiddenLabel()
                    ->columns(2)
                    ->bulkToggleable()
                    ->live()
                    ->options(array_combine($keys, array_map($this->dashboardWidgetLabel(...), $keys)))
                    ->descriptions(array_combine($keys, array_map($this->dashboardWidgetDescription(...), $keys)))
                    ->disableOptionWhen(fn (string $value): bool => $this->dashboardWidgetUnavailableReason($value) !== null)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $set('widgets', $this->syncedOrderRows($get))),
            ]);
    }

    /**
     * Every widget ticked on the Show tab, in group order.
     *
     * @return list<string>
     */
    private function tickedWidgetKeys(Get $get): array
    {
        $ticked = [];
        foreach (self::WIDGET_GROUPS as $group) {
            $groupState = $get('selected_' . $group);
            foreach (is_array($groupState) ? $groupState : [] as $key) {
                if (is_string($key)) {
                    $ticked[] = $key;
                }
            }
        }

        return $ticked;
    }

    /**
     * The Order list after a tick changes: rows still ticked keep their place and size, unticked rows go and
     * newly ticked widgets join the end.
     *
     * @return array<int|string, array{key: string, size: string}>
     */
    private function syncedOrderRows(Get $get): array
    {
        $ticked = $this->tickedWidgetKeys($get);
        $rows = [];
        foreach (is_array($get('widgets')) ? $get('widgets') : [] as $itemKey => $row) {
            if (is_array($row) && in_array($row['key'] ?? null, $ticked, true)) {
                $rows[$itemKey] = ['key' => $row['key'], 'size' => is_string($row['size'] ?? null) ? $row['size'] : 'standard'];
            }
        }

        $sizes = $this->dashboardWidgetOptions()['sizes'];
        foreach (array_diff($ticked, array_column($rows, 'key')) as $key) {
            $rows[(string) Str::uuid()] = ['key' => $key, 'size' => $sizes[$key] ?? 'standard'];
        }

        return $rows;
    }

    private function dashboardWidgetGroup(string $key): string
    {
        if (is_a($key, DashboardAudienceWidget::class, true)) {
            return 'performance';
        }

        $group = $this->dashboardWidgetMetadata($key)['group'] ?? null;
        if (is_string($group) && in_array($group, ['work', 'content', 'performance', 'system', 'extensions'], true)) {
            return $group;
        }

        return match ($key) {
            DashboardAlertsFilamentWidget::class => 'system',
            DashboardKpisFilamentWidget::class => 'performance',
            UrgentSummaryWidget::class, PersonalDraftsWidget::class, ApprovalsWidget::class, PublishingHealthWidget::class, TeamActivityWidget::class, DashboardScheduledPublishingTable::class, DashboardApprovalsTable::class => 'work',
            PageViewsWidget::class, PopularPagesWidget::class, RisingPagesWidget::class => 'performance',
            AttentionWidget::class => 'system',
            ContentStatusWidget::class, RecentlyUpdatedWidget::class, DashboardRecentChangesTable::class => 'content',
            default => 'extensions',
        };
    }

    /** @return array<string, mixed> */
    private function dashboardWidgetMetadata(string $key): array
    {
        $metadata = config('capell-admin.dashboard.work_first.widget_metadata', []);
        $entry = is_array($metadata) ? ($metadata[$key] ?? null) : null;

        return is_array($entry) ? $entry : [];
    }

    private function workFirstClassEnabled(string $widgetClass): bool
    {
        $switches = config('capell-admin.dashboard.work_first.widgets', []);
        if (! $this->isHomeDashboard()) {
            return true;
        }

        if (! is_array($switches)) {
            return true;
        }

        return ($switches[$widgetClass] ?? true) !== false;
    }

    private function isWorkFirstAttentionVisible(): bool
    {
        if (! AttentionWidget::canView() || in_array(AttentionWidget::class, $this->dashboardWidgetOptions()['hidden'], true)) {
            return false;
        }

        $saved = $this->savedDashboardLayout();

        return in_array(AttentionWidget::class, $saved ?? $this->defaultWorkFirstWidgets(), true);
    }

    private function supportsDashboardSize(mixed $key): bool
    {
        return is_string($key) && in_array($key, $this->layoutWidgetKeys(), true) && property_exists($key, 'dashboardSize');
    }

    /**
     * The name the editor lists a widget under. Names are unique across what the person is offered, so two
     * widgets never read the same.
     */
    private function dashboardWidgetLabel(string $key): string
    {
        return $this->dashboardWidgetLabels()[$key] ?? $this->dashboardWidgetBaseLabel($key);
    }

    /** @return array<string, string> */
    private function dashboardWidgetLabels(): array
    {
        if ($this->dashboardWidgetLabelsCache !== null) {
            return $this->dashboardWidgetLabelsCache;
        }

        $base = [];
        foreach ($this->layoutWidgetKeys() as $key) {
            $base[$key] = $this->dashboardWidgetBaseLabel($key);
        }

        $counts = array_count_values($base);
        $labels = [];
        $taken = [];
        foreach ($base as $key => $label) {
            if ($counts[$label] > 1) {
                $label .= ' (' . $this->dashboardWidgetGroupLabel($this->dashboardWidgetGroup($key)) . ')';
            }

            for ($n = 2, $unique = $label; in_array($unique, $taken, true); $n++) {
                $unique = $label . ' (' . $n . ')';
            }

            $taken[] = $unique;
            $labels[$key] = $unique;
        }

        return $this->dashboardWidgetLabelsCache = $labels;
    }

    private function dashboardWidgetBaseLabel(string $key): string
    {
        $label = $this->dashboardWidgetMetadata($key)['label'] ?? null;
        if (is_string($label) && trim($label) !== '') {
            return $label;
        }

        return match ($key) {
            DashboardAlertsFilamentWidget::class => (string) __('capell-admin::dashboard.alerts.heading'),
            DashboardKpisFilamentWidget::class => (string) __('capell-admin::dashboard.kpis.picker_label'),
            DashboardScheduledPublishingTable::class => (string) __('capell-admin::dashboard.scheduled_publishing'),
            DashboardApprovalsTable::class => (string) __('capell-admin::dashboard.approval_queue'),
            DashboardRecentChangesTable::class => (string) __('capell-admin::dashboard.recent_changes'),
            PersonalDraftsWidget::class => (string) __('capell-admin::dashboard.work_first_drafts_heading'),
            ApprovalsWidget::class => (string) __('capell-admin::dashboard.work_first_approvals_heading'),
            AttentionWidget::class => (string) __('capell-admin::work-first.attention'),
            ContentStatusWidget::class => (string) __('capell-admin::dashboard.work_first_content_status'),
            RecentlyUpdatedWidget::class => (string) __('capell-admin::dashboard.work_first_recently_updated'),
            PublishingHealthWidget::class => (string) __('capell-admin::work-first.publishing'),
            TeamActivityWidget::class => (string) __('capell-admin::work-first.activity'),
            PageViewsWidget::class => (string) __('capell-admin::dashboard.work_first_page_views'),
            PopularPagesWidget::class => (string) __('capell-admin::dashboard.work_first_popular_pages'),
            RisingPagesWidget::class => (string) __('capell-admin::dashboard.work_first_rising_pages'),
            default => is_a($key, DashboardTrafficChart::class, true) || is_a($key, DashboardTopPagesTable::class, true)
                ? $key::cardHeading()
                : str(class_basename($key))->replace('FilamentWidget', '')->replace('Widget', '')->headline()->toString(),
        };
    }

    private function dashboardWidgetGroupLabel(string $group): string
    {
        return (string) match ($group) {
            'work' => __('capell-admin::dashboard.work_first_group_work'),
            'content' => __('capell-admin::dashboard.work_first_group_content'),
            'performance' => __('capell-admin::dashboard.work_first_group_performance'),
            'system' => __('capell-admin::dashboard.work_first_group_system'),
            default => __('capell-admin::dashboard.work_first_group_extensions'),
        };
    }

    /**
     * One line saying what the widget shows, or why it cannot be ticked yet.
     */
    private function dashboardWidgetDescription(string $key): string
    {
        $unavailable = $this->dashboardWidgetUnavailableReason($key);
        if ($unavailable !== null) {
            return $unavailable;
        }

        $metadata = $this->dashboardWidgetMetadata($key);
        $description = $metadata['description'] ?? null;
        $requirements = $metadata['requirements'] ?? null;
        $purpose = is_string($description) && trim($description) !== '' ? $description : (string) match ($key) {
            PersonalDraftsWidget::class => __('capell-admin::dashboard.work_first_purpose_work'),
            ApprovalsWidget::class => __('capell-admin::dashboard.work_first_purpose_approvals'),
            AttentionWidget::class => __('capell-admin::dashboard.work_first_purpose_attention'),
            PublishingHealthWidget::class => __('capell-admin::dashboard.work_first_purpose_publishing'),
            TeamActivityWidget::class => __('capell-admin::dashboard.work_first_purpose_activity'),
            PageViewsWidget::class => __('capell-admin::dashboard.work_first_purpose_audience'),
            PopularPagesWidget::class, RisingPagesWidget::class => __('capell-admin::dashboard.work_first_purpose_rankings'),
            ContentStatusWidget::class, RecentlyUpdatedWidget::class => __('capell-admin::dashboard.work_first_purpose_content'),
            default => __('capell-admin::dashboard.work_first_purpose_extension'),
        };

        return is_string($requirements) && trim($requirements) !== '' ? $purpose . ' ' . $requirements : $purpose;
    }

    /**
     * Why a widget cannot be ticked yet, or null when it can. Page rankings need a configured source and measure;
     * until then the widget is listed but disabled.
     */
    private function dashboardWidgetUnavailableReason(string $key): ?string
    {
        if (! in_array($key, [PopularPagesWidget::class, RisingPagesWidget::class], true)) {
            return null;
        }

        $mapping = config('capell-admin.dashboard.work_first.analytics.rankings', []);
        $ready = is_array($mapping) && ($mapping['enabled'] ?? false) === true
            && is_string($mapping['measure'] ?? null) && $mapping['measure'] !== ''
            && is_string($mapping['source'] ?? null) && $mapping['source'] !== '';

        return $ready ? null : (string) __('capell-admin::dashboard.work_first_requirements_rankings');
    }

    /** @return array<string, string> */
    private function workFirstLanguages(): array
    {
        $actor = auth()->user();
        if ($actor === null) {
            return [];
        }

        $siteId = $this->workFirstSiteFilter();
        $sites = SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)->enabled()
            ->with(['language', 'siteDomains.language'])
            ->when($siteId !== null, fn (Builder $query): Builder => $query->whereKey($siteId))
            ->get();
        $languages = [];
        foreach ($sites as $site) {
            foreach ($site->getAllLanguages() as $language) {
                if ($language instanceof Language && $language->isEnabled()) {
                    $languages[$language->code] = $language->name;
                }
            }
        }

        asort($languages);

        return $languages;
    }

    private function workFirstSiteFilter(): ?int
    {
        $value = is_array($this->filters) ? ($this->filters['site_id'] ?? null) : null;
        if ($value === null || $value === '') {
            return null;
        }

        $siteId = filter_var($value, FILTER_VALIDATE_INT);

        return $siteId !== false && $siteId > 0 ? $siteId : -1;
    }

    private function allSitesSelected(): bool
    {
        return $this->workFirstSiteFilter() === null;
    }

    /**
     * The widgets a person starts with, fixed by what they may do: everyone has their own drafts and recent
     * edits; people who may publish also get pages waiting for review and scheduled pages; people who may open
     * Site health also get the status strip. A package's Getting started list leads while it has steps left for the
     * person. Everything else, other package widgets included, is added by the person.
     *
     * @return list<class-string<Widget>>
     */
    private function defaultWorkFirstWidgets(): array
    {
        if ($this->defaultWorkFirstWidgetsCache !== null) {
            return $this->defaultWorkFirstWidgetsCache;
        }

        $actor = auth()->user();
        $editor = $actor !== null && CapellAbility::allowsFor($actor, CapellPermission::PublishPage->name());

        return $this->defaultWorkFirstWidgetsCache = [
            ...array_values(array_unique([...$this->leadingSetupWidgets(), ...$this->pageDefaultWidgets()])),
            ...(SiteHealthPage::canAccess() ? [DashboardAlertsFilamentWidget::class] : []),
            ContentStatusWidget::class,
            PersonalDraftsWidget::class,
            ...($editor ? [DashboardApprovalsTable::class, DashboardScheduledPublishingTable::class] : []),
            DashboardRecentChangesTable::class,
            // Panels that extensions put here, after the person's own work. Each is drawn only where canView() allows.
            ...CapellAdmin::getDefaultDashboardPanels(),
        ];
    }

    /**
     * Getting started lists that packages register in the Setup region and pin with a negative sort. Each decides in
     * canView() whether the person has steps left. While a site is being set up, Capell's own list is the only one.
     *
     * @return list<class-string<Widget>>
     */
    private function leadingSetupWidgets(): array
    {
        if (! $this->isHomeDashboard() || FirstRunChecklistFilamentWidget::isFirstRun()) {
            return [];
        }

        return $this->leadingSetupWidgetsCache ??= array_values(array_filter(
            CapellAdmin::getDashboardFilamentWidgetsByRegion(DashboardEnum::Main, DashboardRegionEnum::Setup),
            static fn (string $widget): bool => DashboardFilamentWidgetRegistry::isPinned($widget) && $widget::canView(),
        ));
    }

    /**
     * The person's saved layout for the site scope in view, or null when they have not saved one. A layout saved
     * with the earlier Edit dashboard keeps the widgets that editor never offered, this page's own defaults and a
     * package's Getting started list with steps left, ahead of the rest; the person's hidden list still removes them.
     *
     * @return list<string>|null
     */
    private function savedDashboardLayout(): ?array
    {
        $actor = auth()->user();
        $saved = $actor instanceof Model ? resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout($actor, $this->allSitesSelected()) : null;

        return $saved === null ? null : [...array_values(array_unique(array_diff([...$this->leadingSetupWidgets(), ...$this->pageDefaultWidgets(), ...self::EARLIER_UNLISTED_WIDGETS], $saved))), ...$saved];
    }

    /**
     * @param  list<string>  $layout
     * @param  list<string>  $hidden
     * @return list<string>
     */
    private function withEarlierUnlistedHidden(array $layout, array $hidden): array
    {
        return array_values(array_unique([...$hidden, ...array_diff(self::EARLIER_UNLISTED_WIDGETS, $layout)]));
    }

    /**
     * Analytics and Dashboard tools extend this page with their own filter bar and widget grid; every
     * other page built on it, such as the welcome tour dashboard, is the work-first one.
     */
    private function isHomeDashboard(): bool
    {
        return ! $this instanceof AnalyticsDashboard && ! $this instanceof DashboardToolsPage;
    }

    private function reportsAction(): ?ActionGroup
    {
        $actions = [];
        foreach ([AnalyticsDashboard::class, DashboardToolsPage::class] as $page) {
            if ($page::canAccess()) {
                $actions[] = Action::make(class_basename($page))->label($page::getNavigationLabel())->url($page::getUrl());
            }
        }

        if (SiteHealthPage::canAccess()) {
            $actions[] = Action::make('siteHealth')
                ->label(SiteHealthPage::getNavigationLabel())
                ->icon(Heroicon::OutlinedHeart)
                ->url(SiteHealthPage::getUrl());
        }

        foreach (CapellAdmin::getReports() as $report) {
            $pageClass = $report->pageClass;
            if (! is_subclass_of($pageClass, Page::class)) {
                continue;
            }

            if (! $pageClass::canAccess()) {
                continue;
            }

            if (resolve(ExtensionPageMenu::class)->hides($pageClass)) {
                continue;
            }

            if (! $pageClass::shouldRegisterNavigation()) {
                continue;
            }

            $actions[] = Action::make('report_' . $report->key)
                ->label($report->resolvedLabel())
                ->url($pageClass::getUrl());
        }

        return $actions === [] ? null : ActionGroup::make($actions)
            ->label(__('capell-admin::navigation.group_reports'))
            ->icon(Heroicon::OutlinedChartBar)
            ->button()
            ->color('gray');
    }

    private function defaultDashboardPeriod(): string
    {
        if ($this->isHomeDashboard()) {
            return DashboardDateRangeEnum::Last30Days->value;
        }

        return match (max(1, min(365, AdminSettings::instance()->analytics_default_period_days))) {
            1 => DashboardDateRangeEnum::Today->value,
            7 => DashboardDateRangeEnum::ThisWeek->value,
            30 => DashboardDateRangeEnum::Last30Days->value,
            365 => DashboardDateRangeEnum::ThisYear->value,
            default => DashboardDateRangeEnum::Last30Days->value,
        };
    }

    private function dashboardEnum(): DashboardEnum
    {
        return CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled()
            && resolve(RuntimeSchemaState::class)->hasTable((new Site)->getTable())
            && Site::query()->exists()
            ? DashboardEnum::Main
            : DashboardEnum::NotInstalled;
    }

    /**
     * @param  list<class-string<Widget>>  $widgets
     * @return list<class-string<Widget>|WidgetConfiguration>
     */
    private function configuredDashboardFilamentWidgets(array $widgets): array
    {
        $settings = resolve(AdminSettings::class);

        return array_values(collect($widgets)
            ->filter(function (string $widgetClass) use ($settings): bool {
                if (! $this->workFirstClassEnabled($widgetClass)) {
                    return false;
                }

                if ($this->isHomeDashboard() && in_array($widgetClass, [NeedsAttentionFilamentWidget::class, RecentlyPublishedFilamentWidget::class, RecentActivityFilamentWidget::class, CapellAccountFilamentWidget::class, CapellInfoFilamentWidget::class, ListPagesFilamentWidget::class, AnalyticsOverviewFilamentWidget::class, AnalyticsTrendFilamentWidget::class, AnalyticsInsightsFilamentWidget::class, AnalyticsRecentActivityFilamentWidget::class], true)) {
                    return false;
                }

                $widgetSwitches = config('capell-admin.dashboard.work_first.widgets', []);
                if ($this->isHomeDashboard() && is_array($widgetSwitches)
                    && (($widgetClass === PersonalDraftsWidget::class && ($widgetSwitches['your_work'] ?? true) === false)
                        || ($widgetClass === ApprovalsWidget::class && ($widgetSwitches['approvals'] ?? true) === false)
                        || ($widgetClass === UrgentSummaryWidget::class && ($widgetSwitches['urgent_summary'] ?? true) === false)
                        || ($widgetClass === AttentionWidget::class && ($widgetSwitches['attention'] ?? true) === false)
                        || ($widgetClass === PublishingHealthWidget::class && ($widgetSwitches['publishing_health'] ?? true) === false)
                        || ($widgetClass === TeamActivityWidget::class && ($widgetSwitches['team_activity'] ?? true) === false)
                        || ($widgetClass === ContentStatusWidget::class && ($widgetSwitches['content_status'] ?? true) === false)
                        || ($widgetClass === RecentlyUpdatedWidget::class && ($widgetSwitches['recently_updated'] ?? true) === false)
                        || ($widgetClass === PageViewsWidget::class && ($widgetSwitches['page_views'] ?? true) === false)
                        || ($widgetClass === PopularPagesWidget::class && ($widgetSwitches['popular_pages'] ?? true) === false)
                        || ($widgetClass === RisingPagesWidget::class && ($widgetSwitches['rising_pages'] ?? true) === false))) {
                    return false;
                }

                if (! method_exists($widgetClass, 'settingsKey')) {
                    return true;
                }

                $settingsKey = $widgetClass::settingsKey();

                if ($this->isHomeDashboard() && is_string($settingsKey) && is_array($widgetSwitches) && ($widgetSwitches[$settingsKey] ?? true) === false) {
                    return false;
                }

                return ! is_string($settingsKey)
                    || $settingsKey === ''
                    || $settings->isWidgetEnabled($settingsKey);
            })
            ->values()
            ->all());
    }

    private function upgradeAction(): ?Action
    {
        if (! UpgradePage::canAccess()) {
            return null;
        }

        $badge = UpgradePage::getNavigationBadge();

        if ($badge === null || $badge === '') {
            return null;
        }

        return Action::make('openUpgrade')
            ->label(__('capell-admin::button.review_upgrades'))
            ->icon(Heroicon::OutlinedCloudArrowUp)
            ->color(UpgradePage::getNavigationBadgeColor() ?? 'warning')
            ->badge($badge)
            ->url(UpgradePage::getUrl());
    }
}
