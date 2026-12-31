<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Themes;

use BackedEnum;
use Capell\Admin\Enums\ConfiguratorTypeEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\Resources\Themes\Pages\ManageThemes;
use Capell\Admin\Filament\Resources\Themes\Schemas\ThemeForm;
use Capell\Admin\Filament\Resources\Themes\Tables\ThemesTable;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;
use UnitEnum;

class ThemeResource extends Resource
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSwatch;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Swatch;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $formConfigurator = ThemeForm::class;

    protected static string $tableConfigurator = ThemesTable::class;

    protected static ?int $navigationSort = 8;

    #[Override]
    public static function table(Table $table): Table
    {
        return static::configuredTable($table, ConfiguratorTypeEnum::Theme)
            ->extraAttributes(['data-tour-id' => 'welcome-tour-themes']);
    }

    /** The screen is there to change how the site looks, so only somebody who may do that gets it. */
    #[Override]
    public static function canAccess(): bool
    {
        return parent::canAccess() && CapellAbility::allows(ResourceEnum::Theme->permission('update'));
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'creator',
                'editor',
                'media',
            ])
            ->withCount([
                'sites' => fn (Builder $query): Builder => SiteAccess::current()->scope($query, TableName::resolve('sites') . '.id'),
            ])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * @return class-string<Theme>
     */
    #[Override]
    public static function getModel(): string
    {
        return Theme::class;
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.themes');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.theme');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::navigation.themes');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Design;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageThemes::route('/'),
        ];
    }
}
