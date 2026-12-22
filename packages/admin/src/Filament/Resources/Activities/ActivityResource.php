<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Activities;

use BackedEnum;
use Capell\Admin\Contracts\DashboardReports\ActivityTrailQueryProvider;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Activities\Pages\ListActivities;
use Capell\Admin\Filament\Resources\Activities\Tables\ActivitiesTable;
use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Override;
use Spatie\Activitylog\Models\Activity;

final class ActivityResource extends SiteScopedResource implements DeclaresListKit
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Clock;

    protected static ?int $navigationSort = 20;

    /**
     * @return class-string<Activity>
     */
    #[Override]
    public static function getModel(): string
    {
        return Activity::class;
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.activity_trail');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Users;
    }

    #[Override]
    public static function getNavigationBadge(): ?string
    {
        if (! resolve(RuntimeSchemaState::class)->hasTable((new Activity)->getTable())) {
            return null;
        }

        $count = resolve(ActivityPageAccess::class)->scope(SiteAccess::current()->scope(resolve(ActivityTrailQueryProvider::class)->build()))
            ->whereNotNull('properties->workspace_id')
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    #[Override]
    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-admin::model_labels.activities');
    }

    #[Override]
    public static function canAccess(): bool
    {
        return resolve(RuntimeSchemaState::class)->hasTable((new Activity)->getTable()) && parent::canAccess();
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return __('capell-admin::model_labels.activity');
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ActivitiesTable::configure($table);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return resolve(ActivityPageAccess::class)->scope(SiteAccess::current()->scope(resolve(ActivityTrailQueryProvider::class)->build()))
            ->with('causer')
            ->with([
                'subject' => function (Relation $relation): Relation {
                    if ($relation instanceof MorphTo) {
                        $relation->morphWith([
                            Translation::class => [
                                'language',
                                'translatable' => self::withBlueprintWhereItHasOne(...),
                            ],
                        ]);
                    }

                    return $relation;
                },
            ])
            ->latest('created_at');
    }

    /**
     * Every activity the actor may see, including the system's own, so the tiles can count each.
     *
     * @return Builder<Model>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        return self::getEloquentQuery()->setEagerLoads([])->reorder();
    }

    #[Override]
    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('today')
                ->label(__('capell-admin::activity.tiles.today'))
                ->icon('heroicon-o-sun')
                ->query(static fn (Builder $query): Builder => ActivitiesTable::whereToday($query))
                ->filters(['today' => ['isActive' => true]]),
            // The actor is part of the key, because the kit caches each count by its key and the list's SQL.
            ListKitTile::make('mine-' . auth()->id())
                ->label(__('capell-admin::activity.tiles.mine'))
                ->icon('heroicon-o-user')
                ->color('info')
                ->query(static fn (Builder $query): Builder => ActivitiesTable::whereMine($query))
                ->filters(['person' => ['value' => (string) auth()->id()]]),
            ListKitTile::make('system')
                ->label(__('capell-admin::activity.tiles.system'))
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->query(static fn (Builder $query): Builder => ActivitiesTable::whereSystem($query))
                ->filters(['source' => ['value' => ActivitiesTable::SOURCE_SYSTEM]]),
        ];
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListActivities::route('/'),
        ];
    }

    /**
     * Many kinds of record can be translated, and only some of them (pages, sites, articles) have a blueprint.
     * Asking for it on the others, such as a media file or a language, is an error.
     *
     * @template TRelation of Relation<Model, Model, mixed>
     *
     * @param  TRelation  $relation
     * @return TRelation
     */
    private static function withBlueprintWhereItHasOne(Relation $relation): Relation
    {
        if ($relation instanceof MorphTo) {
            $kindsWithBlueprint = array_filter(
                Relation::morphMap(),
                static fn (string $model): bool => is_subclass_of($model, Blueprintable::class),
            );

            $relation->morphWith(array_fill_keys($kindsWithBlueprint, ['blueprint']));
        }

        return $relation;
    }
}
