<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Admin\Filament\Resources\Pages\RelationManagers\SiblingsRelationManager;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Model;

trait HasDefaultRelationManagers
{
    /**
     * Under the page editor's form: Sub-pages always, with Add sub-page, and
     * Siblings whenever the page has a parent. Web addresses are managed in
     * the SEO settings tab.
     *
     * @param  Page  $record
     * @return array<int, class-string>
     */
    public static function relationManagers(Model $record): array
    {
        return [
            ChildrenRelationManager::class,
            ...($record->getAttributeValue('parent_id') !== null ? [SiblingsRelationManager::class] : []),
        ];
    }
}
