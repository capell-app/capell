<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Pages;

use Capell\Admin\Actions\Pages\BuildPageListingQueryAction;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\ReportHomeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\Page\NewPageAction;
use Capell\Admin\Filament\Concerns\ApplySearchRelationsTable;
use Capell\Admin\Filament\Concerns\HasImportExportHeaderActions;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\HasSiteTableFilterTabs;
use Capell\Admin\Filament\Concerns\Validate\PageValidation;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Pages\Reports\AbstractReportPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Widgets\ListPageAlertsWidget;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

class ListPages extends ListRecords implements HasPageResource, ValidatesDelete
{
    use ApplySearchRelationsTable;
    use ExposesTableToWidgets {
        getWidgetData as private tableStateForWidgets;
    }
    use HasImportExportHeaderActions;
    use HasPrimaryHeaderAction;
    use HasSiteTableFilterTabs;
    use PageValidation;

    protected string $siteRelation = 'pages';

    /** @return class-string<PageResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<PageResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    /** @return Builder<Page> */
    public function getFilteredTableQuery(): Builder
    {
        $query = parent::getFilteredTableQuery();

        if (! $query instanceof Builder) {
            $query = SiteAccess::current()->query(Page::class);
        }

        return BuildPageListingQueryAction::run(
            $query,
            $this->getTableFilterState('filter')['language_id'] ?? null,
        );
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::hints.pages_list');
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return ['default' => 1];
    }

    /**
     * The search, sort, filters, tab and page of the list, for widgets that follow it. Such a
     * widget needs every one of them on each change, so leaving one out breaks the whole list.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function getWidgetData(): array
    {
        return [...$this->tableStateForWidgets(), 'resource' => static::getResource(), 'chosenSiteId' => $this->chosenSiteId()];
    }

    /** The one site this list shows, by its tab or its filter, or null while it shows every site. */
    public function chosenSiteId(): ?int
    {
        $site = is_numeric($this->activeTab) ? $this->activeTab : ($this->getTableFilterState('site_id')['value'] ?? null);

        return is_numeric($site) && (int) $site > 0 ? (int) $site : null;
    }

    protected function shouldCacheSiteTableFilterTabs(): bool
    {
        return false;
    }

    /**
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    protected function modifySiteTableFilterTabsQuery(Builder $query): Builder
    {
        return $query;
    }

    /** @param Builder<Page> $query */
    protected function modifySiteTabRelationCountQuery(Builder $query, Model $related): void
    {
        $systemPages = $this->getTableFilterState('system_pages')['value'] ?? null;
        if ($systemPages !== null) {
            $systemPages = (bool) $systemPages;
        }

        // Count with the listing resource's own blueprint constraint, so a
        // subclass such as Articles shows how many articles each site has,
        // not how many pages.
        $resource = static::getResource();

        $query->whereHas(
            'blueprint',
            function (BuilderContract $query) use ($resource, $systemPages): void {
                $resource::applyTypeAdminResourceConstraint(
                    $query,
                    $systemPages,
                );
            },
        );
    }

    /** Setup alerts first, then the row of tiles, then panels other packages add. Nothing is folded away. */
    #[Override]
    protected function getHeaderWidgets(): array
    {
        $resource = static::getResource();
        $widgets = $resource::getWidgets();
        $alerts = array_filter($widgets, static fn (string $widget): bool => is_a($widget, ListPageAlertsWidget::class, true));

        return [...array_values($alerts), ...ListKit::headerWidgets($resource), ...array_values(array_diff($widgets, $alerts))];
    }

    #[Override]
    protected function getActions(): array
    {
        // New page is the one primary action; Import and whatever packages contribute (Sitemap,
        // Create with AI) sit behind the More actions menu.
        return $this->primaryWithImportInOverflow(
            $this->newPageAction(),
            [...resolve(AdminSchemaExtensionPipeline::class)->resourceHeaderActions(static::class), ...$this->pageReportActions()],
        );
    }

    protected function getSearchRelationColumns(): array
    {
        return [
            'translations' => [
                'content',
                'title',
                'meta->label',
                'meta->title',
                'meta->slug',
                'meta->summary',
            ],
            'pageUrls' => ['url'],
        ];
    }

    protected function hasNoSitesFilterTab(): bool
    {
        return false;
    }

    /**
     * Reports about pages (readiness, accessibility) are opened from here, since
     * the sidebar has no separate reports destination.
     *
     * @return list<Action>
     */
    private function pageReportActions(): array
    {
        return array_map(
            static function (ReportDefinitionData $report): Action {
                /** @var class-string<AbstractReportPage> $page */
                $page = $report->pageClass;

                return Action::make('report_' . str_replace('.', '_', $report->key))
                    ->label($report->resolvedLabel())
                    ->icon('heroicon-o-clipboard-document-check')
                    ->url($page::getUrl());
            },
            CapellAdmin::getReportsForHome(ReportHomeEnum::Pages),
        );
    }

    private function newPageAction(): NewPageAction
    {
        return NewPageAction::make()
            ->pageResource(static::getResource())
            ->siteIdUsing($this->chosenSiteId(...))
            ->languageIdUsing(fn (): mixed => $this->getTableFilterState('filter')['language_id'] ?? null);
    }
}
