<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Blueprints\Tables;

use Capell\Admin\Actions\Blueprints\UpdateBlueprintAction;
use Capell\Admin\Actions\ResolveFilamentIconAliasAction;
use Capell\Admin\Enums\FilamentColorEnum;
use Capell\Admin\Filament\Actions\ForceDeleteBulkAction;
use Capell\Admin\Filament\Components\Tables\Actions\EditAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Components\Tables\Columns\DateColumn;
use Capell\Admin\Filament\Components\Tables\Columns\IdentifierColumn;
use Capell\Admin\Filament\Components\Tables\Columns\NameColumn;
use Capell\Admin\Filament\Components\Tables\Columns\StatusIconColumn;
use Capell\Admin\Filament\Contracts\TableConfigurator;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Blueprints\Actions\EditPropertyRulesAction;
use Capell\Admin\Filament\Resources\Blueprints\Pages\ManageBlueprints;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Blueprints\BlueprintSubjectOptions;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\TableName;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class BlueprintsTable implements TableConfigurator
{
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->modifyQueryUsing(function (Builder $query): Builder {
                $grammar = $query->getQuery()->getGrammar();
                $sql = '(CASE';
                $bindings = [];

                foreach (CapellCore::getPageTypes() as $type) {
                    if ($type->name === 'type') {
                        continue;
                    }

                    // An unavailable subject has no model to count rows against;
                    // its blueprints still list, just without a usage count.
                    if ($type->model === null) {
                        continue;
                    }

                    /** @var Model $model */
                    $model = resolve($type->model);
                    $table = $model->getTable();

                    $sql .= sprintf(
                        ' WHEN %s = ? THEN (SELECT COUNT(*) FROM %s WHERE %s = %s)',
                        $grammar->wrap(TableName::resolve('blueprints') . '.type'),
                        $grammar->wrapTable($table),
                        $grammar->wrap(TableName::resolve('blueprints') . '.id'),
                        $grammar->wrap($table . '.blueprint_id'),
                    );
                    $bindings[] = $type->name;
                }

                $sql .= sprintf(' ELSE 0 END) AS %s', $grammar->wrap('count'));
                $count = new SqlFragment($sql, $bindings);

                $query->select(TableName::resolve('blueprints') . '.*');
                $count->applySelect($query->getQuery());

                return $query;
            })
            // The default blueprint of each kind comes first, then the list is in type order.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByDesc(TableName::resolve('blueprints') . '.default')
                ->orderBy(TableName::resolve('blueprints') . '.type'))
            ->columns(static::getTableColumns())
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::ScreenLarge)
                    ->slideOver()
                    ->hidden(
                        /**
                         * @param  Model&SoftDeletes  $record
                         */
                        fn (Blueprint $record): bool => $record->trashed(),
                    )
                    ->modalHeading(
                        fn (?Blueprint $record): string => __(
                            'capell-admin::heading.edit_type_record',
                            ['type' => $record instanceof Blueprint ? self::recordTypeName($record) : ''],
                        ),
                    )
                    ->mutateRecordDataUsing(function (array $data, Blueprint $record): array {
                        // Fix issue where type is cast to DTO
                        $data['type'] = self::recordTypeName($record);

                        return $data;
                    })
                    ->using(self::updateBlueprint(...)),
                ActionGroup::make([
                    EditPropertyRulesAction::make(),
                    ReplicateAction::make()
                        ->hidden(
                            /**
                             * @param  Model&SoftDeletes  $record
                             */
                            fn (Blueprint $record): bool => $record->trashed(),
                        ),
                    DeleteAction::make()
                        ->before(function (ManageBlueprints $livewire, DeleteAction $action, Blueprint $record): void {
                            if (! $livewire->validateDelete($record)) {
                                $action->cancel();
                            }
                        }),
                    RestoreAction::make()
                        ->successNotification(RestoredPhotosMessage::addTo(...)),
                ])
                    ->color('gray'),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label(__('capell-admin::table.type'))
                    ->options(fn (): array => collect(array_keys(Blueprint::getTypes()))
                        ->mapWithKeys(static fn (string|int $type): array => [(string) $type => BlueprintSubjectOptions::label((string) $type)])
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(TableName::resolve('blueprints') . '.type', $data['value'])
                        : $query),
                // Types that come with Capell or a package were not made by anyone here, so they
                // stay behind this filter and the list opens on the types people added.
                TernaryFilter::make('built_in')
                    ->label(__('capell-admin::table.built_in_types'))
                    ->placeholder(__('capell-admin::table.built_in_types_all'))
                    ->trueLabel(__('capell-admin::table.built_in_types_only'))
                    ->falseLabel(__('capell-admin::table.built_in_types_hidden'))
                    ->default(false)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull(TableName::resolve('blueprints') . '.created_by'),
                        false: fn (Builder $query): Builder => $query->whereNotNull(TableName::resolve('blueprints') . '.created_by'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TrashedFilter::make(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make()
                    ->authorizeIndividualRecords('delete')
                    ->before(function (ManageBlueprints $livewire, DeleteBulkAction $action, EloquentCollection|Collection|LazyCollection $records): void {
                        $records->each(function (Blueprint $record) use ($livewire, $action): void {
                            if (! $livewire->validateDelete($record)) {
                                $action->cancel();
                            }
                        });
                    }),
                ForceDeleteBulkAction::make(),
                RestoreBulkAction::make()
                    ->successNotification(RestoredPhotosMessage::addTo(...))
                    ->failureNotification(RestoredPhotosMessage::addTo(...))
                    ->authorizeIndividualRecords('restore'),
            ])
            // One sentence, as every empty list has; with built-in types hidden it says where they are.
            ->emptyStateHeading(fn (HasTable $livewire): string => self::hidesBuiltInTypes($livewire)
                ? __('capell-admin::generic.no_added_blueprints')
                : __('capell-admin::generic.no_blueprints'));
    }

    /** @param array<string, mixed> $data */
    public static function updateBlueprint(Blueprint $record, array $data): Blueprint
    {
        return UpdateBlueprintAction::run($record, $data);
    }

    public static function recordTypeName(Blueprint $record): string
    {
        $type = $record->getRawOriginal('type');

        if (is_string($type) && $type !== '') {
            return $type;
        }

        $type = $record->getAttribute('type');

        return $type instanceof PageTypeData ? $type->name : '';
    }

    /**
     * @return array<int, mixed>
     */
    protected static function getTableColumns(): array
    {
        return [
            IdentifierColumn::make('id'),
            NameColumn::make('name')
                ->icon(fn (Blueprint $record): ?string => ResolveFilamentIconAliasAction::run($record->admin['icon'] ?? null))
                ->description(fn (Blueprint $record): ?string => $record->admin['notes'] ?? null)
                ->defaultBadge()
                ->searchable([
                    'name',
                    'admin->notes',
                    'component',
                ]),
            TextColumn::make('type')
                ->label(__('capell-admin::table.type'))
                ->state(fn (Blueprint $record): string => self::recordTypeName($record))
                ->weight(FontWeight::SemiBold)
                ->searchable()
                ->sortable()
                ->badge()
                ->toggleable(),
            TextColumn::make('key')
                ->label(__('capell-admin::table.key'))
                ->searchable()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('group')
                ->label(__('capell-admin::table.group'))
                ->toggleable(),
            TextColumn::make('admin.type_configurator')
                ->label(__('capell-admin::table.admin_configurator'))
                ->size('xs')
                ->color(FilamentColorEnum::LightGray->value)
                ->toggleable(isToggledHiddenByDefault: true)
                ->searchable(query: self::applyAdminTypeConfiguratorSearch(...)),
            TextColumn::make('admin.configurator')
                ->label(__('capell-admin::table.configurator'))
                ->size('xs')
                ->color(FilamentColorEnum::LightGray->value)
                ->toggleable(isToggledHiddenByDefault: true)
                ->searchable(query: self::applyAdminConfiguratorSearch(...)),
            TextColumn::make('component')
                ->label(__('capell-admin::table.component'))
                ->size('xs')
                ->color(FilamentColorEnum::LightGray->value)
                ->searchable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('count')
                ->label(__('capell-admin::table.total'))
                ->alignCenter()
                ->sortable()
                ->color('primary')
                ->numeric()
                ->url(fn (?int $state, Blueprint $record): ?string => self::resourceIndexUrlForBlueprintType($record)),
            StatusIconColumn::make('status'),
            DateColumn::make('created_at'),
            DateColumn::make('updated_at'),
            DateColumn::make('deleted_at'),
        ];
    }

    protected static function resourceIndexUrlForBlueprintType(Blueprint $record): ?string
    {
        $type = self::recordTypeName($record);

        if ($type === '') {
            return null;
        }

        $resource = AdminSurfaceLookup::resourceIfRegistered(ucfirst($type));

        if ($resource === null) {
            return null;
        }

        return $resource::getUrl(
            'index',
            ['filters' => ['blueprint_id' => ['value' => $record->id]]],
        );
    }

    /**
     * @param  Builder<Blueprint>  $query
     */
    protected static function applyAdminTypeConfiguratorSearch(Builder $query, string $search): void
    {
        self::applyAdminJsonSearch($query, 'admin->type_configurator', $search);
    }

    /**
     * @param  Builder<Blueprint>  $query
     */
    protected static function applyAdminConfiguratorSearch(Builder $query, string $search): void
    {
        self::applyAdminJsonSearch($query, 'admin->configurator', $search);
    }

    /**
     * @param  Builder<Blueprint>  $query
     */
    protected static function applyAdminJsonSearch(Builder $query, string $column, string $search): void
    {
        $query->whereLike($column, sprintf('%%%s%%', $search));
    }

    private static function hidesBuiltInTypes(HasTable $livewire): bool
    {
        $value = $livewire->getTableFilterState('built_in')['value'] ?? null;

        return in_array($value, [false, '0', 0], true);
    }
}
