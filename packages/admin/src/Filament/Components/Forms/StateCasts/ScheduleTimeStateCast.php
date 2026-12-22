<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\StateCasts;

use Capell\Admin\Support\Publishing\ScheduleTime;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Override;

/** Reads the typed time as {@see ScheduleTime::momentOf()} does, so what is stored is what the picker explained. */
final class ScheduleTimeStateCast extends DateTimeStateCast
{
    #[Override]
    public function get(mixed $state): ?string
    {
        if (! is_string($state) || blank($state) || $this->timezone === null) {
            return parent::get($state);
        }

        return ScheduleTime::momentOf($state, $this->timezone)
            ->setTimezone(config()->string('app.timezone'))
            ->format($this->format);
    }
}
