<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\SiblingsRelationManager;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait HasDefaultRelationManagers
{
    /**
     * Under the page editor's form: Sub-pages while the page has some, and
     * Siblings while other pages share its parent. Web addresses are managed
     * in the SEO settings tab.
     *
     * @param  Page  $record
     * @return array<int, class-string>
     */
    public static function relationManagers(Model $record): array
    {
        if ($record->getAttributeValue('children_count') === null) {
            $record->loadCount(['children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query)]);
        }

        // The siblings relation includes the page itself, so it is left out of the count.
        if ($record->getAttributeValue('other_siblings_count') === null) {
            $record->loadCount(['siblings as other_siblings_count' => fn (Builder $query): Builder => SiteAccess::current()
                ->scope($query)
                ->whereKeyNot($record->getKey())]);
        }

        return [
            ...($record->children_count > 0 ? [ChildrenRelationManager::class] : []),
            ...($record->getAttributeValue('other_siblings_count') > 0 ? [SiblingsRelationManager::class] : []),
        ];
    }
}
