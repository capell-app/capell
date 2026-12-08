<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\ListKit;

use Capell\Admin\Filament\ListKit\ListKit;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Table;
use Override;

/** A list page that adopts every part of the kit for the fixture resource. */
final class ListKitFixturePage extends ManageRecords
{
    protected static string $resource = ListKitFixtureResource::class;

    #[Override]
    public function table(Table $table): Table
    {
        return ListKit::collapsibleFilters($table);
    }

    #[Override]
    public function getHeaderWidgetsColumns(): int
    {
        return 1;
    }

    #[Override]
    protected function getHeaderWidgets(): array
    {
        return ListKit::headerWidgets(ListKitFixtureResource::class);
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return ListKit::primaryWithOverflow(
            Action::make('fixture-primary')->label('Fixture primary'),
            [Action::make('fixture-export')->label('Fixture export')],
        );
    }
}
