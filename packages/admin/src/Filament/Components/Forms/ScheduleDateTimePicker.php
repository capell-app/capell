<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Filament\Components\Forms\StateCasts\ScheduleTimeStateCast;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Override;

/**
 * Asks when something goes live or comes down. It takes the time in the site's own time zone and says so,
 * with the offset on the chosen date, before anything is saved. Its state is in the application's zone,
 * as every other date field's is.
 */
class ScheduleDateTimePicker extends DateTimePicker
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // The browser's own limit, by the clock in the zone. Filament's rule for it compares that clock
        // with the application's, so the check that counts is the one below.
        $this->minDate = fn (): string => CarbonImmutable::now($this->getTimezone())->format('Y-m-d H:i:s');

        $this->seconds(false)
            ->required()
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->chosenMoment()?->isFuture() === false) {
                    $fail(__('capell-admin::publish_panel.schedule_time_passed', [
                        'now' => ScheduleTime::format(CarbonImmutable::now(), $this->getTimezone()),
                    ]));
                }
            })
            ->live(debounce: 300)
            ->helperText(fn (): string => $this->describeChoice());
    }

    /** @param  Closure(): string  $zone */
    public function zone(Closure $zone): static
    {
        return $this->timezone($zone);
    }

    /** @return array<StateCast> */
    #[Override]
    public function getDefaultStateCasts(): array
    {
        return array_map(
            fn (StateCast $cast): StateCast => $cast instanceof DateTimeStateCast
                ? new ScheduleTimeStateCast($this->getFormat(), $this->getInternalFormat(), $this->getTimezone())
                : $cast,
            parent::getDefaultStateCasts(),
        );
    }

    private function describeChoice(): string
    {
        $typed = $this->getRawState();

        if (! is_string($typed) || ! $this->chosenMoment() instanceof CarbonImmutable) {
            return __('capell-admin::publish_panel.schedule_zone', [
                'zone' => ScheduleTime::describeZone(CarbonImmutable::now(), $this->getTimezone()),
            ]);
        }

        return ScheduleTime::explain($typed, $this->getTimezone());
    }

    /** Null until a whole date and time has been chosen. */
    private function chosenMoment(): ?CarbonImmutable
    {
        $typed = $this->getRawState();

        if (! is_string($typed) || blank($typed)) {
            return null;
        }

        try {
            return ScheduleTime::momentOf($typed, $this->getTimezone());
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
