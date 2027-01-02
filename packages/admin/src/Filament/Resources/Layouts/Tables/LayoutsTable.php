<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Layouts\Tables;

use Capell\Admin\Actions\Layouts\BuildLayoutDeletionImpactAction;
use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\EditRelatedAction;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Actions\ForceDeleteBulkAction;
use Capell\Admin\Filament\Actions\RestoreRecordAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\ImageColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\SiteColumn;
use Capell\Admin\Filament\Components\Tables\Columns\StatusIconColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Pages\Tables\PagesTable;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Admin\Filament\Resources\Themes\ThemeResource;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\AskedTogether;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Layout\View;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class LayoutsTable implements TableConfigurator
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => static::getTableQueryModifier($query))
            ->defaultSort('name')
            ->defaultSortOptionLabel(__('capell-admin::table.name'))
            ->columns(static::getTableColumns())
            ->contentGrid([
                'md' => 2,
                'xl' => 3,
            ])
            ->filters(static::getTableFilters())
            ->recordClasses(fn (Layout $record): string => match (true) {
                (bool) $record->deleted_at => 'capell-layout-card-record table-row-warning',
                default => 'capell-layout-card-record',
            })
            ->recordActions(static::getTableActions())
            ->toolbarActions([
                RestoreBulkAction::make()
                    ->successNotification(RestoredPhotosMessage::addTo(...))
                    ->failureNotification(RestoredPhotosMessage::addTo(...))
                    ->authorizeIndividualRecords(static fn (Layout $record): Response => LayoutResource::getAuthorizationResponse('restore', $record)),
                ForceDeleteBulkAction::make()
                    ->authorizeIndividualRecords(static fn (Layout $record): Response => LayoutResource::getAuthorizationResponse('forceDelete', $record)),
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords(static fn (Layout $record): Response => LayoutResource::getAuthorizationResponse('delete', $record))
                    ->modalContent(fn (EloquentCollection|Collection|LazyCollection $records): Factory|\Illuminate\Contracts\View\View => view('capell-admin::components.record-deletion-impact', [
                        'impact' => resolve(BuildLayoutDeletionImpactAction::class)->handleMany($records),
                    ]))
                    ->before(function (ListLayouts $livewire, DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void {
                        $records->each(function (Layout $record) use ($livewire, $action): void {
                            if (! $livewire->validateDelete($record)) {
                                $action->cancel();
                            }
                        });
                    })
                    ->successNotification(DeletedRecordsMessage::afterSeveral(...))
                    ->failureNotification(DeletedRecordsMessage::afterSeveral(...)),
            ])
            ->emptyStateHeading(__('capell-admin::generic.no_layouts'));
    }

    /** @param Builder<Layout> $query */
    public static function getUsesCountSelect(Builder $query, ?string $alias = null, bool $withTrashed = true): ExpressionContract
    {
        $baseTable = $query->getModel()->getTable();

        $pageVariations = CapellCore::getPageVariationModels();

        $parts = array_map(function (string $pageClass) use ($baseTable, $withTrashed): string {
            // Instantiate to resolve table name; avoid calling static methods on unknown classes
            $pageModel = new $pageClass;
            $pageTable = $pageModel->getTable();

            // count rows in the page table that reference this layout id
            return sprintf(
                'COALESCE((SELECT COUNT(*) FROM %s WHERE %s.layout_id = %s.id%s%s), 0)',
                DB::getTablePrefix() . $pageTable,
                DB::getTablePrefix() . $pageTable,
                DB::getTablePrefix() . $baseTable,
                self::getPageSiteSqlConstraint(DB::getTablePrefix() . $pageTable),
                ! $withTrashed && method_exists($pageModel, 'getDeletedAtColumn')
                    ? sprintf(' AND %s.%s IS NULL', DB::getTablePrefix() . $pageTable, $pageModel->getDeletedAtColumn())
                    : '',
            );
        }, $pageVariations);

        $expression = '0';

        if ($parts !== []) {
            $expression = '(' . implode(' + ', $parts) . ')';
        }

        if ($alias !== null) {
            $expression = sprintf('%s AS %s', $expression, $alias);
        }

        /** @var literal-string $expression */
        return DB::raw($expression);
    }

    /**
     * @param  Builder<Layout>  $query
     * @return Builder<Layout>
     */
    protected static function getTableQueryModifier(Builder $query): Builder
    {
        return $query->with([
            'creator',
            'editor',
            'image',
            // Each card looks for its picture in all the media of its layout.
            'media',
            'site',
            'theme',
        ])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ])
            ->select([
                TableName::resolve('layouts') . '.*',
                self::getUsesCountSelect($query, 'pages_count'),
            ])
            ->afterQuery(static function (mixed $layouts): void {
                AskedTogether::rows(is_iterable($layouts) ? $layouts : []);
            });
    }

    /** @return array<int, mixed> */
    protected static function getTableActions(): array
    {
        return [
            RestoreRecordAction::make(),
            EditAction::make(),
            ActionGroup::make([
                Action::make('edit-site')
                    ->label(__('capell-admin::button.edit_site'))
                    ->icon('heroicon-o-building-storefront')
                    ->url(self::getSiteRecordUrl(...))
                    ->hidden(fn (Layout $record): bool => self::getSiteRecordUrl($record) === null),
                EditRelatedAction::make('edit-theme')
                    ->related(static fn (Layout $record): mixed => $record->getRelationValue('theme'))
                    ->label(__('capell-admin::button.edit_theme'))
                    ->icon('heroicon-o-swatch')
                    ->authorize(fn (): bool => CapellAbility::allows(ResourceEnum::Theme->permission('update')))
                    ->schema(fn (Schema $schema, Layout $record): Schema => ThemeResource::form($schema->record($record->theme)))
                    ->fillForm(fn (Layout $record): array => $record->theme instanceof Theme
                        ? ThemesTable::editorRecordData($record->theme, $record->theme->attributesToArray())
                        : [])
                    ->modalHeading(fn (Layout $record): string => $record->theme->name ?? '')
                    ->slideOver()
                    ->modalWidth(Width::ScreenLarge)
                    ->action(function (Layout $record, array $data): void {
                        $record->theme?->update($data);
                    })
                    ->hidden(fn (Layout $record): bool => ! $record->theme instanceof Theme || $record->theme->trashed()),
                ReplicateAction::make()
                    ->replicaModelAction(ReplicateLayoutAction::class),
                DeleteAction::make()
                    ->modalContent(fn (Layout $record): Factory|\Illuminate\Contracts\View\View => view('capell-admin::components.record-deletion-impact', [
                        'impact' => BuildLayoutDeletionImpactAction::run($record),
                    ]))
                    ->before(function (ListLayouts $livewire, Layout $record, DeleteAction $action): void {
                        if (! $livewire->validateDelete($record)) {
                            $action->cancel();
                        }
                    })
                    ->successNotification(DeletedRecordsMessage::afterOne(...)),
                ForceDeleteAction::make(),
            ])
                ->color('gray'),
        ];
    }

    protected static function getSiteRecordUrl(Layout $record): ?string
    {
        $site = $record->site;
        $user = auth()->user();

        if (! $site instanceof Site || $user === null) {
            return null;
        }

        $mayChange = static fn (): bool => $user->can('update', $site);

        // Many rows are of the same site, and the answer takes the roles of this person on that site.
        $allowed = $user instanceof Model
            ? AccountQuestionMemo::remember('may change site', [$user], [$site->getKey(), PermissionTeamContext::activeTeamId()], $mayChange)
            : $mayChange();

        return $allowed
            ? SiteResource::getUrl('edit', ['record' => $site])
            : null;
    }

    /** @return array<int, mixed> */
    protected static function getTableColumns(): array
    {
        /** @var view-string $layoutCardView */
        $layoutCardView = 'capell-admin::filament.resources.layouts.layout-card';

        return [
            View::make($layoutCardView),
            IdentifierColumn::make('id')
                ->hidden(),
            NameColumn::make('name')
                ->searchable(['name', 'key'])
                ->formatStateUsing(fn (): string => ''),
            ImageColumn::make('admin.image')
                ->visibility('public')
                ->hidden(),
            SiteColumn::make('site.name')
                ->hidden(),
            TextColumn::make('theme.name')
                ->label(__('capell-admin::table.theme'))
                ->sortable()
                ->limit(30)
                ->hidden(),
            TextColumn::make('pages_count')
                ->label(__('capell-admin::table.total_pages'))
                ->alignCenter()
                ->sortable(query: self::applyPagesCountSort(...))
                ->numeric()
                ->disabledClick()
                ->toggleable()
                ->hidden(),
            StatusIconColumn::make('status')
                ->hidden(),
            DateColumn::make('created_at')
                ->hidden(),
            DateColumn::make('updated_at')
                ->hidden(),
            DateColumn::make('deleted_at')
                ->hidden(),
        ];
    }

    /**
     * @param  Builder<Layout>  $query
     * @return Builder<Layout>
     */
    protected static function applyPagesCountSort(Builder $query, string $direction): Builder
    {
        $sortDirection = $direction === 'asc' ? 'asc' : 'desc';

        return $query->orderBy(
            self::getUsesCountSelect($query),
            $sortDirection,
        );
    }

    /** @return array<int, mixed> */
    protected static function getTableFilters(): array
    {
        return [
            SelectFilter::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->relationship(
                    name: 'site',
                    titleAttribute: 'name',
                    modifyQueryUsing: fn (Builder $query): Builder => SiteAccess::current()->scope($query, 'id')->ordered(),
                )
                ->hidden(PagesTable::hasOneSite(...)),
            SelectFilter::make('theme_id')
                ->label(__('capell-admin::form.theme'))
                ->relationship(name: 'theme', titleAttribute: 'name'),
            Filter::make('disabled')
                ->label(__('capell-admin::form.disabled'))
                ->query(fn (Builder $query): Builder => $query->where('status', false))
                ->indicator(__('capell-admin::form.disabled')),
            Filter::make('unused')
                ->label(__('capell-admin::table.unused'))
                ->visible(self::canFilterUnusedLayouts(...))
                ->query(fn (Builder $query): Builder => $query->where(self::getUsesCountSelect($query), 0))
                ->indicator(__('capell-admin::table.unused')),
            TrashedFilter::make(),
        ];
    }

    private static function getPageSiteSqlConstraint(string $qualifiedPageTable): string
    {
        $access = SiteAccess::current();
        $assignedSiteIds = $access->allowedSiteIds();

        if ($assignedSiteIds === null) {
            return '';
        }

        if ($assignedSiteIds === []) {
            return ' AND 1 = 0';
        }

        return sprintf(
            ' AND %s.site_id IN (%s)',
            $qualifiedPageTable,
            implode(',', $assignedSiteIds),
        );
    }

    private static function canFilterUnusedLayouts(): bool
    {
        $actor = auth()->user();

        return $actor instanceof Authenticatable && SiteAccess::forActor($actor)->isGlobal();
    }
}
