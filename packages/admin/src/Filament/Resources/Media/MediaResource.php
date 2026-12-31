<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media;

use BackedEnum;
use Capell\Admin\Enums\MediaHealthIssueEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Media\Tables\MediaTable;
use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Core\Models\Media;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use UnitEnum;

class MediaResource extends SiteScopedResource implements DeclaresListKit
{
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Photo;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 4;

    /** @var class-string<MediaTable> */
    protected static string $tableConfigurator = MediaTable::class;

    #[Override]
    public static function table(Table $table): Table
    {
        return static::getTableConfigurator()::configure($table)
            ->extraAttributes(['data-tour-id' => 'welcome-tour-media'], merge: true);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SiteAccess::current()->scopeMedia(parent::getEloquentQuery())
            ->with(['model', 'translations.language']);
    }

    /**
     * @return Builder<Model>
     */
    #[Override]
    public static function listKitQuery(): Builder
    {
        $query = static::getEloquentQuery()->setEagerLoads([]);

        return $query->whereNull($query->getModel()->qualifyColumn('deleted_at'));
    }

    /**
     * Unused: no tracked use anywhere (no attachment to a record and no page or term property pointing at it).
     * No credit added: no credit in any language. Large files: over 10 MB. Each count is the same SQL as
     * the table filter of the same name, so a tile and the list it opens always agree.
     *
     * @return list<ListKitTile>
     */
    #[Override]
    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('total')
                ->label(__('capell-admin::media.stats_total'))
                ->icon('heroicon-o-photo'),
            ListKitTile::make('unused')
                ->label(__('capell-admin::media.stats_unused'))
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->query(fn (Builder $query): Builder => MediaTable::applyTrackedUseFilterQuery($query, ['value' => 'unused']))
                ->filters(['tracked_use' => ['value' => 'unused']]),
            ListKitTile::make('needs_credit')
                ->label(__('capell-admin::media.stats_needs_credit'))
                ->icon('heroicon-o-identification')
                ->color('gray')
                ->query(fn (Builder $query): Builder => MediaTable::whereMissingCredit($query))
                ->filters(['health' => ['value' => MediaHealthIssueEnum::MissingRights->value]]),
            ListKitTile::make('large')
                ->label(__('capell-admin::media.stats_large'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->query(fn (Builder $query): Builder => MediaTable::applySizeFilterQuery($query, ['value' => 'large']))
                ->filters(['size_band' => ['value' => 'large']]),
        ];
    }

    #[Override]
    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }

    /**
     * @return class-string<SpatieMedia>
     */
    #[Override]
    public static function getModel(): string
    {
        return Media::class;
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.media');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.media_item');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.media');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Website;
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return null;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListMedia::route('/'),
            'edit' => EditMedia::route('/{record}/edit'),
        ];
    }
}
