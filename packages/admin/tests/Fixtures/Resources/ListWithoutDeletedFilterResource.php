<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Resources;

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Tests\Fixtures\Models\FlatPage;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/** A package's records that are not pages, in a list that cannot show deleted ones, as events are. */
final class ListWithoutDeletedFilterResource extends PageResource
{
    /** The panel has no routes for this resource, so its links use those of the pages. */
    protected static ?string $slug = 'pages';

    /** @return class-string<FlatPage> */
    #[Override]
    public static function getModel(): string
    {
        return FlatPage::class;
    }

    #[Override]
    public static function getRelations(): array
    {
        return [];
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }
}
