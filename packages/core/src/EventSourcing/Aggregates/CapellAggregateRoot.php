<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Aggregates;

use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\InvalidAggregateTransition;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Illuminate\Support\Facades\Auth;
use Override;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\Snapshots\Snapshot;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Spatie\EventSourcing\StoredEvents\StoredEvent;

/**
 * Base aggregate adding Capell conventions on top of Spatie's AggregateRoot:
 *
 *  - actor stamping: the authenticated user id is written into every recorded
 *    event's metadata, so projections and the revision index know "who",
 *  - a transition guard helper for enforcing workflow invariants,
 *  - the revision/rollback recording contract the generic RollbackService and
 *    the recording bridge drive without knowing concrete event classes.
 *
 * This base class is the seam that would localise a future swap to a different
 * engine (e.g. Verbs): only this class and the event base would change.
 */
abstract class CapellAggregateRoot extends AggregateRoot
{
    public const string META_ACTOR_ID = 'actor_id';

    public const string META_VERSION_SOURCE = 'version_source';

    public const string META_VERSION_LABEL = 'version_label';

    /** The workspace of the staged copy a version was recorded from, or 0 for the page itself. */
    public const string META_WORKSPACE_ID = 'workspace_id';

    /** Only on a version that cannot be restored, and false then. */
    public const string META_IS_RESTORABLE = 'version_is_restorable';

    /**
     * Record a full serialised state revision of the aggregate.
     *
     * @param  array<string, mixed>  $state
     */
    abstract public function recordRevision(array $state): static;

    /**
     * Record a rollback to a prior version as a new forward event (append-only;
     * rollback never rewrites history) carrying the restored state.
     *
     * @param  array<string, mixed>  $state
     */
    abstract public function recordRollback(int $toVersion, array $state): static;

    /**
     * The events that hold a whole record. A record can have thousands, and they change nothing that the aggregate knows of
     * itself, so they are passed over when it is loaded. Name an event here only while the aggregate has no method that
     * takes it: such a method would run when the event is recorded and never again.
     *
     * @return list<class-string<ShouldBeStored>>
     */
    protected function versionEvents(): array
    {
        return [];
    }

    /** Loads the steps that changed the aggregate. Of its versions, only the number of the newest event is read. */
    #[Override]
    protected function reconstituteFromEvents(): static
    {
        if ($this->versionEvents() === []) {
            return parent::reconstituteFromEvents();
        }

        // Read first. What is stored after it is unknown here, so recording on top of that is refused.
        $latestVersion = $this->getStoredEventRepository()->getLatestAggregateVersion($this->uuid());
        $snapshot = $this->getSnapshotRepository()->retrieve($this->uuid());

        if ($snapshot instanceof Snapshot) {
            $this->useState($snapshot->state);
        }

        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);
        $steps = $storedEventModel::query()
            ->where('aggregate_uuid', $this->uuid())
            ->where('aggregate_version', '>', $snapshot->aggregateVersion ?? 0)
            ->where('aggregate_version', '<=', $latestVersion)
            ->whereNotIn('event_class', array_map(StoredEvent::getEventClass(...), $this->versionEvents()))
            ->orderBy('aggregate_version')
            ->cursor();

        foreach ($steps as $step) {
            $event = $step->toStoredEvent()->event;

            throw_unless($event instanceof ShouldBeStored, EventSourcingException::class, sprintf('Stored event %s has no event.', (string) $step->getKey()));

            $this->apply($event);
        }

        $this->aggregateVersion = $latestVersion;
        $this->aggregateVersionAfterReconstitution = $latestVersion;

        return $this;
    }

    /**
     * Metadata stamped onto every recorded event so projections and the
     * revision index know which user caused the change.
     *
     * Deliberately parameterless: Spatie resolves apply-handlers by parameter
     * arity + type, so a helper that accepted a single ShouldBeStored would be
     * mistaken for an event handler during replay. Recording methods call this
     * and stamp the result themselves.
     *
     * @return array<string, mixed>
     */
    protected function actorMetaData(): array
    {
        $actorId = Auth::id();
        $context = resolve(PageVersionContext::class);

        return array_filter([
            self::META_ACTOR_ID => $actorId,
            self::META_VERSION_SOURCE => $context->source()?->value,
            self::META_VERSION_LABEL => $context->label(),
            self::META_WORKSPACE_ID => $context->workspaceId(),
            self::META_IS_RESTORABLE => $context->isRestorable() ? null : false,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Guard a workflow transition; throws when the condition does not hold.
     */
    protected function guard(bool $condition, string $message): void
    {
        throw_unless($condition, InvalidAggregateTransition::class, $message);
    }
}
