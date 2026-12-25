<?php

declare(strict_types=1);

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Data\Pages\OfferedPageEditorData;
use Capell\Tests\Support\ArchitectureDependencies;
use Illuminate\Console\Command;
use Spatie\LaravelData\Data;

arch('keeps the Admin package standalone', function (): void {
    ArchitectureDependencies::assertNoForbiddenUses(['Capell\Admin'], [
        'Capell\Frontend',
        'Capell\Marketplace',
    ], []);
});

arch()
    ->expect('Capell\Admin\Filament\Configurators')
    ->toImplement(ConfiguratorInterface::class)
    ->toHaveSuffix('Configurator');

arch()
    ->expect('Capell\Admin\Contracts')
    ->toBeInterfaces();

arch()
    ->expect('Capell\Admin\Enums')
    ->toBeEnums()
    ->ignoring('Capell\Admin\Enums\Concerns');

arch()
    ->expect('Capell\Admin')
    ->not()->toBeEnums()
    ->ignoring(['Capell\Admin\Enums', 'Capell\Admin\Console\Commands', 'Capell\Admin\Exceptions']);

arch()
    ->expect('Capell\Admin')
    ->not()->toExtend(Command::class)
    ->ignoring(['Capell\Admin\Console\Commands']);

arch()
    ->expect('Capell\Admin')
    ->not()->toImplement(Throwable::class)
    ->ignoring(['Capell\Admin\Exceptions']);

arch()
    ->expect('Capell\Admin\Commands')
    ->classes()
    ->toHaveSuffix('Command')
    ->toExtend(Command::class)
    ->toHaveMethod('handle');

// The admin-zone pair are contribution value objects, not DTOs: one carries resolver and
// visibility closures, the other a live Authenticatable and Filament record. Spatie Data
// can neither construct nor serialise either.
arch()
    ->expect('Capell\Admin\Data')
    ->classes()
    ->toExtend(Data::class)
    ->ignoring([
        AdminZoneContributionData::class,
        AdminZoneContextData::class,
        // Carries the package's editor itself, a live service, beside its address.
        OfferedPageEditorData::class,
    ]);

arch()
    ->expect('Capell\Admin\Data')
    ->classes()
    ->toHaveConstructor();

arch()
    ->expect('Capell\Admin\Exceptions')
    ->classes()
    ->toImplement('Throwable');

arch('actions')
    ->expect('Capell\Admin\Actions')
    ->toHaveMethod('handle')
    ->ignoring('Capell\Admin\Actions\Publishing\Concerns');
