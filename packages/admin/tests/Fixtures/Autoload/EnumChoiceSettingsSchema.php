<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Autoload;

use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Filament\Contracts\HasSchema;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

final class EnumChoiceSettingsSchema implements HasSchema
{
    public static function make(Schema $schema): array
    {
        return [
            Select::make('text_choice')->options(SidebarCollapseEnum::class)->required(),
            Select::make('number_choice')->options(RedirectStatusCodeEnum::class)->required(),
            Select::make('list_choice')->options(SidebarCollapseEnum::class)->multiple(),
            Select::make('enum_choice')->options(SidebarCollapseEnum::class)->required(),
        ];
    }
}
