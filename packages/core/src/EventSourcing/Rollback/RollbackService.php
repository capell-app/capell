<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback;

use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\EventSourcing\Contracts\CarriesAggregateState;
use Capell\Core\EventSourcing\Contracts\CarriesRollbackOrigin;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Support\StateDiffer;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\EventSourcing\StoredEvents\Repositories\StoredEventRepository;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Throwable;

/**
 * The reusable rollback engine: reconstitute an aggregate's state at a chosen
 * version *without writing*, build a preview (diff + validation), and — only on
 * explicit apply — restore the owned relations and record the rollback as a new
 * forward event. History is never rewritten.
 */
final class RollbackService
{
    public function __construct(
        private readonly RollbackValidatorRegistry $validatorRegistry,
        private readonly StateDiffer $differ,
        private readonly StoredEventRepository $storedEventRepository,
    ) {}

    public function buildPreview(Model&EventSourced $model, int $toVersion): RollbackPreviewData
    {
        $targetState = $this->targetStateAt($model->aggregateUuid(), $toVersion);
        $currentState = $model->eventSourcedSerializer()->capture($model);

        return new RollbackPreviewData(
            toVersion: $toVersion,
            currentVersion: $this->currentVersion($model->aggregateUuid()),
            fields: $this->diffStates($currentState, $targetState),
            issues: $this->validate($model, $targetState),
            targetState: $targetState,
        );
    }

    /**
     * Apply a rollback. Re-validates first, then in a single transaction
     * restores owned relations and appends a rollback marker event.
     */
    public function apply(Model&EventSourced $model, int $toVersion): RollbackPreviewData
    {
        $preview = $this->buildPreview($model, $toVersion);

        if ($preview->isBlocked()) {
            throw new RollbackBlocked($preview->blockingIssues());
        }

        $aggregateClass = $model->eventSourcedAggregate();
        $uuid = $model->aggregateUuid();
        $targetState = $preview->targetState;

        if (PageReviewGuard::restoreNeedsReview(auth()->user(), $model, $targetState)) {
            throw new RollbackBlocked([
                RollbackIssueData::blocking('needs_review', (string) __('capell::message.page_change_needs_review'), 'attributes'),
            ]);
        }

        try {
            DB::transaction(function () use ($model, $aggregateClass, $uuid, $toVersion, $targetState): void {
                $model->eventSourcedSerializer()->restore($model, $targetState);

                resolve(PageVersionContext::class)->recordingFor($model, static fn () => $aggregateClass::retrieve($uuid)
                    ->recordRollback($toVersion, $targetState)
                    ->persist());
            });
        } catch (PageUrlCollisionException $pageUrlCollisionException) {
            throw new RollbackBlocked([
                RollbackIssueData::blocking(
                    code: 'page_url_conflict',
                    message: sprintf("The URL '%s' is already in use by another page.", $pageUrlCollisionException->url),
                    path: 'pageUrls.' . $pageUrlCollisionException->url,
                ),
            ]);
        }

        // The restore ran with model events off, so what visitors were served is cleared here.
        if ($model instanceof SchedulesPublication) {
            event(new FrontendSurrogateKeysInvalidated($model->scheduledPublicationSurrogateKeys()));
        } elseif ($model instanceof Page) {
            event(new FrontendSurrogateKeysInvalidated(['page-' . $model->getKey()]));
        }

        return $preview;
    }

    /**
     * Diff current state against a rollback target. A section missing from
     * the target was not captured when the target was recorded (for example
     * a contributor installed later), and restore leaves it untouched, so it
     * is not presented as a removal. Likewise a target section no current
     * contributor captures cannot be restored, so it is not shown as added.
     *
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $targetState
     * @return list<RollbackFieldChangeData>
     */
    public function diffStates(array $currentState, array $targetState): array
    {
        return $this->differ->diff(
            array_intersect_key($currentState, $targetState),
            array_intersect_key($targetState, $currentState),
        );
    }

    /**
     * The most recent serialised state at or before the given version. Because
     * content is state-stored (no per-field upcasting), the target is simply
     * the latest state-bearing event in range — no fold required.
     *
     * @return array<string, mixed>
     */
    public function targetStateAt(string $uuid, int $toVersion): array
    {
        $state = null;

        // Walk the stored events at or before the target version, newest first,
        // and stop at the first state-bearing one. Because every revision and
        // rollback event carries full state, this resolves on the first row in
        // the common case (toVersion is itself state-bearing) instead of
        // deserialising the entire — possibly large — event stream.
        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);

        foreach (
            $storedEventModel::query()
                ->where('aggregate_uuid', $uuid)
                ->where('aggregate_version', '<=', $toVersion)
                ->orderByDesc('aggregate_version')
                ->cursor() as $record
        ) {
            $event = $this->eventFrom($record);

            if ($event instanceof CarriesAggregateState) {
                $state = $event->state();
                break;
            }
        }

        if ($state === null) {
            throw new EventSourcingException(sprintf(
                'No recorded state at or before version %d for aggregate %s.',
                $toVersion,
                $uuid,
            ));
        }

        return $state;
    }

    /**
     * What one version changed: its state compared with the state-bearing
     * version before it. The first version compares with nothing, so all of
     * its content is reported as added. Read-only.
     */
    public function compareWithPrevious(string $uuid, int $version): VersionComparisonData
    {
        $state = $this->targetStateAt($uuid, $version);
        [$previousVersion, $previousState] = $this->stateBefore($uuid, $version);

        return new VersionComparisonData(
            version: $version,
            previousVersion: $previousVersion,
            fields: $this->differ->diff($previousState, $state),
        );
    }

    public function currentVersion(string $uuid): int
    {
        return $this->storedEventRepository->getLatestAggregateVersion($uuid);
    }

    /**
     * Which version's content is *live* right now. Normally that is the head
     * version, but when the head event is a rollback the live content mirrors
     * the version that rollback restored ({@see CarriesRollbackOrigin}). The
     * admin uses this to decide whether restoring a given version moves content
     * backward (roll back) or forward (redo of undone content). Returns 0 when
     * the aggregate has no events yet.
     */
    public function activeContentVersion(string $uuid): int
    {
        $headVersion = $this->currentVersion($uuid);

        if ($headVersion === 0) {
            return 0;
        }

        // Inspect only the single head event — no fold required, since the
        // rollback origin (if any) is recorded on the latest event itself.
        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);

        $record = $storedEventModel::query()
            ->where('aggregate_uuid', $uuid)
            ->orderByDesc('aggregate_version')
            ->first();

        if ($record === null) {
            return $headVersion;
        }

        try {
            $event = $this->eventFrom($record);
        } catch (EventSourcingException) {
            // An unreadable head event cannot say it was a rollback; treat the
            // head as live rather than failing every caller.
            return $headVersion;
        }

        return $event instanceof CarriesRollbackOrigin
            ? $event->rolledBackToVersion()
            : $headVersion;
    }

    /**
     * The newest state-bearing event strictly before a version.
     *
     * @return array{0: int|null, 1: array<string, mixed>}
     */
    private function stateBefore(string $uuid, int $version): array
    {
        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);

        foreach (
            $storedEventModel::query()
                ->where('aggregate_uuid', $uuid)
                ->where('aggregate_version', '<', $version)
                ->orderByDesc('aggregate_version')
                ->cursor() as $record
        ) {
            $event = $this->eventFrom($record);

            if ($event instanceof CarriesAggregateState) {
                return [(int) $record->getAttribute('aggregate_version'), $event->state()];
            }
        }

        return [null, []];
    }

    /**
     * @param  array<string, mixed>  $targetState
     * @return list<RollbackIssueData>
     */
    private function validate(Model&EventSourced $model, array $targetState): array
    {
        $issues = [];

        foreach ($this->validatorRegistry->for($model) as $validator) {
            foreach ($validator->validate($model, $targetState) as $issue) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }

    /**
     * Deserialises one stored event. A payload that no longer decodes, or an
     * event class that no longer exists, surfaces as EventSourcingException so
     * callers can degrade for that version instead of failing outright.
     */
    private function eventFrom(EloquentStoredEvent $record): ShouldBeStored
    {
        try {
            $event = $record->toStoredEvent()->event;
        } catch (Throwable $throwable) {
            throw new EventSourcingException(sprintf('Stored event %s could not be read.', (string) $record->getKey()), (int) $throwable->getCode(), previous: $throwable);
        }

        throw_unless($event instanceof ShouldBeStored, EventSourcingException::class, sprintf('Stored event %s has no event.', (string) $record->getKey()));

        return $event;
    }
}
