<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Languages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Languages\Schemas\LanguageForm;
use Capell\Admin\Filament\Resources\Languages\Tables\LanguagesTable;
use Capell\Core\Models\Language;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Expression;
use Override;
use UnitEnum;

class LanguageResource extends Resource
{
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChatBubbleLeftRight;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $formConfigurator = LanguageForm::class;

    protected static string $tableConfigurator = LanguagesTable::class;

    protected static ?int $navigationSort = 7;

    /**
     * @return class-string<Language>
     */
    #[Override]
    public static function getModel(): string
    {
        return Language::class;
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.languages');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.language');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-admin::navigation.languages'));
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Settings;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $siteIdColumn = TableName::resolve('sites') . '.id';
        $distinctSiteId = 'distinct ' . (new Language)->getConnection()->getQueryGrammar()->wrap($siteIdColumn);

        // Table names come from configuration, never from input.
        /** @var literal-string&non-falsy-string $distinctSiteId */
        return parent::getEloquentQuery()
            ->with([
                'creator',
                'editor',
            ])
            // A site reaches a language through each of its domains, so count distinct sites rather than domains.
            ->withAggregate([
                'sites as sites_count' => fn (Builder $query): Builder => SiteAccess::current()->scope($query, $siteIdColumn),
            ], new Expression($distinctSiteId), 'count')
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ManageLanguages::route('/'),
        ];
    }
}
