<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('writes dates in tables and in detail views one way', function (): void {
    Filament::bootCurrentPanel();

    $table = Livewire::test(ListPages::class)->instance()->getTable();
    $schema = Livewire::test(SettingsPage::class)->instance()->form;

    expect([$table->getDefaultDateDisplayFormat(), $table->getDefaultDateTimeDisplayFormat()])->toBe(['j M Y', 'j M Y, H:i'])
        ->and([$schema->getDefaultDateDisplayFormat(), $schema->getDefaultDateTimeDisplayFormat()])->toBe(['j M Y', 'j M Y, H:i']);
});

it('keeps the format an application chose for itself', function (): void {
    Table::configureUsing(
        fn (Table $table): Table => $table->defaultDateTimeDisplayFormat('Y-m-d H:i'),
        during: function (): void {
            Filament::bootCurrentPanel();

            $table = Livewire::test(ListPages::class)->instance()->getTable();

            expect($table->getDefaultDateTimeDisplayFormat())->toBe('Y-m-d H:i')
                ->and($table->getDefaultDateDisplayFormat())->toBe('j M Y');
        },
    );
});
