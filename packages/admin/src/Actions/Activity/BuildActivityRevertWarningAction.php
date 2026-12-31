<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Activity;

use Capell\Core\Support\Activity\ActivityLogCompat;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Activitylog\Models\Activity;

/**
 * What a person has to know before they revert: that the old publishing dates would put a hidden page on the site.
 *
 * @method static ?string run(Activity $activity)
 */
final class BuildActivityRevertWarningAction
{
    use AsFake;
    use AsObject;

    public function handle(Activity $activity): ?string
    {
        $activity->loadMissing('subject');
        $subject = $activity->subject;
        $dates = Arr::only(ActivityLogCompat::attributeValues($activity, 'old'), ['visible_from', 'visible_until']);

        if (! $subject instanceof Model || $dates === []) {
            return null;
        }

        $current = [
            'visible_from' => $subject->getAttribute('visible_from'),
            'visible_until' => $subject->getAttribute('visible_until'),
        ];

        return ! $this->isVisible($current) && $this->isVisible([...$current, ...$dates])
            ? (string) __('capell-admin::activity.revert_shows_page')
            : null;
    }

    /** @param  array<string, mixed>  $dates */
    private function isVisible(array $dates): bool
    {
        $from = $this->date($dates['visible_from']);
        $until = $this->date($dates['visible_until']);

        return (! $from instanceof CarbonImmutable || ! $from->isFuture()) && (! $until instanceof CarbonImmutable || $until->isFuture());
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return $value instanceof DateTimeInterface || (is_string($value) && $value !== '') ? CarbonImmutable::parse($value) : null;
    }
}
