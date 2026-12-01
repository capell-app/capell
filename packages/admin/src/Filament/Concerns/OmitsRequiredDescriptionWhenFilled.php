<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

/**
 * Filament adds a screen-reader line ("Select an option.") to every required
 * select. It only helps while nothing is chosen; once a value is set it repeats
 * what the field already announces, so leave it out.
 */
trait OmitsRequiredDescriptionWhenFilled
{
    public function getRequiredDescription(): ?string
    {
        if (filled($this->getRawState())) {
            return null;
        }

        return parent::getRequiredDescription();
    }
}
