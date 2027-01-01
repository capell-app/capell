<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Layouts;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Concerns\HasConfiguredForm;
use Capell\Admin\Filament\Concerns\HasConfiguredTable;
use Capell\Admin\Filament\Concerns\HasNavigationBadge;
use Capell\Admin\Filament\Concerns\Validate\LayoutValidation;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\Resources\Layouts\Pages\CreateLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Layouts\Pages\ListLayouts;
use Capell\Admin\Filament\Resources\Layouts\RelationManagers\PagesRelationManager;
use Capell\Admin\Filament\Resources\Layouts\Schemas\LayoutForm;
use Capell\Admin\Filament\Resources\Layouts\Tables\LayoutsTable;
use Capell\Admin\Filament\Resources\SiteScopedResource;
use Capell\Admin\Support\Search\AppliesNameSearchRelevance;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Permissions\SharedLayoutUse;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Override;
use UnitEnum;

class LayoutResource extends SiteScopedResource implements ValidatesDelete
{
    use AppliesNameSearchRelevance;
    use HasConfiguredForm;
    use HasConfiguredTable;
    use HasNavigationBadge;
    use LayoutValidation;

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = true;

    protected static string $formConfigurator = LayoutForm::class;

    protected static string $tableConfigurator = LayoutsTable::class;

    protected static ?int $navigationSort = 3;

    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        if (static::class !== self::class) {
            return parent::shouldRegisterNavigation();
        }

        foreach (CapellAdmin::getAdminSurfaceRegistry()->resourcesForGroup(ResourceEnum::Layout->name) as $resource) {
            if (is_subclass_of($resource, self::class)
                && $resource::getNavigationLabel() === static::getNavigationLabel()
                && $resource::shouldRegisterNavigation()
                && $resource::canViewAny()) {
                return false;
            }
        }

        return parent::shouldRegisterNavigation();
    }

    /** A shared layout that is closed because of other sites says so, where a plain refusal would leave the person guessing. */
    #[Override]
    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $response = parent::getAuthorizationResponse($action, $record);
        $actor = Filament::auth()->user();
        $ability = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };
        $affix = match ($ability) {
            'update', 'delete', 'restore' => $ability,
            'forceDelete' => 'force_delete',
            default => null,
        };

        return $response->denied()
            && blank($response->message())
            && is_string($affix)
            && $record instanceof Layout
            && $actor instanceof Authenticatable
            && SharedLayoutUse::byAnotherSite($actor, $record, ResourceEnum::Layout->permission($affix))
                ? Response::deny(__('capell-admin::message.layout_used_by_other_sites'))
                : $response;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    #[Override]
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'key'];
    }

    #[Override]
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()
            ->with([
                'site:id,name,default',
            ]);
    }

    /** @param Builder<Layout> $query */
    #[Override]
    public static function modifyGlobalSearchQuery(Builder $query, string $search): void
    {
        parent::modifyGlobalSearchQuery($query, $search);

        static::applyNameSearchRelevance($query, $search);
    }

    /**
     * @param  Layout  $record
     */
    #[Override]
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $details = [];

        if ($record->site !== null) {
            $details[__('capell-admin::generic.site')] = $record->site->name;
        }

        return $details;
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.layout.icon', Heroicon::OutlinedSquares2x2);
    }

    #[Override]
    public static function getActiveNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return config('capell-admin.resources.layout.active_icon', Heroicon::Squares2x2);
    }

    /**
     * @return class-string<Layout>
     */
    #[Override]
    public static function getModel(): string
    {
        return Layout::class;
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroupEnum::Design;
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return null;
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-admin::model_labels.layout');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) (__('capell-admin::navigation.layouts'));
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListLayouts::route('/'),
            'edit' => EditLayout::route('/{record}/edit'),
            'create' => CreateLayout::route('/create'),
        ];
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('capell-admin::model_labels.layouts');
    }

    #[Override]
    public static function getRelations(): array
    {
        return [
            PagesRelationManager::class,
        ];
    }
}
