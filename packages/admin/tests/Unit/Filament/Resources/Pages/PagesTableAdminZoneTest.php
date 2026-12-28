<?php

declare(strict_types=1);

use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Filament\Resources\Pages\Tables\PagesTable;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Core\Support\Extensions\ExtensionPosition;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

beforeEach(function (): void {
    resolve(AdminZoneRegistry::class)->clear();
    app()->forgetInstance(AdminRuntimeActivator::class);
});

it('puts a package column of the Page list table columns zone after the built-in columns', function (): void {
    $registry = resolve(AdminZoneRegistry::class);
    resolve(AdminRuntimeActivator::class)->prepare();

    $builtIn = $registry->contributions(AdminZone::PageListTableColumns)[0];

    expect($builtIn->key())
        ->toBe('capell-admin.pages.list.table.columns')
        ->and($builtIn->owner())->toBe('capell-app/admin')
        ->and($builtIn->source())->toBe(AdminServiceProvider::class);

    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::PageListTableColumns,
        key: 'reference-extension.page-list.column',
        resolver: static fn (): array => [TextColumn::make('reference_extension_column')],
        position: ExtensionPosition::after('capell-admin.pages.list.table.columns'),
        owner: 'vendor/reference-extension',
    ));

    $names = array_keys(PagesTable::configure(Table::make(Mockery::mock(HasTable::class)))->getColumns());

    expect($names)
        ->toContain('reference_extension_column')
        ->toContain('id')
        ->and($names[0])->toBe('id')
        ->and(Arr::last($names))->toBe('reference_extension_column');
});

it('preserves late-static dispatch for Page table extender columns', function (): void {
    resolve(AdminRuntimeActivator::class)->prepare();

    $table = new class extends PagesTable
    {
        /** @return list<Column> */
        protected static function getExtenderColumns(): array
        {
            return [TextColumn::make('late_static_column')];
        }
    };

    expect($table::configure(Table::make(Mockery::mock(HasTable::class)))->getColumns())
        ->toHaveKey('late_static_column');
});
