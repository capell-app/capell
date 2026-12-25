<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Layouts\Schemas;

use Capell\Admin\Data\Configurators\ConfiguratorContextData;
use Capell\Admin\Filament\Components\Forms\KeepsUnshownValues;
use Capell\Admin\Filament\Configurators\Layouts\DefaultLayoutConfigurator;
use Capell\Admin\Filament\Contracts\FormConfigurator;
use Capell\Core\Models\Layout;
use Filament\Schemas\Schema;

class LayoutForm implements FormConfigurator
{
    public static function configure(Schema $schema, ?ConfiguratorContextData $context = null): Schema
    {
        return KeepsUnshownValues::addTo(DefaultLayoutConfigurator::configure($schema, $context), Layout::class)->columns();
    }
}
