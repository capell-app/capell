<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Resources\Pages\RelationManagers\ChildrenRelationManager;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Model;

trait HasDefaultRelationManagers
{
    /**
     * Under the page editor's form: Sub-pages, with Add sub-page. Web addresses
     * are managed in the SEO settings tab.
     *
     * @param  Page  $record
     * @return array<int, class-string>
     */
    public static function relationManagers(Model $record): array
    {
        return [
            ChildrenRelationManager::class,
        ];
    }
}
