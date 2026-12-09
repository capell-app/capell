<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\RelationManagers;

use BackedEnum;
use Capell\Admin\Filament\RelationManagers\AbstractPagesRelationManager;
use Capell\Core\Models\Page;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Js;
use Override;

/**
 * @property Page $ownerRecord
 */
class ChildrenRelationManager extends AbstractPagesRelationManager
{
    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUserGroup;

    protected static string $relationship = 'children';

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('capell-admin::tab.children');
    }

    /**
     * Add sub-page opens the editor's own create action, which already starts
     * the new page under this one, so unsaved edits on the page are kept.
     */
    #[Override]
    public function table(Table $table): Table
    {
        $addSubPage = fn (): Action => Action::make('addSubPage')
            ->label(__('capell-admin::button.add_sub_page'))
            ->icon(Heroicon::OutlinedPlus)
            ->size('sm')
            ->visible(fn (): bool => (bool) auth()->user()?->can('create', Page::class))
            ->alpineClickHandler(fn (self $livewire): string => '$wire.$parent.mountAction(\'create\', { parent_id: ' . Js::from($livewire->ownerRecord->getKey()) . ' })');

        return parent::table($table)
            ->headerActions([
                $addSubPage(),
                ...$table->getHeaderActions(),
            ])
            ->emptyStateActions([$addSubPage()]);
    }

    protected function getTableHeading(): string|Htmlable|null
    {
        return __('capell-admin::generic.page_children');
    }

    protected function getDescription(Table $table): ?string
    {
        return __('capell-admin::generic.page_children_description');
    }

    #[Override]
    protected function getEmptyStateHeading(): string
    {
        return __('capell-admin::generic.no_child_pages');
    }

    #[Override]
    protected function getEmptyStateDescription(): string
    {
        return __('capell-admin::generic.no_child_pages_description');
    }
}
