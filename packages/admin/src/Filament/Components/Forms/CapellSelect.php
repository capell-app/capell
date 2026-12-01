<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Filament\Forms\Components\Select;
use Override;

/**
 * Filament adds a screen-reader line ("Select an option.") to every required
 * select. It only helps while nothing is chosen; once a value is set it repeats
 * what the field already announces, so leave it out.
 *
 * The admin service provider binds this class in place of Filament's Select, so
 * every Select::make() in the panel gets the behaviour.
 */
class CapellSelect extends Select
{
    #[Override]
    public function getRequiredDescription(): ?string
    {
        if (filled($this->getRawState())) {
            return null;
        }

        return parent::getRequiredDescription();
    }
}
