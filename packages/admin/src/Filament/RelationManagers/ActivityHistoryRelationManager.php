<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\RelationManagers;

use BackedEnum;
use Capell\Admin\Filament\Resources\Activities\Tables\ActivitiesTable;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Attributes\Locked;
use Override;

final class ActivityHistoryRelationManager extends RelationManager
{
    /** Set by the page editor's History drawer, where the versions list above does the restoring. */
    #[Locked]
    public bool $inEditorDrawer = false;

    protected static string $relationship = 'activities';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('capell-admin::activity.relation_title');
    }

    #[Override]
    public function table(Table $table): Table
    {
        return ActivitiesTable::configure($table, forOneRecord: $this->inEditorDrawer)
            ->heading(__('capell-admin::activity.relation_title'))
            ->emptyStateHeading(__('capell-admin::activity.relation_empty_heading'))
            ->emptyStateDescription(__('capell-admin::activity.relation_empty_description'))
            ->description(__('capell-admin::activity.resource_history_description'))
            ->modifyQueryUsing(fn (Builder $query): Builder => SiteAccess::current()->scope($query)
                ->with('causer')
                ->with([
                    'subject' => function (Relation $relation): Relation {
                        if ($relation instanceof MorphTo) {
                            $relation->morphWith([
                                Translation::class => [
                                    'language',
                                    'translatable.blueprint',
                                ],
                            ]);
                        }

                        return $relation;
                    },
                ]));
    }
}
