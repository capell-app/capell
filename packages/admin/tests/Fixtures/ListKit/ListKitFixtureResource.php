<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\ListKit;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Core\Models\PageUrl;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Override;

/** A list declaring two tiles, one hidden until a disabled record exists, and a chart. */
final class ListKitFixtureResource extends RedirectResource implements DeclaresListKit
{
    public static int $chartCalls = 0;

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        return RedirectResource::getSlug($panel);
    }

    /** @return Builder<PageUrl> */
    #[Override]
    public static function listKitQuery(): Builder
    {
        /** @var Builder<PageUrl> */
        return self::getEloquentQuery()->setEagerLoads([])->whereNull('deleted_at');
    }

    #[Override]
    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('all')->label('Everything'),
            ListKitTile::make('off')
                ->label('Switched off')
                ->color('danger')
                ->query(fn (Builder $query): Builder => $query->where('status', false))
                ->filters(['status' => ['value' => '0']])
                ->visibleWhen(fn (Builder $query): bool => $query->where('status', false)->exists()),
        ];
    }

    #[Override]
    public static function listKitChart(): ListKitChart
    {
        return ListKitChart::make()
            ->heading('Fixture chart')
            ->description(fn (array $data): string => 'Total ' . array_sum($data['series'][0]['data']))
            ->data(function (Builder $query): array {
                self::$chartCalls++;

                return ['labels' => ['a', 'b'], 'series' => [['label' => 'Rows', 'data' => [$query->count(), 1]]]];
            });
    }
}
