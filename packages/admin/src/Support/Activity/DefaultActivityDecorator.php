<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity;

use Capell\Admin\Contracts\Activity\ActivityDecorator;
use Capell\Admin\Data\Activity\ActivityPresentationData;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Capell\Core\Support\Content\RecordTypeName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

final class DefaultActivityDecorator implements ActivityDecorator
{
    /**
     * A plain-English label for a bare event word, or null when the text is something else.
     */
    public static function eventLabel(?string $event): ?string
    {
        $label = match (Str::lower(mb_trim((string) $event))) {
            'created' => __('capell-admin::activity.statuses.created'),
            'updated' => __('capell-admin::activity.statuses.updated'),
            'deleted' => __('capell-admin::activity.statuses.deleted'),
            default => null,
        };

        return is_string($label) ? $label : null;
    }

    public function supports(Activity $activity): bool
    {
        return true;
    }

    public function decorate(Activity $activity): ActivityPresentationData
    {
        return new ActivityPresentationData(
            summary: $this->summary($activity),
            subjectLabel: $this->subjectLabel($activity),
            subjectUrl: $this->subjectUrl($activity),
            event: $activity->event,
            oldValues: $this->values($activity, 'old'),
            newValues: $this->values($activity, 'attributes'),
            canRevert: $this->canRevert($activity),
        );
    }

    private function summary(Activity $activity): string
    {
        if (filled($activity->description)) {
            // Many entries are logged with the bare event word as their description ("updated").
            return self::eventLabel($activity->description) ?? $activity->description;
        }

        return __('capell-admin::generic.unknown');
    }

    private function subjectLabel(Activity $activity): string
    {
        $subject = $activity->subject;

        if (! $subject instanceof Model) {
            return __('capell-admin::activity.subject_missing');
        }

        $type = RecordTypeName::one($subject);
        $title = $subject->getAttribute('name') ?? $subject->getAttribute('title');

        // A name reads as "Language: French"; with no name the record number stands in ("Language #4").
        if (is_string($title) && $title !== '') {
            return sprintf('%s: %s', $type, $title);
        }

        return sprintf('%s #%s', $type, $subject->getKey());
    }

    private function subjectUrl(Activity $activity): ?string
    {
        $subject = $activity->subject;

        if (! $subject instanceof Model) {
            return null;
        }

        return resolve(ActivityResourceLinkRegistry::class)->resolve($subject)?->url;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Activity $activity, string $key): array
    {
        return ActivityLogCompat::attributeValues($activity, $key);
    }

    private function canRevert(Activity $activity): bool
    {
        return Str::of((string) $activity->event)->lower()->toString() === 'updated'
            && $activity->subject instanceof Model
            && $this->values($activity, 'old') !== [];
    }
}
