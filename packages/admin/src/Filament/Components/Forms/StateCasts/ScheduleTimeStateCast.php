<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\StateCasts;

use Capell\Admin\Support\Publishing\ScheduleTime;
use Carbon\CarbonInterface;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Override;

/** Reads the typed time as {@see ScheduleTime::momentOf()} does, so what is stored is what the picker explained. */
final class ScheduleTimeStateCast extends DateTimeStateCast
{
    #[Override]
    public function get(mixed $state): ?string
    {
        if (blank($state)) {
            return null;
        }

        $applicationZone = config()->string('app.timezone');
        $typed = $state instanceof CarbonInterface ? $state->format('Y-m-d H:i:s') : (string) $state;

        return ScheduleTime::momentOf($typed, $this->timezone ?? $applicationZone)
            ->setTimezone($applicationZone)
            ->format($this->format);
    }
}
