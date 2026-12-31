<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback;

use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Actions\UpdatePageUrlAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Contracts\CarriesAggregateState;
use Capell\Core\EventSourcing\Contracts\CarriesRollbackOrigin;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Support\RestorableState;
use Capell\Core\EventSourcing\Rollback\Support\StateDiffer;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Exceptions\PageUrlCollisionException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Url\PageUrlRewriteContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Arr;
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
 *
 * A record is read and written in its own workspace, and a version brings back
 * only what {@see RestorableState} says it can.
 */
final class RollbackService
{
    public function __construct(
        private readonly RollbackValidatorRegistry $validatorRegistry,
        private readonly StateDiffer $differ,
        private readonly StoredEventRepository $storedEventRepository,
    ) {}

    public function buildPreview(
        Model&EventSourced $model,
        int $toVersion,
        bool $restoreAddress = false,
        bool $removeAddedLanguages = false,
        bool $restoreDates = false,
    ): RollbackPreviewData {
        return PageReviewGuard::runInRecordContext($model, function () use ($model, $toVersion, $restoreAddress, $removeAddedLanguages, $restoreDates): RollbackPreviewData {
            $recorded = $this->recordedStateAt($model->aggregateUuid(), $toVersion);
            $currentState = $model->eventSourcedSerializer()->capture($model);
            $restorable = RestorableState::of(
                $recorded['state'],
                $currentState,
                recordedIn: $recorded['workspaceId'],
                ownWorkspace: (int) ($model->getAttributes()['workspace_id'] ?? 0),
                restoreAddress: $restoreAddress,
                removeAddedLanguages: $removeAddedLanguages,
                restoreDates: $restoreDates,
            );
            $state = $this->withValuesOfKeptLanguages($model, $restorable->state, $currentState, $removeAddedLanguages ? [] : $restorable->addedLanguageIds);
            $serializer = $model->eventSourcedSerializer();
            [$targetState, $limits] = $serializer instanceof PageStateSerializer && $model instanceof Page
                ? $serializer->restorable($model, $state)
                : [$state, []];

            return new RollbackPreviewData(
                toVersion: $toVersion,
                currentVersion: $this->currentVersion($model->aggregateUuid()),
                fields: $this->diffStates($currentState, $targetState),
                issues: [
                    ...($recorded['isRestorable'] ? [] : [RollbackIssueData::blocking('version_not_restorable', (string) __('capell::message.version_not_restorable'), 'attributes')]),
                    ...$restorable->notes,
                    ...$limits,
                    ...$this->validate($model, $targetState),
                ],
                targetState: $targetState,
                isPartial: $restorable->isPartial,
                mayBeOfStagedCopy: $restorable->mayBeOfStagedCopy,
                oldAddresses: $restorable->oldAddresses,
                addedLanguageIds: $restorable->addedLanguageIds,
            );
        });
    }

    /**
     * Apply a rollback. Re-validates first, then in a single transaction
     * restores owned relations and appends a rollback marker event.
     *
     * @param  bool  $acceptPartial  the person was shown that the version brings back only part of the record, or that
     *                               it may be of a staged copy. Without that such a version is refused: it can hold
     *                               words that nobody has reviewed.
     * @param  bool  $restoreAddress  also bring back the old web address, with a redirect from the one of now
     * @param  bool  $removeAddedLanguages  also remove the languages added since the version
     * @param  bool  $restoreDates  also take the page offline when the dates of the version do, as undoing its publishing asks
     */
    public function apply(
        Model&EventSourced $model,
        int $toVersion,
        bool $acceptPartial = false,
        bool $restoreAddress = false,
        bool $removeAddedLanguages = false,
        bool $restoreDates = false,
    ): RollbackPreviewData {
        $preview = PageReviewGuard::runInRecordContext($model, fn (): RollbackPreviewData => $this->restore($model, $toVersion, $acceptPartial, $restoreAddress, $removeAddedLanguages, $restoreDates));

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
            $this->withoutVisits(array_intersect_key($currentState, $targetState)),
            $this->withoutVisits(array_intersect_key($targetState, $currentState)),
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
        return $this->recordedStateAt($uuid, $toVersion)['state'];
    }

    /**
     * What one version changed: its state compared with the state-bearing
     * version before it. A page and its staged copies share one line of
     * versions, so that is the one before it of the same copy, and the first
     * of a staged copy compares with the page. The first version of a page
     * compares with nothing, so all of its content is reported as added.
     * Read-only.
     */
    public function compareWithPrevious(string $uuid, int $version): VersionComparisonData
    {
        $recorded = $this->recordedStateAt($uuid, $version);
        $previous = $this->recordedState($uuid, '<', $version, ofWorkspace: $recorded['workspaceId'] ?? 0)
            ?? $this->recordedState($uuid, '<', $version, ofWorkspace: 0);

        return new VersionComparisonData(
            version: $version,
            previousVersion: $previous['version'] ?? null,
            fields: $this->differ->diff($this->withoutVisits($previous['state'] ?? []), $this->withoutVisits($recorded['state'])),
        );
    }

    /**
     * Whether the last version of a record holds it as it is now. A page and its staged copies share one line of versions,
     * so that is the last one of the page itself, or of this copy.
     */
    public function isRecorded(Model&EventSourced $model): bool
    {
        return PageReviewGuard::runInRecordContext($model, function () use ($model): bool {
            $uuid = $model->aggregateUuid();
            $last = $this->recordedState($uuid, '<=', $this->currentVersion($uuid), ofWorkspace: (int) ($model->getAttributes()['workspace_id'] ?? 0));

            if ($last === null) {
                return false;
            }

            $now = $model->eventSourcedSerializer()->capture($model);

            // A section that was not kept when the version was recorded makes no difference while there is nothing in it.
            return array_filter(array_diff_key($now, $last['state'])) === [] && $this->diffStates($now, $last['state']) === [];
        });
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
     *
     * @param  ?int  $headVersion  the newest version of one record, where its staged copies have versions under the same uuid
     */
    public function activeContentVersion(string $uuid, ?int $headVersion = null): int
    {
        $headVersion ??= $this->currentVersion($uuid);

        if ($headVersion === 0) {
            return 0;
        }

        // Inspect only the single head event — no fold required, since the
        // rollback origin (if any) is recorded on the latest event itself.
        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);

        $record = $storedEventModel::query()
            ->where('aggregate_uuid', $uuid)
            ->where('aggregate_version', $headVersion)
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

    private function restore(
        Model&EventSourced $model,
        int $toVersion,
        bool $acceptPartial,
        bool $restoreAddress,
        bool $removeAddedLanguages,
        bool $restoreDates,
    ): RollbackPreviewData {
        $preview = $this->buildPreview($model, $toVersion, $restoreAddress, $removeAddedLanguages, $restoreDates);

        if ($preview->isBlocked()) {
            throw new RollbackBlocked($preview->blockingIssues());
        }

        if (($preview->isPartial || $preview->mayBeOfStagedCopy) && ! $acceptPartial) {
            throw new RollbackBlocked([
                RollbackIssueData::blocking('partial_version', (string) __('capell::message.partial_version'), 'attributes'),
            ]);
        }

        if (PageReviewGuard::restoreNeedsReview(auth()->user(), $model, $preview->targetState)) {
            throw new RollbackBlocked([
                RollbackIssueData::blocking('needs_review', (string) __('capell::message.page_change_needs_review'), 'attributes'),
            ]);
        }

        try {
            DB::transaction(function () use ($model, $toVersion, $preview, $restoreAddress): void {
                $this->takeTurn($model, $preview->targetState);

                // Somebody else may have taken an address since the preview, and the restore writes with model events off.
                $blocking = array_values(array_filter(
                    $this->validate($model, $preview->targetState),
                    static fn (RollbackIssueData $issue): bool => $issue->isBlocking(),
                ));

                throw_if($blocking !== [], RollbackBlocked::class, $blocking);

                $serializer = $model->eventSourcedSerializer();
                $versions = resolve(PageVersionContext::class);

                // A restore loses nothing, and words can be there that no version has, such as those just staged in a copy.
                if (! $this->isRecorded($model)) {
                    $versions->recordingFor($model, static fn () => $model->eventSourcedAggregate()::retrieve($model->aggregateUuid())
                        ->recordRevision($serializer->capture($model))
                        ->persist());
                }

                $moves = $restoreAddress ? $preview->oldAddresses : [];
                $isMoved = $restoreAddress && $model instanceof Pageable && $this->isMoved($serializer->capture($model), $preview->targetState);

                $serializer->restore($model, $this->atCurrentAddresses($preview->targetState, $moves));

                if ($model instanceof Pageable) {
                    $this->settleAddresses($model, $moves, $isMoved);
                }

                // The record as it is now: it may have kept words or addresses the version does not have.
                $versions->recordingFor($model, static fn () => $model->eventSourcedAggregate()::retrieve($model->aggregateUuid())
                    ->recordRollback($toVersion, $serializer->capture($model))
                    ->persist());
            });
        } catch (PageUrlCollisionException $pageUrlCollisionException) {
            throw new RollbackBlocked([
                RollbackIssueData::blocking(
                    code: 'page_url_conflict',
                    message: __('capell::message.rollback_url_in_use', ['url' => $pageUrlCollisionException->url]),
                    path: 'pageUrls.' . $pageUrlCollisionException->url,
                ),
            ]);
        }

        return $preview;
    }

    /**
     * A property value for one language belongs to its translation, so those of a language that stays do too.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $currentState
     * @param  list<int>  $languageIds
     * @return array<string, mixed>
     */
    private function withValuesOfKeptLanguages(Model $model, array $state, array $currentState, array $languageIds): array
    {
        if ($languageIds === [] || ! $model instanceof Page || ! is_array($state['propertyValues'] ?? null)) {
            return $state;
        }

        $translationIds = $model->translations()->whereIn('language_id', $languageIds)->pluck('id')->all();
        $state['propertyValues'] = [
            ...$state['propertyValues'],
            ...array_values(array_filter(
                (array) ($currentState['propertyValues'] ?? []),
                static fn (array $value): bool => in_array($value['translation_id'], $translationIds, false),
            )),
        ];

        return $state;
    }

    /**
     * Whether the slug or parent page changes, and with them the addresses of the pages below.
     *
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $targetState
     */
    private function isMoved(array $currentState, array $targetState): bool
    {
        $place = static fn (array $state): array => [
            data_get($state, 'attributes.parent_id'),
            collect((array) ($state['translations'] ?? []))
                ->mapWithKeys(static fn (mixed $translation): array => [(int) data_get($translation, 'language_id') => data_get($translation, 'meta.slug')])
                ->sortKeys()
                ->all(),
        ];

        [$parent, $slugs] = $place($currentState);
        [$targetParent, $targetSlugs] = $place($targetState);

        return $parent !== $targetParent || array_intersect_key($slugs, $targetSlugs) !== array_intersect_key($targetSlugs, $slugs);
    }

    /**
     * An old address is not written with the rest of the version: it is changed afterwards, as by hand.
     *
     * @param  array<string, mixed>  $state
     * @param  array<int, array{old: string, new: string}>  $moves
     * @return array<string, mixed>
     */
    private function atCurrentAddresses(array $state, array $moves): array
    {
        foreach ((array) ($state['pageUrls'] ?? []) as $index => $url) {
            $move = $moves[(int) data_get($url, 'language_id')] ?? null;

            if ($move !== null && data_get($url, 'type') === null) {
                $state['pageUrls'][$index]['url'] = $move['old'];
            }
        }

        return $state;
    }

    /**
     * Gives every language an address, moves the main one where the old one was asked for, and forwards visitors from
     * the address they had. Every record with a web address, such as an article of a package, goes this way.
     *
     * @param  Pageable<Model>&Model  $page
     * @param  array<int, array{old: string, new: string}>  $moves
     */
    private function settleAddresses(Pageable&Model $page, array $moves, bool $isMoved): void
    {
        $page->refresh()->load(['translations.language', 'pageUrls', 'site']);

        foreach ($page->pageUrls->whereNull('type') as $url) {
            if (isset($moves[$url->language_id])) {
                $url->fill(['url' => $moves[$url->language_id]['new']])->save();
            }
        }

        // A language brought back has no address of now.
        $withAddress = $page->pageUrls->whereNull('type')->pluck('language_id')->all();

        foreach ($page->translations as $translation) {
            if (! in_array($translation->language_id, $withAddress, false)) {
                // A record's own parent address can start with two slashes, such as that of an article under its blog page.
                UpdatePageUrlAction::run($page->site, $translation, '/' . ltrim($page->getParentUrl($translation->language), '/'));
            }
        }

        // Nobody has visited a staged copy, so it has no address to forward.
        $forwards = ! PageReviewGuard::isStagedCopy($page) && resolve(PageUrlRewriteContext::class)->automaticRedirectsAllowed();

        // The pages below move with it. Records without a hierarchy have none, and their address is already written.
        if ($isMoved && $page::hasPageHierarchy()) {
            SetupPageUrlsAction::run($page, automaticRedirectsAllowed: $forwards);
        }

        if ($moves === [] || ! $forwards) {
            return;
        }

        event(new PageUrlsRewritten(
            page: $page,
            urlChanges: $moves,
            descendantUrlChanges: [],
            automaticRedirectsAllowed: true,
        ));
    }

    /**
     * The same order as every other change to a page: the page tree when the page gets another place, then the page, and
     * only then its addresses. In another order a restore and a new page can each wait for what the other one holds.
     *
     * @param  array<string, mixed>  $targetState
     */
    private function takeTurn(Model&EventSourced $model, array $targetState): void
    {
        if ($model instanceof Page && (int) ($targetState['attributes']['parent_id'] ?? 0) !== (int) $model->parent_id) {
            PageTreeLock::run($model->getConnection(), static fn (): null => null);
        }

        $model->newQueryWithoutScopes()->whereKey($model->getKey())->toBase()->lockForUpdate()->value($model->getKeyName());
    }

    /**
     * @return array{version: int, state: array<string, mixed>, workspaceId: ?int, isRestorable: bool}
     */
    private function recordedStateAt(string $uuid, int $version): array
    {
        return $this->recordedState($uuid, '<=', $version) ?? throw new EventSourcingException(sprintf(
            'No recorded state at or before version %d for aggregate %s.',
            $version,
            $uuid,
        ));
    }

    /**
     * The newest state-bearing version before the given one, or at it, and the workspace it was recorded in: 0 for the
     * page itself, null for one from before versions said so.
     *
     * Every revision and rollback event carries full state, so this resolves on the first row in the common case (the
     * version is itself state-bearing) instead of deserialising the entire, possibly large, event stream. MySQL hands over
     * every row of a query before the first can be read, so it asks for a few at a time.
     *
     * @param  '<'|'<='  $operator
     * @param  ?int  $ofWorkspace  only versions of the copy in this workspace, or of the page itself with 0. One that does
     *                             not say whose it is counts as the page's.
     * @return array{version: int, state: array<string, mixed>, workspaceId: ?int, isRestorable: bool}|null
     */
    private function recordedState(string $uuid, string $operator, int $version, ?int $ofWorkspace = null): ?array
    {
        /** @var class-string<EloquentStoredEvent> $storedEventModel */
        $storedEventModel = config('event-sourcing.stored_event_model', EloquentStoredEvent::class);
        $workspaceKey = 'meta_data->' . CapellAggregateRoot::META_WORKSPACE_ID;

        foreach (
            $storedEventModel::query()
                ->where('aggregate_uuid', $uuid)
                ->where('aggregate_version', $operator, $version)
                ->when($ofWorkspace !== null, fn (Builder $query): Builder => $query->where(fn (Builder $of): Builder => $of
                    ->where($workspaceKey, $ofWorkspace)
                    ->when($ofWorkspace === 0, fn (Builder $page): Builder => $page->orWhereNull($workspaceKey))))
                ->orderByDesc('aggregate_version')
                ->lazy(5) as $record
        ) {
            $event = $this->eventFrom($record);

            if ($event instanceof CarriesAggregateState) {
                $workspaceId = $record->meta_data->get(CapellAggregateRoot::META_WORKSPACE_ID);

                return [
                    'version' => (int) $record->getAttribute('aggregate_version'),
                    'state' => $event->state(),
                    'workspaceId' => $workspaceId === null ? null : (int) $workspaceId,
                    'isRestorable' => $record->meta_data->get(CapellAggregateRoot::META_IS_RESTORABLE) !== false,
                ];
            }
        }

        return null;
    }

    /**
     * Visits are counted on the addresses of a page. A restore leaves the counts alone, so a visit is no change to the page.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function withoutVisits(array $state): array
    {
        if (is_array($state['pageUrls'] ?? null)) {
            $state['pageUrls'] = array_map(static fn (array $url): array => Arr::except($url, ['hit_count', 'last_hit_at']), $state['pageUrls']);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $targetState
     * @return list<RollbackIssueData>
     */
    private function validate(Model&EventSourced $model, array $targetState): array
    {
        if ($this->isOutOfReach($model)) {
            return [RollbackIssueData::blocking('copy_out_of_reach', (string) __('capell::message.copy_out_of_reach'), 'attributes')];
        }

        $issues = [];

        foreach ($this->validatorRegistry->for($model) as $validator) {
            foreach ($validator->validate($model, $targetState) as $issue) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }

    /**
     * Whether the record is a staged copy whose workspace could not be entered, because nobody is signed in or they may
     * not use it. Its words and addresses cannot be found there, so a restore would add them a second time.
     */
    private function isOutOfReach(Model $model): bool
    {
        return PageReviewGuard::isStagedCopy($model)
            && $model->newQueryWithoutScope(SoftDeletingScope::class)->whereKey($model->getKey())->doesntExist();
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
