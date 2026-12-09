<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Blueprints\Pages;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\Blueprint\CreateBlueprintAction;
use Capell\Admin\Filament\Concerns\AppliesNameSearchRelevanceToTable;
use Capell\Admin\Filament\Concerns\HasImportExportHeaderActions;
use Capell\Admin\Filament\Concerns\HasPrimaryHeaderAction;
use Capell\Admin\Filament\Concerns\Validate\BlueprintValidation;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\BlockTemplates\BlockTemplateResource;
use Capell\Admin\Filament\Resources\Blueprints\BlueprintResource;
use Capell\Admin\Filament\Resources\Blueprints\Widgets\BlueprintsAlertsWidget;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Blueprint;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Override;

class ManageBlueprints extends ManageRecords implements ValidatesDelete
{
    use AppliesNameSearchRelevanceToTable;
    use BlueprintValidation;
    use HasImportExportHeaderActions;
    use HasPrimaryHeaderAction;

    /** @return class-string<BlueprintResource> */
    #[Override]
    public static function getResource(): string
    {
        /** @var class-string<BlueprintResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Blueprint);

        return $resource;
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    #[Override]
    public function getSubheading(): string|Htmlable|null
    {
        return __('capell-admin::generic.types_subheading');
    }

    /**
     * @param  Builder<Blueprint>  $query
     * @return Builder<Blueprint>
     */
    protected function applyGlobalSearchToTableQuery(Builder $query): Builder
    {
        parent::applyGlobalSearchToTableQuery($query);

        return $this->applyNameSearchRelevanceToTableQuery($query);
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return [
            BlueprintsAlertsWidget::class,
            ...ListKit::headerWidgets(static::getResource()),
        ];
    }

    #[Override]
    protected function getActions(): array
    {
        return $this->primaryWithImportInOverflow(
            CreateBlueprintAction::make('create')
                ->model(Blueprint::class),
            [
                Action::make('blockTemplates')
                    ->label(BlockTemplateResource::getNavigationLabel())
                    ->icon(Heroicon::OutlinedSquaresPlus)
                    ->color('gray')
                    ->url(BlockTemplateResource::getUrl())
                    ->visible(BlockTemplateResource::canViewAny()),
            ],
        );
    }
}
