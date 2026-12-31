<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity;

use Capell\Admin\Contracts\Activity\ActivityRevertHandler;
use Capell\Admin\Data\Activity\ActivityRevertResultData;
use Capell\Admin\Data\Activity\ActivityRevertSelectionData;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Models\PageRevision;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * Routes activity-log revert for event-sourced subjects into a complete event-
 * sourcing rollback. The Activity UI's existing revert button thus performs a
 * full, multi-relation page rollback (to the revision captured at or before the
 * reverted activity) with no UI change, instead of the default field-by-field
 * reapply.
 *
 * Version resolution currently reads the page_revisions index, so this handler
 * is Page-aware; a future adopter (Layout/Blueprint) would generalise it.
 */
final class EventSourcedActivityRevertHandler implements ActivityRevertHandler
{
    /** A save writes its entry and its version one after the other. */
    private const int SAME_SAVE_SECONDS = 5;

    public function __construct(
        private readonly EventSourcedRegistry $registry,
    ) {}

    public function supports(ActivityRevertSelectionData $selection): bool
    {
        $subjectClass = $selection->subjectClass;

        return $subjectClass !== null
            && is_a($subjectClass, EventSourced::class, true)
            && $this->registry->isRegistered($subjectClass);
    }

    public function priority(): int
    {
        // Above the default handler (0) so event-sourced subjects route here.
        return 100;
    }

    public function revert(ActivityRevertSelectionData $selection): ActivityRevertResultData
    {
        $subjectClass = $selection->subjectClass;

        if ($subjectClass === null || ! is_a($subjectClass, Model::class, true)) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.revert_subject_missing');
        }

        $model = SiteAccess::current()->query($subjectClass)->find($selection->subjectId);

        if (! $model instanceof Model || ! $model instanceof EventSourced) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.revert_subject_missing');
        }

        // Reverting an activity here performs a full page rollback, so it must
        // require page.rollback and the page's update decision in the page's own
        // site team, not merely activity_log.revert (the permission gating the
        // Activity UI's revert button). On a page whose changes go to review it
        // also needs the publish ability, as the History drawer does.
        if (! resolve(EventSourcedRestoreAccess::class)->allowsRestore($model)) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.rollback_forbidden');
        }

        // This puts the whole page back, so it would undo what was saved after the entry as well.
        if ($this->hasChangedSince($model, $selection->activityId)) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.revert_changed_since');
        }

        $version = $this->resolveVersion($model, $selection->activityId);

        if ($version === null) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.revert_no_revision');
        }

        // Whoever reverts a move or a publishing asks for the address or the dates from before it.
        $choices = [
            'restoreAddress' => array_intersect(['parent_id', 'order', 'site_id'], $selection->selectedPaths) !== [],
            'restoreDates' => array_intersect(['visible_from', 'visible_until'], $selection->selectedPaths) !== [],
        ];
        // Said plainly rather than reported as done: nothing would change, or the old parent page is gone.
        $preview = BuildRollbackPreviewAction::run($model, $version, ...$choices);

        if (($selection->selectedPaths !== [] && ! $preview->hasChanges()) || ($choices['restoreAddress'] && in_array('version_place_stays', array_column($preview->warnings(), 'code'), true))) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.revert_not_done');
        }

        $state = resolve(RollbackService::class)->targetStateAt($model->aggregateUuid(), $version);

        if (! resolve(ProposedActivityRevertAccess::class)->allows($model, $state['attributes'] ?? [], $state)) {
            return ActivityRevertResultData::failed('capell-admin::event-sourcing.rollback_forbidden');
        }

        try {
            ApplyRollbackAction::run($model, $version, ...$choices);
        } catch (RollbackBlocked $rollbackBlocked) {
            // Nobody is asked here, so a version that someone has to see first is left to History.
            return ActivityRevertResultData::failed(array_column($rollbackBlocked->issues, 'code') === ['partial_version']
                ? 'capell::message.partial_version'
                : 'capell-admin::event-sourcing.rollback_blocked');
        }

        return ActivityRevertResultData::success('capell-admin::event-sourcing.rollback_done');
    }

    private function hasChangedSince(Model&EventSourced $model, int|string $activityId): bool
    {
        $occurredAt = $this->occurredAt($activityId);

        return $occurredAt instanceof CarbonInterface && $this->versionsOf($model)
            ->where('occurred_at', '>', $occurredAt->copy()->addSeconds(self::SAME_SAVE_SECONDS))
            ->exists();
    }

    private function occurredAt(int|string $activityId): ?CarbonInterface
    {
        /** @var class-string<Activity> $activityModel */
        $activityModel = config('activitylog.activity_model', Activity::class);
        $occurredAt = SiteAccess::current()->query($activityModel)->find($activityId)?->created_at;

        return $occurredAt instanceof CarbonInterface ? $occurredAt : null;
    }

    /** @return Builder<PageRevision> */
    private function versionsOf(Model&EventSourced $model): Builder
    {
        // Nobody is asked here, so a version of another copy, whose words may not be ready for visitors, is passed over.
        return SiteAccess::current()->query(PageRevision::class)
            ->where('page_uuid', $model->aggregateUuid())
            ->whereIn('version', RecordSaves::versionsAfter($model, 0)->select('aggregate_version'));
    }

    private function resolveVersion(Model&EventSourced $model, int|string $activityId): ?int
    {
        $versions = $this->versionsOf($model)->reorder('version', 'desc')->limit(2)->get(['version', 'occurred_at']);
        $last = $versions->first();
        $occurredAt = $this->occurredAt($activityId);

        // The last version is the one the entry's own save wrote, unless it is older than the entry. The one before it
        // holds the page as it was.
        $before = $occurredAt instanceof CarbonInterface && $last?->occurred_at?->greaterThanOrEqualTo($occurredAt->copy()->startOfSecond())
            ? $versions->get(1)
            : $last;

        return $before === null ? null : (int) $before->version;
    }
}
