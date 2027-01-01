<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages;

use BackedEnum;
use Capell\Admin\Actions\Pages\BuildPageLayoutOptionsQueryAction;
use Capell\Admin\Actions\Pages\BuildPageRelationshipCountsAction;
use Capell\Admin\Actions\Pages\ResolvePageAvailabilityStateAction;
use Capell\Admin\Actions\Pages\ScopePagesNeedingAttentionAction;
use Capell\Admin\Actions\ScopePageRestoreVisibilityAction;
use Capell\Admin\Contracts\Extenders\PageResourcePageExtender;
use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\RecordStateData;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\PageAttentionEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\Concerns\Validate\PageValidation;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Filament\Resources\Pages\Schemas\PageForm;
use Capell\Admin\Filament\Resources\Pages\Tables\PagesTable;
use Capell\Admin\Filament\Resources\Pages\Widgets\ListPageAlertsWidget;
use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Admin\Policies\PagePolicy;
use Capell\Admin\Support\DatabaseUrlExpression;
use Capell\Admin\Support\Pages\PageAddressReasons;
use Capell\Admin\Support\Search\AppliesNameSearchRelevance;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\GetNameFromTranslationsAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\BlueprintGroupEnum;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Closure;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Override;
use UnitEnum;

class PageResource extends SiteScopedResource implements DeclaresListKit, ValidatesDelete
{
    use AppliesNameSearchRelevance;
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;
    use PageValidation;

    protected static string $adminResourceName = 'default';

    protected static ?int $navigationSort = -80;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = true;

    protected static string $tableConfigurator = PagesTable::class;

    protected static string $formConfigurator = PageForm::class;

    /** @return class-string<PagePolicy> */
    public static function getPolicy(): ?string
    {
        return PagePolicy::class;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ListKit::collapsibleFilters(static::configuredTable($table, ConfiguratorTypeEnum::Page))
            ->extraAttributes(['data-tour-id' => 'welcome-tour-pages'], merge: true);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $query = static::whereType(
            parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]),
            static::applyBaseTypeAdminResourceConstraint(...),
        );

        foreach (app()->tagged(PageTableExtender::TAG) as $extender) {
            if ($extender instanceof PageTableExtender) {
                $query = $extender->modifyQuery($query);
            }
        }

        return ScopePageRestoreVisibilityAction::run($query);
    }

    /** A page whose type is deleted cannot be edited; it is restored from the list, which brings its type back too. */
    #[Override]
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->whereHas('blueprint');
    }

    /**
     * Limits pages by their type. A deleted page still counts when its type was deleted after it, so the list can
     * restore both. A package's own page-like records keep to types that are not deleted, because their restore
     * does not bring a type back.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(BuilderContract): void  $constraint
     * @return Builder<TModel>
     */
    public static function whereType(Builder $query, Closure $constraint): Builder
    {
        if (! $query->getModel() instanceof Page) {
            return $query->whereHas('blueprint', $constraint);
        }

        return $query->whereHas('blueprint', static function (BuilderContract $type) use ($query, $constraint): void {
            $type->withTrashed()->where(static fn (Builder $either): Builder => $either
                ->whereNull($either->qualifyColumn('deleted_at'))
                ->orWhereNotNull($query->qualifyColumn('deleted_at')));
            $constraint($type);
        });
    }

    /**
     * The pages the list shows by default: not deleted, and without system pages on the
     * main Pages list.
     *
     * @return Builder<Page>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<Page> $query */
        $query = static::getEloquentQuery()
            ->withoutGlobalScope(ScopePageRestoreVisibilityAction::class)
            ->setEagerLoads([]);

        return $query
            ->whereNull($query->qualifyColumn('deleted_at'))
            ->whereHas('site', static fn (BuilderContract $site): BuilderContract => $site->withTrashed())
            ->whereHas('blueprint', static function (BuilderContract $blueprint): void {
                static::applyTypeAdminResourceConstraint($blueprint);
            });
    }

    #[Override]
    public static function listKitTiles(): array
    {
        return [
            self::publishStatusTile(PublishVisibilityStateEnum::published, (string) __('capell-admin::table.page_status_published'), 'heroicon-o-globe-alt', 'success'),
            self::publishStatusTile(PublishVisibilityStateEnum::draft, (string) __('capell-admin::table.page_status_draft'), 'heroicon-o-pencil-square', 'warning'),
            self::publishStatusTile(PublishVisibilityStateEnum::scheduled, (string) __('capell-admin::table.page_status_scheduled'), 'heroicon-o-calendar', 'info'),
            ListKitTile::make('needs_attention')
                ->label(__('capell-admin::table.page_needs_attention'))
                ->description(__('capell-admin::table.page_needs_attention_hint'))
                ->icon('heroicon-o-exclamation-triangle')
                ->color('warning')
                ->query(static fn (Builder $query): Builder => ScopePagesNeedingAttentionAction::run($query, PageAttentionEnum::cases()))
                ->filters(['needs_attention' => ['values' => PageAttentionEnum::values()]]),
        ];
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    public static function hasPageHierarchy(): bool
    {
        return static::getModel()::hasPageHierarchy();
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'translations.title', 'translations.meta->slug', 'pageUrls.url'];
    }

    #[Override]
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        // The result detail reads `title` in the site's default language from the loaded
        // translations; an unconstrained `translation` returned an arbitrary language.
        // The time zone of the dates comes from `uuid` and `admin` of the site.
        $query = parent::getGlobalSearchEloquentQuery()
            ->with([
                'site:id,uuid,name,default,language_id,admin',
                'translations',
                'blueprint',
                'layout',
                'pageUrls',
            ])
            ->withCount('pageUrls')
            // A package's pages, such as events, may have no parent or children.
            ->when(static::hasPageHierarchy(), fn (Builder $query): Builder => $query
                ->with('ancestors')
                ->withCount(['children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query)]));

        return PageAddressReasons::readWith($query);
    }

    /** A result opens where a click on the page in the list does. */
    #[Override]
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return $record instanceof Page && static::canEdit($record)
            ? GetEditPageResourceUrlAction::run($record)
            : parent::getGlobalSearchResultUrl($record);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $record
     * @return array<int, Htmlable|string>
     */
    #[Override]
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $details = [];

        $title = $record->title;

        if (is_string($title) && $title !== '' && $title !== $record->name) {
            $details[] = $title;
        }

        $breadcrumb = self::buildGlobalSearchBreadcrumbs($record);

        if ($breadcrumb instanceof HtmlString) {
            $details[] = $breadcrumb;
        }

        // Plain text: Filament escapes string details, and the result is already a link, so badge markup showed as code.
        $summary = [];

        foreach ([ResolvePageAvailabilityStateAction::run($record)->state(), self::globalSearchPublishState($record)] as $state) {
            if ($state instanceof RecordStateData) {
                $summary[] = $state->shortLabel ?? $state->label;
            }
        }

        foreach (BuildPageRelationshipCountsAction::run($record)->counts() as $relationship) {
            if ($relationship->count > 0) {
                $summary[] = $relationship->label . ': ' . $relationship->count;
            }
        }

        $details[] = implode(' · ', $summary);

        return $details;
    }

    /**
     * @return class-string<Page>
     */
    #[Override]
    public static function getModel(): string
    {
        return Page::class;
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedGlobeAlt;
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::GlobeAlt;
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Website;
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.page');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.pages');
    }

    #[Override]
    public static function getPages(): array
    {
        $pages = [
            'index' => ListPages::route('/'),
            'create' => CreatePage::route('/create'),
            'edit' => EditPage::route('/{record}/edit'),
        ];

        foreach (app()->tagged(PageResourcePageExtender::TAG) as $extender) {
            /** @var PageResourcePageExtender $extender */
            $pages = array_merge($pages, $extender->getPages());
        }

        return $pages;
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-admin::model_labels.pages');
    }

    #[Override]
    public static function getRelations(): array
    {
        // Versions and activity share the History drawer opened from the
        // publish panel, web addresses live in the SEO settings tab, and
        // Sub-pages is a section below the page's content, so the editor
        // lists only managers extensions add.
        return [];
    }

    public static function getResourceName(): string
    {
        return strtolower(static::$adminResourceName);
    }

    #[Override]
    public static function getWidgets(): array
    {
        /** @var list<class-string<Widget>> $widgets */
        $widgets = [ListPageAlertsWidget::class];

        foreach (app()->tagged(PageResourceWidgetExtender::TAG) as $extender) {
            if (! $extender instanceof PageResourceWidgetExtender) {
                continue;
            }

            foreach ($extender->getWidgets() as $widget) {
                if (is_string($widget) && is_subclass_of($widget, Widget::class)) {
                    $widgets[] = $widget;
                }
            }
        }

        return $widgets;
    }

    /** @param Builder<Page> $query */
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        parent::modifyGlobalSearchQuery($query, $search);

        $query->withWhereHas(
            'blueprint',
            function (BuilderContract $query): void {
                static::applyTypeAdminResourceConstraint($query);
            },
        );

        static::applyNameSearchRelevance($query, $search);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $formData
     */
    public static function mutateFormDataBeforeCreate(array &$data, array $formData = []): void
    {
        $siteId = $data['site_id'] ?? null;

        /** @var class-string<Site> $model */
        $model = Site::class;

        $site = is_numeric($siteId) ? SiteAccess::current()->query($model)->find($siteId) : null;
        if (! $site instanceof Site) {
            $site = SiteAccess::current()->query($model)->default()->first();
        }

        if ($site === null) {
            return;
        }

        if (! array_key_exists('site_id', $data) || $data['site_id'] === '') {
            $data['site_id'] = $site->id;
        }

        if (! array_key_exists('layout_id', $data) || $data['layout_id'] === '') {
            $data['layout_id'] = BuildPageLayoutOptionsQueryAction::run($site->id)->default()->value('id');
        }

        if (! array_key_exists('blueprint_id', $data) || $data['blueprint_id'] === '') {
            $group = static::getResourceName();

            $typeId = Page::getDefaultType($group)?->getKey();

            if ($typeId !== null) {
                $data['blueprint_id'] = $typeId;
            }
        }

        $hasName = isset($data['name']) && $data['name'] !== '';
        $hasTranslations = isset($formData['translations']) && is_array($formData['translations']) && $formData['translations'] !== [];
        if (! $hasName && $hasTranslations) {
            $data['name'] = GetNameFromTranslationsAction::run(collect($formData['translations']), $site);
        }
    }

    public static function applyTypeAdminResourceConstraint(BuilderContract $query, ?bool $systemPages = null): void
    {
        static::applyBaseTypeAdminResourceConstraint($query);

        if (static::getResourceName() !== 'default') {
            return;
        }

        if ($systemPages === true) {
            return;
        }

        if ($systemPages === false) {
            $query->where('group', BlueprintGroupEnum::System->value);

            return;
        }

        $query->where(
            fn (Builder $query) => $query
                ->where($query->qualifyColumn('group'), '!=', BlueprintGroupEnum::System->value)
                ->orWhereNull($query->qualifyColumn('group')),
        );
    }

    public static function applyBaseTypeAdminResourceConstraint(BuilderContract $query): void
    {
        $query->where('type', BlueprintSubjectEnum::Page->getKey());

        if (static::getResourceName() !== 'default') {
            $query->adminResource(static::getResourceName());
        }
    }

    /** @param Builder<Page> $query */
    #[Override]
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        $query->where(function (Builder $query) use ($search): void {
            parent::applyGlobalSearchAttributeConstraints($query, $search);

            if (Str::contains($search, ['http://', 'https://'])) {
                static::applyGlobalSearchUrlConstraint($query, Str::after($search, '//'));
            }
        });
    }

    /** @param Builder<Page> $query */
    protected static function applyGlobalSearchUrlConstraint(Builder $query, string $search): void
    {
        $query->orWhereHas(
            'pageUrl',
            fn (BuilderContract $query): BuilderContract => $query->whereLike('url', sprintf('%%%s%%', $search))
                ->orWhereHas(
                    'site',
                    fn (BuilderContract $query): BuilderContract => $query->whereHas(
                        'siteDomain',
                        fn (BuilderContract $query): BuilderContract => static::applyGlobalSearchFullUrlConstraint($query, $search),
                    ),
                ),
        );
    }

    protected static function applyGlobalSearchFullUrlConstraint(BuilderContract $query, string $search): BuilderContract
    {
        $url = DatabaseUrlExpression::withoutScheme(
            $query,
            parse_url((string) config('app.url'), PHP_URL_HOST),
        );

        $query->whereColumn(TableName::resolve('site_domains') . '.language_id', TableName::resolve('page_urls') . '.language_id');

        $url->applyWhereLike($query->getQuery(), sprintf('%%%s%%', $search));

        return $query;
    }

    private static function publishStatusTile(PublishVisibilityStateEnum $state, string $label, string $icon, string $color): ListKitTile
    {
        return ListKitTile::make($state->value)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->query(static function (Builder $query) use ($state): Builder {
                /** @var Builder<Page> $pages */
                $pages = $query;

                /** @var Builder<Model> $narrowed */
                $narrowed = match ($state) {
                    PublishVisibilityStateEnum::draft => $pages->draft(),
                    PublishVisibilityStateEnum::scheduled => $pages->scheduled(),
                    default => $pages->published(),
                };

                return $narrowed;
            })
            ->filters(['publish_status' => ['value' => $state->value]]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $page
     */
    private static function globalSearchPublishState(Model&Pageable&Publishable $page): RecordStateData
    {
        $status = resolve(PageTableStatusResolver::class)->resolve($page);

        return new RecordStateData(
            key: 'publish_status',
            label: $status->label,
            shortLabel: $status->shortLabel,
            description: $status->tooltip,
            color: $status->color,
            icon: $status->icon,
            priority: 20,
            isExceptional: $page->publishVisibilityState() !== PublishVisibilityStateEnum::published,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>  $record
     */
    private static function buildGlobalSearchBreadcrumbs(Model&Pageable $record): ?HtmlString
    {
        $breadcrumbs = [];

        if (! $record->site->default) {
            $breadcrumbs[] = e($record->site->name);
        }

        if ($record::hasPageHierarchy() && $record->ancestors->isNotEmpty()) {
            $breadcrumbs[] = $record->ancestors
                ->pluck('name')
                ->map(fn (string $name): string => e($name))
                ->implode(' &raquo; ');
        }

        if (filled($breadcrumbs)) {
            return new HtmlString(implode(' &raquo; ', $breadcrumbs));
        }

        return null;
    }
}
