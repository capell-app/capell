<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait HasDefaultRelationManagers
{
    /**
     * The page editor keeps one relation tab, Sub-pages, and only while the page
     * has some. Web addresses are managed in the SEO settings tab.
     *
     * @param  Page  $record
     * @return array<int, class-string>
     */
    public static function relationManagers(Model $record): array
    {
        if ($record->getAttributeValue('children_count') === null) {
            $record->loadCount(['children' => fn (Builder $query): Builder => SiteAccess::current()->scope($query)]);
        }

        return $record->children_count > 0 ? [ChildrenRelationManager::class] : [];
    }
}
