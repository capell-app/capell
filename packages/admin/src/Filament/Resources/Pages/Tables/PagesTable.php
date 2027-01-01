<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Tables;

use Capell\Admin\Actions\Blueprints\UpdateBlueprintAction;
use Capell\Admin\Actions\Pages\BuildPageDeletionImpactAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Actions\Pages\ScopePagesNeedingAttentionAction;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\FilamentColorEnum;
use Capell\Admin\Enums\PageAttentionEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\EditRelatedAction;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Actions\ForceDeleteBulkAction;
use Capell\Admin\Filament\Actions\Page\NewPageAction;
use Capell\Admin\Filament\Actions\RestorePageAction;
use Capell\Admin\Filament\Actions\RestorePageBulkAction;
use Capell\Admin\Filament\Actions\Table\ReplicatePageAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Actions\VisitUrlAction;
use Capell\Admin\Filament\Components\Tables\Columns\BlueprintColumn;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\LanguagesColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageAvailabilityColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PagePublishStatusColumn;
use Capell\Admin\Filament\Components\Tables\Columns\Page\PageSummaryColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Components\Tables\Filters\DateFilter;
use Capell\Admin\Filament\Contracts\HasPageResource;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkMovePagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkPublishPagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkRevertToDraftBulkAction;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkSchedulePagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Actions\ExportPagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Blueprints\BlueprintFormHeading;
use Capell\Admin\Support\DatabaseUrlExpression;
use Capell\Admin\Support\Loader\SiteLoader;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\Pages\PageAddressReasons;
use Capell\Admin\Support\Pages\VisitorAccess;
use Capell\Admin\Support\PageUrlPresenter;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\PageDeletedAction;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page as PageModel;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\RequestReadMemo;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Livewire\Component;
use LogicException;
use Override;

/**
 * @template TLivewire of Component
 */
class PagesTable implements TableConfigurator
{
    #[Override]
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->modifyQueryUsing(self::getTableQuery(...))
            ->defaultSort('updated_at', 'desc')
            ->columns(static::getTableColumns())
            ->filters(static::getTableFilters())
            ->filtersFormColumns([
                'sm' => 2,
                'lg' => 3,
            ])
            ->filtersFormSchema(static::getFiltersFormSchema(...))
            ->columnManagerColumns(3)
            ->recordClasses(self::recordClasses(...))
            // On a phone capell-admin.css keeps the menu of each row in sight, and a tap on the row edits the page.
            ->extraAttributes(['class' => 'capell-pages-table'], merge: true)
            ->recordActions([
                RestorePageAction::make(),
                EditAction::make()->url(self::getJourneyRecordUrl(...))->hidden(self::hasDeletedType(...))
                    ->extraAttributes(['class' => 'capell-row-action-wide']),
                Action::make('visual-editor')
                    ->label(__('capell-admin::button.visual_editor'))
                    ->icon('heroicon-o-window')
                    ->url(self::getVisualEditorUrl(...))
                    ->extraAttributes(['class' => 'capell-row-action-wide'])
                    ->visible(static fn (PageModel $record): bool => self::getVisualEditorUrl($record) !== null),
                ActionGroup::make([
                    Action::make('visual-editor-in-menu')
                        ->label(__('capell-admin::button.visual_editor'))
                        ->icon('heroicon-o-window')
                        ->url(self::getVisualEditorUrl(...))
                        ->extraAttributes(['class' => 'capell-row-action-narrow'])
                        ->visible(static fn (PageModel $record): bool => self::getVisualEditorUrl($record) !== null),
                    VisitUrlAction::make(),
                    Action::make('edit-layout')
                        ->label(__('capell-admin::button.edit_layout'))
                        ->icon('heroicon-o-rectangle-group')
                        ->url(self::getLayoutRecordUrl(...))
                        ->hidden(fn (PageModel $record): bool => self::getLayoutRecordUrl($record) === null),
                    EditRelatedAction::make('edit-blueprint')
                        ->related(static fn (PageModel $record): mixed => $record->getRelationValue('blueprint'))
                        ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::Blueprint->permission('update')))
                        ->schema(fn (Schema $schema, PageModel $record): Schema => BlueprintResource::form($schema->record($record->blueprint)))
                        ->fillForm(function (PageModel $record): array {
                            $data = $record->blueprint->attributesToArray();
                            $data['type'] = $record->blueprint->getRawOriginal('type');

                            return $data;
                        })
                        ->modalWidth(Width::ScreenLarge)
                        ->slideOver()
                        ->hidden(fn (PageModel $record): bool => ! $record->blueprint instanceof Blueprint || $record->blueprint->trashed())
                        ->modalHeading(fn (PageModel $record): string => BlueprintFormHeading::edit($record->blueprint))
                        ->action(function (PageModel $record, array $data): void {
                            $blueprint = $record->blueprint;

                            UpdateBlueprintAction::run($blueprint, $data);
                        }),
                    NewPageAction::make('addSubPage')
                        ->pageResource(self::pageResourceOf($table))
                        ->languageIdUsing(fn (HasTable $livewire): mixed => $livewire->getTableFilterState('filter')['language_id'] ?? null)
                        ->underRecord(),
                    ReplicatePageAction::make(),
                    DeleteAction::make()
                        ->modalContent(fn (PageModel $record): Factory|View => view('capell-admin::components.record-deletion-impact', [
                            'impact' => BuildPageDeletionImpactAction::run($record),
                        ]))
                        ->before(self::beforeRecordDelete(...))
                        ->after(self::afterRecordDeleted(...))
                        ->successNotification(DeletedRecordsMessage::afterOne(...)),
                    ForceDeleteAction::make(),
                ])
                    ->color('gray'),
            ])
            ->toolbarActions([
                ExportPagesBulkAction::make(),
                BulkPublishPagesBulkAction::make(),
                BulkSchedulePagesBulkAction::make(),
                BulkRevertToDraftBulkAction::make(),
                BulkMovePagesBulkAction::make(),
                ...static::getExtenderBulkActions(),
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->modalContent(fn (EloquentCollection|Collection|LazyCollection $records): Factory|View => view('capell-admin::components.record-deletion-impact', [
                        'impact' => resolve(BuildPageDeletionImpactAction::class)->handleMany($records),
                    ]))
                    ->before(self::beforeBulkDelete(...))
                    ->after(self::afterBulkDelete(...))
                    ->successNotification(DeletedRecordsMessage::afterSeveral(...))
                    ->failureNotification(DeletedRecordsMessage::afterSeveral(...)),
                RestorePageBulkAction::make(),
                ForceDeleteBulkAction::make()
                    ->authorizeIndividualRecords('forceDelete')
                    ->after(self::afterBulkDelete(...)),
            ])
            ->emptyStateHeading(self::getEmptyStateHeading(...))
            ->recordUrl(self::getJourneyRecordUrl(...));
    }

    /**
     * Base (core) filters definition for the Pages table.
     * Public to allow composition (e.g., other configurators can merge these with their own filters).
     *
     * @return list<BaseFilter>
     */
    public static function getBaseTableFilters(): array
    {
        return [
            Filter::make('owned_drafts')
                ->label(__('capell-admin::dashboard.work_first_owned_drafts'))
                ->query(self::applyOwnedDraftsFilter(...)),

            SelectFilter::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->default(self::currentSiteFilterDefault(...))
                ->searchable()
                ->relationship(
                    name: 'site',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applySiteFilterQuery(...),
                )
                ->hidden(self::hasOneSite(...)),

            SelectFilter::make('blueprint_id')
                ->label(__('capell-admin::form.page_type'))
                ->searchable()
                ->relationship(
                    name: 'blueprint',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applyBlueprintFilterQuery(...),
                ),

            SelectFilter::make('layout_id')
                ->label(__('capell-admin::form.layout'))
                ->searchable()
                ->relationship(
                    name: 'layout',
                    titleAttribute: 'name',
                    modifyQueryUsing: self::applyLayoutFilterQuery(...),
                ),

            Filter::make('filter')
                ->schema([
                    Select::make('language_id')
                        ->label(__('capell-admin::table.language'))
                        ->searchable()
                        ->options(self::getLanguageOptions(...))
                        ->getSearchResultsUsing(self::getLanguageSearchResults(...)),
                ])
                ->query(self::applyFilterQuery(...))
                ->indicateUsing(self::indicateFilter(...))
                ->hidden(self::hasOneLanguagePerSite(...)),

            SelectFilter::make('missing_translation')
                ->label(__('capell-admin::filter.missing_translation'))
                ->searchable()
                ->options(self::getLanguageOptions(...))
                ->getSearchResultsUsing(self::getLanguageSearchResults(...))
                ->query(self::applyMissingTranslationFilterQuery(...))
                ->indicateUsing(self::indicateMissingTranslationFilter(...))
                ->hidden(self::hasOneLanguagePerSite(...)),

            DateFilter::make('visible_from')
                ->label(__('capell-admin::form.publish_date')),

            SelectFilter::make('publish_status')
                ->label(__('capell-admin::table.publish_status'))
                ->native(false)
                ->options(self::getPublishStatusFilterOptions())
                ->query(self::applyPublishStatusFilterQuery(...)),

            SelectFilter::make('needs_attention')
                ->label(__('capell-admin::table.page_needs_attention'))
                ->multiple()
                ->options(PageAttentionEnum::options())
                ->query(self::applyNeedsAttentionFilterQuery(...)),

            SelectFilter::make('availability')
                ->label(__('capell-admin::table.page_availability'))
                ->native(false)
                ->options([
                    'no_active_url' => __('capell-admin::table.page_availability_no_active_url'),
                    'some_urls_disabled' => __('capell-admin::table.page_availability_filter_some_off'),
                ])
                ->query(self::applyAvailabilityFilterQuery(...))
                ->indicateUsing(self::indicateAvailabilityFilter(...)),

            TrashedFilter::make()
                ->native(false),

            TernaryFilter::make('system_pages')
                ->label(__('capell-admin::form.system_pages'))
                ->trueLabel(__('capell-admin::generic.core_pages_all'))
                ->falseLabel(__('capell-admin::generic.core_pages_only'))
                ->placeholder(__('capell-admin::generic.core_pages_hide'))
                ->visible(self::shouldShowSystemPagesFilter(...))
                ->query(self::applySystemPagesFilterQuery(...))
                ->indicateUsing(self::indicateSystemPagesFilter(...)),
        ];
    }

    /**
     * Built-in Page columns are registered as one first-party stable-zone
     * contribution so package columns can be positioned relative to them.
     * Legacy PageTableExtender columns remain supported after this pipeline.
     *
     * @return list<Column>
     */
    public static function defaultTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            PageSummaryColumn::make('name')
                ->wrap()
                ->sortable()
                ->searchable(query: self::applyNameSearch(...))
                ->toggleable(),
            PageAvailabilityColumn::make('availability')
                ->toggleable(isToggledHiddenByDefault: true),
            PagePublishStatusColumn::make('publish_status')
                ->hidden(self::showsOnlyDeleted(...)),
            DateColumn::make('updated_at')
                ->hidden(self::showsOnlyDeleted(...)),
            TextColumn::make('translation.title')
                ->label(__('capell-admin::table.title'))
                ->state(static fn (PageModel $record): ?string => $record->title)
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('parent.name')
                ->label(__('capell-admin::table.parent'))
                ->sortable(query: self::applyParentSort(...))
                ->limit(60)
                ->toggleable(isToggledHiddenByDefault: true)
                ->url(self::getParentRecordUrl(...)),
            SiteColumn::make('site.name')
                ->color(FilamentColorEnum::LightGray->value)
                ->hidden(self::shouldHideSiteColumn(...)),
            TextColumn::make('url')
                ->label(__('capell-admin::table.url'))
                ->color('primary')
                ->disabledClick()
                ->html()
                ->searchable(query: self::applyUrlSearch(...))
                ->getStateUsing(self::getUrlColumnState(...))
                ->toggleable(isToggledHiddenByDefault: true),
            // On from the start where a site has a second language, so its owner finds what is missing.
            LanguagesColumn::make('translations.language')
                ->hidden(self::hasOneLanguagePerSite(...))
                ->toggleable(),
            TextColumn::make('layout.name')
                ->label(__('capell-admin::table.layout'))
                ->sortable()
                ->limit(30)
                ->size('sm')
                ->color(FilamentColorEnum::LightGray->value)
                ->toggleable(isToggledHiddenByDefault: true)
                ->url(self::getLayoutRecordUrl(...))
                ->width(0),
            BlueprintColumn::make('blueprint.name')
                ->label(__('capell-admin::table.page_type'))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('children_count')
                ->label(__('capell-admin::table.total_children'))
                ->alignCenter()
                ->numeric()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('creator.name')
                ->label(__('capell-admin::table.created_by'))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('editor.name')
                ->label(__('capell-admin::table.updated_by'))
                ->toggleable(isToggledHiddenByDefault: true),
            DateColumn::make('created_at'),
            DateColumn::make('deleted_at'),
        ];
    }

    /** Language choices stay hidden until a site has a second language, so a link cannot ask this list for one. */
    public static function hasOneLanguagePerSite(): bool
    {
        return RequestReadMemo::remember(
            __METHOD__ . '|' . auth()->id(),
            static fn (): bool => ! SiteAccess::current()->query(Site::class)->has('languages', '>', 1)->exists(),
        );
    }

    /** Site choices stay hidden until there is a second site. */
    public static function hasOneSite(): bool
    {
        return self::totalSites() <= 1;
    }

    /** An account with no assigned site sees no records at all; say why instead of offering to create the first one. */
    protected static function hasNoAssignedSite(): bool
    {
        return SiteAccess::current()->allowedSiteIds() === [];
    }

    /**
     * A search or filter that hides every page is handled by the shared empty state,
     * which offers to clear it; this heading covers an editor with no site and an empty site.
     */
    protected static function getEmptyStateHeading(): string
    {
        return self::hasNoAssignedSite()
            ? __('capell-admin::generic.no_site_assigned')
            : __('capell-admin::generic.no_pages_yet');
    }

    protected static function recordClasses(PageModel $record): ?string
    {
        return $record->deleted_at !== null ? 'table-row-warning' : null;
    }

    protected static function beforeRecordDelete(HasTable&ValidatesDelete $livewire, DeleteAction $action, PageModel $record): void
    {
        if (! $livewire->validateDelete($record)) {
            $action->cancel();
        }
    }

    protected static function afterRecordDeleted(PageModel $record): void
    {
        PageDeletedAction::run($record);
    }

    /**
     * @param  EloquentCollection<int, PageModel>|Collection<int, PageModel>|LazyCollection<int, PageModel>  $records
     */
    protected static function beforeBulkDelete(HasTable&ValidatesDelete $livewire, DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void
    {
        $records->each(function (PageModel $record) use ($livewire, $action): void {
            if (! $livewire->validateDelete($record)) {
                $action->cancel();
            }
        });
    }

    /**
     * @param  Collection<int, PageModel>  $records
     */
    protected static function afterBulkDelete(Collection $records): void
    {
        $records->each(self::afterRecordDeleted(...));
    }

    /** A click on a page always opens its details. */
    protected static function getRecordUrl(PageModel $record): ?string
    {
        return GetEditPageResourceUrlAction::run($record);
    }

    /**
     * @param  Builder<Site>  $query
     * @return Builder<Site>
     */
    protected static function applySiteFilterQuery(Builder $query): Builder
    {
        return SiteAccess::current()->scope($query, 'id')->ordered();
    }

    /** Every row then says "Deleted", so the date it was deleted and its Restore button get the room, on a phone above all. */
    protected static function showsOnlyDeleted(HasTable $livewire): bool
    {
        $value = $livewire->getTableFilterState('trashed')['value'] ?? null;

        return filled($value) && ! (bool) $value;
    }

    /**
     * The filter never offers "deleted" — the dedicated TrashedFilter owns
     * that axis — so only the four date-derived states appear as options.
     *
     * @return array<string, string>
     */
    protected static function getPublishStatusFilterOptions(): array
    {
        return [
            PublishVisibilityStateEnum::published->value => __('capell-admin::table.page_status_published'),
            PublishVisibilityStateEnum::draft->value => __('capell-admin::table.page_status_draft'),
            PublishVisibilityStateEnum::scheduled->value => __('capell-admin::table.page_status_scheduled'),
            PublishVisibilityStateEnum::expired->value => __('capell-admin::table.page_status_expired'),
        ];
    }

    /**
     * @param  Builder<PageModel>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<PageModel>
     */
    protected static function applyPublishStatusFilterQuery(Builder $query, array $data): Builder
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;
        if ($value === null || $value === '') {
            return $query;
        }

        return match (PublishVisibilityStateEnum::tryFrom($value)) {
            PublishVisibilityStateEnum::draft => $query->draft(),
            PublishVisibilityStateEnum::scheduled => $query->scheduled(),
            PublishVisibilityStateEnum::expired => $query->expired(),
            PublishVisibilityStateEnum::published => $query->published(),
            default => $query,
        };
    }

    /**
     * @param  Builder<PageModel>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<PageModel>
     */
    protected static function applyNeedsAttentionFilterQuery(Builder $query, array $data): Builder
    {
        $values = is_array($data['values'] ?? null) ? $data['values'] : [];

        return ScopePagesNeedingAttentionAction::run($query, ScopePagesNeedingAttentionAction::reasons($values));
    }

    /**
     * @param  Builder<PageModel>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<PageModel>
     */
    protected static function applyAvailabilityFilterQuery(Builder $query, array $data): Builder
    {
        $value = is_string($data['value'] ?? null) ? $data['value'] : null;

        return match ($value) {
            'no_active_url' => $query->whereDoesntHave(
                'pageUrls',
                fn (BuilderContract $query): BuilderContract => $query->where('status', true),
            ),
            'some_urls_disabled' => $query
                ->whereHas('pageUrls', fn (BuilderContract $query): BuilderContract => $query->where('status', true))
                ->whereHas('pageUrls', fn (BuilderContract $query): BuilderContract => $query->where('status', false)),
            default => $query,
        };
    }

    /** @param array<string, mixed> $data */
    protected static function indicateAvailabilityFilter(array $data): ?string
    {
        return match ($data['value'] ?? null) {
            'no_active_url' => (string) __('capell-admin::table.page_availability_no_active_url'),
            'some_urls_disabled' => (string) __('capell-admin::table.page_availability_filter_some_off'),
            default => null,
        };
    }

    /**
     * @param  Builder<Blueprint>  $query
     * @return Builder<Blueprint>
     */
    protected static function applyBlueprintFilterQuery(Builder $query, ResourcePage|HasPageResource $livewire): Builder
    {
        return $query->enabled()
            ->pageType()
            ->adminResource($livewire::getResource()::getResourceName());
    }

    /**
     * @param  Builder<Layout>  $query
     * @return Builder<Layout>
     */
    protected static function applyLayoutFilterQuery(Builder $query): Builder
    {
        return $query
            ->whereIn($query->qualifyColumn($query->getModel()->getKeyName()), LayoutResource::getEloquentQuery()->select('id'))
            ->enabled()
            ->ordered();
    }

    /**
     * @return array<int, string>
     */
    protected static function getLanguageOptions(HasTable $livewire): array
    {
        if (! $livewire->isTableLoaded()) {
            return [];
        }

        return self::getLanguageSearchResults($livewire);
    }

    /** @param Builder<PageModel> $query */
    protected static function applyOwnedDraftsFilter(Builder $query): void
    {
        $query->draft()->where('created_by', auth()->id() ?? -1);
    }

    /**
     * @param  Builder<PageModel>  $query
     * @param  array<string, mixed>  $data
     */
    protected static function applyFilterQuery(Builder $query, array $data): void
    {
        $languageId = $data['language_id'] ?? null;
        if ($languageId === null || $languageId === '') {
            return;
        }

        $query->whereHas(
            'translations',
            fn (BuilderContract $query): BuilderContract => $query->where('language_id', (int) $languageId),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    protected static function indicateFilter(array $data): array
    {
        $indicators = [];

        if (($data['language_id'] ?? null) !== null && $data['language_id'] !== '') {
            /** @var class-string<Language> $model */
            $model = Language::class;

            $language = $model::query()->find($data['language_id']);

            if (! $language instanceof Language) {
                return $indicators;
            }

            $indicators['language_id'] = __(
                'capell-admin::filter.language',
                ['search' => $language->name],
            );
        }

        return $indicators;
    }

    /**
     * Matches pages that have no translation row for the chosen language, and pages
     * whose row for that language carries neither a title nor content. A row cloned
     * from the default language counts as translated: the blobs are not compared.
     *
     * @param  Builder<PageModel>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<PageModel>
     */
    protected static function applyMissingTranslationFilterQuery(Builder $query, array $data): Builder
    {
        $languageId = $data['value'] ?? null;

        if ($languageId === null || $languageId === '') {
            return $query;
        }

        return $query->whereDoesntHave(
            'translations',
            fn (BuilderContract $query): BuilderContract => $query
                ->where('language_id', (int) $languageId)
                ->where(fn (BuilderContract $query): BuilderContract => $query
                    ->where('title', '!=', '')
                    ->orWhere('content', '!=', '')),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function indicateMissingTranslationFilter(array $data): ?string
    {
        $languageId = $data['value'] ?? null;

        if ($languageId === null || $languageId === '') {
            return null;
        }

        /** @var class-string<Language> $model */
        $model = Language::class;

        $language = $model::query()->find($languageId);

        if (! $language instanceof Language) {
            return null;
        }

        return (string) __('capell-admin::filter.missing_translation_indicator', ['language' => $language->name]);
    }

    protected static function shouldShowSystemPagesFilter(ResourcePage|HasPageResource $livewire): bool
    {
        return $livewire::getResource()::getResourceName() === 'default';
    }

    /**
     * @param  Builder<PageModel>  $query
     * @return Builder<PageModel>
     */
    protected static function applySystemPagesFilterQuery(Builder $query): Builder
    {
        return $query;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected static function indicateSystemPagesFilter(array $state): ?string
    {
        $value = $state['value'] ?? null;

        if ($value === null) {
            return null;
        }

        if ((bool) $value === false) {
            return __('capell-admin::generic.core_pages_only');
        }

        return __('capell-admin::generic.core_pages_all');
    }

    /**
     * @param  Builder<PageModel>  $query
     * @return Builder<PageModel>
     */
    protected static function getTableQuery(Builder $query, HasTable $livewire): Builder
    {
        $filterState = $livewire->getTableFilterState('filter');
        $languageId = is_array($filterState) ? ($filterState['language_id'] ?? null) : null;
        $relations = [
            'ancestors',
            'layout',
            'site' => self::includeTrashedSite(...),
            'blueprint' => static fn (BuilderContract $type): BuilderContract => $type->withTrashed(),
            'pageUrls' => self::includeOrderedPageUrls(...),
            'pageUrl.siteDomain',
        ];

        // One `translation` row is only meaningful for a chosen language. Without a filter,
        // every row is loaded and the title accessor picks the page's site default language
        // through the fallback chain, whatever order the rows were written in.
        if ($languageId) {
            $relations['translation'] = fn (BuilderContract $query): BuilderContract => $query->with('language')
                ->select(['translatable_id', 'translatable_type', 'language_id', 'title'])
                ->when($languageId, self::applyTranslationLanguageFilter(...));
        }

        // Also what says in which editor each row opens, read here once for the whole list.
        $relations[] = 'translations';

        if (self::isTableColumnVisible($livewire, 'parent.name')) {
            $relations['parent'] = self::includeParentType(...);
        }

        if (self::isTableColumnVisible($livewire, 'translations.language') && ! self::hasOneLanguagePerSite()) {
            $relations[] = 'translations.language';
            // The languages of each page's own site, so the list can name the ones a page lacks.
            $relations['site'] = static fn (BuilderContract $site): BuilderContract => self::includeTrashedSite($site)->with('languages');
        }

        if (self::isTableColumnVisible($livewire, 'creator.name')) {
            $relations[] = 'creator';
        }

        if (self::isTableColumnVisible($livewire, 'editor.name')) {
            $relations[] = 'editor';
        }

        return $query
            ->whereHas('site', self::includeTrashedSite(...))
            ->tap(static fn (Builder $pages): Builder => PageResource::whereType($pages, static function (BuilderContract $type) use ($livewire): void {
                self::applyTypeResourceConstraint($type, $livewire);
            }))
            ->with($relations)
            ->withCount([
                'children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query),
                'pageUrls',
            ])
            ->tap(resolve(PageTableStatusResolver::class)->modifyQuery(...))
            ->tap(PageAddressReasons::readWith(...));
    }

    protected static function isTableColumnVisible(HasTable $livewire, string $column): bool
    {
        return ! $livewire->isTableColumnToggledHidden($column);
    }

    protected static function includeTrashedSite(BuilderContract $query): BuilderContract
    {
        return $query->withTrashed();
    }

    protected static function applyTypeResourceConstraint(BuilderContract $query, HasTable $livewire): void
    {
        $systemPages = $livewire->getTableFilterState('system_pages')['value'] ?? null;
        if ($systemPages !== null) {
            $systemPages = (bool) $systemPages;
        } elseif (self::showsOnlyDeleted($livewire)) {
            // A deleted system page can come back too, and the message after the delete links here.
            $systemPages = true;
        }

        throw_if(! $livewire instanceof ResourcePage && ! $livewire instanceof HasPageResource, InvalidArgumentException::class, $livewire::class . ' must be an instance of \Filament\Resources\Pages and HasPageResource');

        $livewire::getResource()::applyTypeAdminResourceConstraint(
            $query,
            $systemPages,
        );
    }

    protected static function includeParentType(BuilderContract $query): BuilderContract
    {
        if ($query instanceof Builder) {
            foreach (app()->tagged(PageTableExtender::TAG) as $extender) {
                if ($extender instanceof PageTableExtender) {
                    $query = $extender->modifyQuery($query);
                }
            }

            $query->with('blueprint');
        }

        return $query;
    }

    protected static function applyTranslationLanguageFilter(BuilderContract $query, int $languageId): BuilderContract
    {
        return $query->where('language_id', $languageId);
    }

    protected static function includeOrderedPageUrls(BuilderContract $query): BuilderContract
    {
        return $query->with('siteDomain')->ordered();
    }

    /** @return list<Column> */
    protected static function getTableColumns(): array
    {
        return self::narrowColumns([
            ...resolve(AdminZoneRegistry::class)->resolve(
                AdminZone::PageListTableColumns,
                AdminZoneContextData::pageListTable(auth()->user()),
            ),
            ...static::getExtenderColumns(),
        ]);
    }

    protected static function getParentRecordUrl(PageModel $record): ?string
    {
        return $record->parent !== null
            ? GetEditPageResourceUrlAction::run($record->parent)
            : null;
    }

    /** Where a package's own editor for this page opens, for a page and a person it is offered to. */
    protected static function getVisualEditorUrl(PageModel $record): ?string
    {
        return self::hasDeletedType($record) ? null : resolve(ResolvePageEditorProviderAction::class)->editorUrl($record);
    }

    protected static function getLayoutRecordUrl(PageModel $record): ?string
    {
        return $record->layout instanceof Layout && auth()->user()?->can('update', $record->layout) === true
            ? AdminSurfaceLookup::resource(ResourceEnum::Layout)::getUrl('edit', ['record' => $record->layout])
            : null;
    }

    protected static function shouldHideSiteColumn(HasTable $livewire): bool
    {
        return (($livewire instanceof ListRecords && filled($livewire->activeTab))
                && ! in_array($livewire->getTableFilterState('site_id'), [null, []], true))
            || self::totalSites() <= 1;
    }

    protected static function currentSiteFilterDefault(): ?int
    {
        $siteId = request()->integer('site') ?: (int) session()->get('capell.current_site_id', 0);

        return $siteId > 0 ? $siteId : null;
    }

    protected static function getUrlColumnState(PageModel $record, HasTable $livewire): ?HtmlString
    {
        $pageUrl = null;
        $languageId = $livewire->getTableFilterState('filter')['language_id'] ?? null;
        if ($languageId !== null && $languageId !== '') {
            $pageUrl = $record->pageUrls->firstWhere('language_id', $languageId);
        }

        if ($pageUrl === null) {
            $pageUrl = $record->pageUrl;
        }

        if ($pageUrl === null) {
            return null;
        }

        $displayUrl = e(PageUrlPresenter::displayUrl($pageUrl));
        // An address that visitors cannot open here is no link: another page may answer there.
        $fullUrl = VisitorAccess::canOpen($record, $pageUrl) ? PageUrlPresenter::fullUrl($pageUrl) : null;

        if ($fullUrl === null) {
            return new HtmlString($displayUrl);
        }

        $fullUrl = e($fullUrl);

        return new HtmlString('<a href="' . $fullUrl . '" target="_blank">' . $displayUrl . '</a>');
    }

    /**
     * @param  Builder<PageModel>  $query
     * @return Builder<PageModel>
     */
    protected static function applyParentSort(Builder $query, string $direction): Builder
    {
        $page = $query->getModel();

        // A page's parent is a page as well, so the parent's row needs a name of its own here.
        return $query->orderBy(
            $page->newQueryWithoutScopes()
                ->from($page->getTable(), 'parent_page')
                ->select('parent_page.name')
                ->whereColumn('parent_page.id', $page->qualifyColumn('parent_id'))
                ->limit(1),
            $direction === 'desc' ? 'desc' : 'asc',
        );
    }

    /**
     * @param  Builder<PageModel>  $query
     * @return Builder<PageModel>
     */
    protected static function applyNameSearch(Builder $query, string $search): Builder
    {
        $relevance = CapellDatabase::for($query->getModel())
            ->queryDialect()
            ->textRelevance(SqlFragment::raw($query->getQuery()->getGrammar()->wrap(TableName::resolve('pages') . '.name')), $search);

        $query->whereLike('name', sprintf('%%%s%%', $search))
            ->orWhereHas(
                'translations',
                fn (BuilderContract $query): BuilderContract => $query->whereLike('title', sprintf('%%%s%%', $search)),
            );
        $relevance->applyOrder($query->getQuery());

        return $query;
    }

    /**
     * @param  Builder<PageModel>  $query
     * @return Builder<PageModel>
     */
    protected static function applyUrlSearch(Builder $query, string $search): Builder
    {
        return $query->whereHas(
            'pageUrl',
            fn (BuilderContract $query): BuilderContract => $query->whereLike('url', sprintf('%%%s%%', $search))
                ->orWhereHas(
                    'site',
                    fn (BuilderContract $query): BuilderContract => $query->whereHas(
                        'siteDomain',
                        fn (BuilderContract $query): BuilderContract => self::applyFullUrlSearch($query, $search),
                    ),
                )
                ->orWhereHas(
                    'pageable',
                    fn (BuilderContract $query): BuilderContract => $query->whereLike('name', sprintf('%%%s%%', $search)),
                ),
        );
    }

    protected static function applyFullUrlSearch(BuilderContract $query, string $search): BuilderContract
    {
        $url = DatabaseUrlExpression::full(
            $query,
            config('capell-frontend.default_scheme', request()->getScheme()),
            parse_url((string) config('app.url'), PHP_URL_HOST),
        );

        $query->whereColumn(TableName::resolve('site_domains') . '.language_id', TableName::resolve('page_urls') . '.language_id');

        $url->applyWhereLike($query->getQuery(), sprintf('%%%s%%', $search));

        return $query;
    }

    /**
     * @return array<int, Column>
     */
    protected static function getExtenderColumns(): array
    {
        return collect(app()->tagged(PageTableExtender::TAG))
            ->flatMap(fn (PageTableExtender $extender): array => $extender->getColumns())
            ->values()
            ->all();
    }

    /**
     * @return array<int, BulkAction>
     */
    protected static function getExtenderBulkActions(): array
    {
        return collect(app()->tagged(PageTableExtender::TAG))
            ->flatMap(fn (PageTableExtender $extender): array => $extender->getBulkActions())
            ->values()
            ->all();
    }

    /**
     * Returns the final set of table filters.
     *
     * Subclasses should normally override mutateTableFilters() instead of this method
     * to add, remove or alter filters without duplicating the whole definition.
     *
     * @return list<BaseFilter>
     */
    protected static function getTableFilters(): array
    {
        return static::mutateTableFilters([
            ...static::getBaseTableFilters(),
            ...static::getExtenderFilters(),
        ]);
    }

    /**
     * @return list<BaseFilter>
     */
    protected static function getExtenderFilters(): array
    {
        $filters = collect(app()->tagged(PageTableExtender::TAG))
            ->flatMap(fn (PageTableExtender $extender): array => $extender->getFilters())
            ->values()
            ->all();

        return array_values($filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<mixed>
     */
    protected static function getFiltersFormSchema(array $filters): array
    {
        $orderedFilterNames = [
            'site_id',
            'blueprint_id',
            'publish_status',
            'needs_attention',
            'filter',
            'missing_translation',
            'layout_id',
            'visible_from',
            'trashed',
            'system_pages',
            'page_speed_status',
        ];

        return ListKit::fewFilters([
            ...static::filtersForNames($filters, $orderedFilterNames),
            ...static::remainingFilters($filters, $orderedFilterNames),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $names
     * @return list<mixed>
     */
    protected static function filtersForNames(array $filters, array $names): array
    {
        return array_values(collect($names)
            ->map(fn (string $name): mixed => $filters[$name] ?? null)
            ->filter()
            ->values()
            ->all());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $handledNames
     * @return list<mixed>
     */
    protected static function remainingFilters(array $filters, array $handledNames): array
    {
        return array_values(collect($filters)
            ->except($handledNames)
            ->values()
            ->all());
    }

    /**
     * Hook to allow subclasses to mutate (add/remove/reorder) filters.
     *
     * Example usage in a child class:
     * protected static function mutateTableFilters(array $filters): array {
     *     $filters[] = SelectFilter::make('my_extra')->label('Extra');
     *     return $filters;
     * }
     *
     * @param  list<BaseFilter>  $filters
     * @return list<BaseFilter>
     */
    protected static function mutateTableFilters(array $filters): array
    {
        return $filters; // Default: no changes.
    }

    /**
     * @return array<int, string>
     */
    protected static function getLanguageSearchResults(HasTable $livewire, ?string $search = null): array
    {
        /** @var class-string<Language> $model */
        $model = Language::class;

        // The "all" and "none" tabs are not sites, so they do not narrow the languages.
        $activeTabSiteId = $livewire instanceof ListRecords && is_numeric($livewire->activeTab) ? (int) $livewire->activeTab : null;

        $query = $model::query();

        if ($activeTabSiteId !== null) {
            $query->whereHas(
                'sites',
                fn (BuilderContract $query): BuilderContract => $query->where(TableName::resolve('sites') . '.id', $activeTabSiteId),
            );
        }

        if ($search !== null && $search !== '') {
            $query
                ->whereLike('name', sprintf('%%%s%%', $search))
                ->orWhereLike('code', sprintf('%%%s%%', $search));
        }

        return $query
            ->ordered()
            ->get()
            ->pluck('name', 'id')
            ->all();
    }

    /** Counted once per request: the site column and its filters each ask on every row. */
    private static function totalSites(): int
    {
        return RequestReadMemo::remember(__METHOD__ . '|' . auth()->id(), static fn (): int => SiteLoader::getTotalSites());
    }

    /** @return class-string<PageResource> */
    private static function pageResourceOf(Table $table): string
    {
        $livewire = $table->getLivewire();
        $resource = $livewire instanceof ResourcePage ? $livewire::getResource() : null;

        /** @var class-string<PageResource> $resource */
        $resource = is_string($resource) && is_a($resource, PageResource::class, true) ? $resource : AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    private static function hasDeletedType(PageModel $record): bool
    {
        return $record->blueprint->trashed();
    }

    private static function getJourneyRecordUrl(PageModel $record, HasTable $livewire): ?string
    {
        // Such a page has no editor until Restore brings its type back.
        if (self::hasDeletedType($record)) {
            return null;
        }

        $url = static::getRecordUrl($record);
        $language = ResolvePageJourneyLanguageAction::run($record->site_id, $livewire->getTableFilterState('filter')['language_id'] ?? null);

        return $url !== null && $language !== null
            ? $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['language_id' => $language->id])
            : $url;
    }

    /**
     * @param  list<mixed>  $values
     * @return list<Column>
     */
    private static function narrowColumns(array $values): array
    {
        /** @var list<Column> $columns */
        $columns = [];

        foreach ($values as $value) {
            if (! $value instanceof Column) {
                throw new LogicException(sprintf('Page table columns must be instances of [%s], got [%s].', Column::class, get_debug_type($value)));
            }

            $columns[] = $value;
        }

        return $columns;
    }
}
