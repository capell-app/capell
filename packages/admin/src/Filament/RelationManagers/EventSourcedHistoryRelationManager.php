<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\RelationManagers;

use BackedEnum;
use Capell\Admin\Actions\Pages\ResolvePageEditorLockAction;
use Capell\Admin\Data\Activity\ReadableChangeData;
use Capell\Admin\Data\Activity\ReadableChangesData;
use Capell\Admin\Data\Pages\PageEditorLockRequestData;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\RollbackDirection;
use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\Admin\Support\EventSourcing\PageVersionChangeSummary;
use Capell\Admin\Support\EventSourcing\RollbackChangeSetMapper;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\Actions\CompareWithPreviousVersionAction;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Rollback\VersionComparisonData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageRevision;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use LogicException;
use Override;
use Throwable;

/**
 * Generic event-sourcing history timeline + bidirectional restore. Attaches to
 * any model that uses IsEventSourced via the `pageRevisions` relation (the
 * foundation's payoff: adding history + restore to a resource is ~one line).
 *
 * The live content corresponds to an "active content version" (the head event,
 * or — when the head is a rollback — the version that rollback restored). Each
 * row is framed against it: older rows offer "Roll back" (undo), newer rows
 * offer "Roll forward" (redo of undone content), and the head row is marked
 * "Current" with no action. Every restore runs the same append-only engine; the
 * modal says what would change in the words of the form and surfaces
 * validation issues. Gated by the can-rollback-page permission.
 */
final class EventSourcedHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'pageRevisions';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    /** @var array<int, VersionComparisonData> */
    private array $comparisons = [];

    private ?bool $canRestore = null;

    private ?bool $canRollBack = null;

    private ?string $namesFingerprint = null;

    #[Override]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof EventSourced;
    }

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('capell-admin::event-sourcing.history_title');
    }

    #[Override]
    public function table(Table $table): Table
    {
        $headVersion = $this->headVersion();
        $activeContentVersion = $this->activeContentVersion($headVersion);

        return $table
            ->recordTitleAttribute('summary')
            // On a phone each version is a block of its own: what, who, when and its buttons, with nothing off to the side.
            ->stackedOnMobile()
            ->extraAttributes(['class' => 'capell-versions-table'], merge: true)
            // Eager-load the actor so the "Changed by" column does not N+1.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('actor')
                ->addSelect(['is_not_restorable' => RecordSaves::notRestorable()])
                ->whereNotIn('version', $this->unlistedVersions()))
            ->columns([
                // Phones leave out the number and the kind, which the summary says as well.
                TextColumn::make('version')
                    ->label(__('capell-admin::event-sourcing.version'))
                    ->visibleFrom('md')
                    ->sortable(),
                TextColumn::make('summary')
                    ->label(__('capell-admin::event-sourcing.summary'))
                    // Render a translated label from the structured columns
                    // rather than the English string the core projector bakes
                    // into `summary`, so non-English admins see localised text.
                    ->state(fn (PageRevision $record): string => $this->summaryFor($record))
                    ->wrap(),
                TextColumn::make('actor.name')
                    ->label(__('capell-admin::event-sourcing.changed_by'))
                    // Null actor = console / unauthenticated save.
                    ->default(fn (PageRevision $record): string => $this->unattributedActorFor($record->versionSource()))
                    ->tooltip(fn (PageRevision $record): ?string => $record->actor === null
                        ? $this->unattributedActorHelpFor($record->versionSource())
                        : null),
                // Edit vs Restore, at a glance — clearer than a bare checkmark.
                TextColumn::make('type')
                    ->label(__('capell-admin::event-sourcing.type'))
                    ->visibleFrom('md')
                    ->state(fn (PageRevision $record): string => $this->typeFor($record->versionSource()))
                    ->badge()
                    ->color(fn (PageRevision $record): string => match ($record->versionSource()) {
                        PageVersionSource::Rollback => 'info',
                        PageVersionSource::Publish => 'success',
                        PageVersionSource::Edit, PageVersionSource::Import => 'gray',
                    }),
                TextColumn::make('occurred_at')
                    ->label(__('capell-admin::event-sourcing.occurred_at'))
                    // Editors think "yesterday", not timestamps; exact time on hover.
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
                // Marks the live row (latest event). Empty on every other row.
                TextColumn::make('current')
                    ->label('')
                    ->state(fn (PageRevision $record): ?string => $record->version === $headVersion
                        ? (string) __('capell-admin::event-sourcing.rollback_current')
                        : null)
                    ->badge()
                    ->icon(fn (PageRevision $record): ?Heroicon => $record->version === $headVersion
                        ? Heroicon::CheckCircle
                        : null)
                    ->color('success'),
            ])
            ->defaultSort('version', 'desc')
            ->emptyStateHeading(__('capell-admin::event-sourcing.empty_heading'))
            ->recordActions([
                $this->compareAction(),
                $this->rollbackAction($headVersion, $activeContentVersion),
                // In front of the columns, so that they are in reach on a phone and with long German headings.
            ], position: RecordActionsPosition::BeforeColumns);
    }

    /**
     * A page and its staged copies share one line of versions. The page leaves
     * out those of a copy, whose words may never have been published. A copy
     * lists those of the page beside its own, because it was made from it.
     */
    private function unlistedVersions(): QueryBuilder
    {
        return RecordSaves::versionsOfOtherCopies($this->getOwnerRecord())->select('aggregate_version');
    }

    /**
     * The latest version of the record itself — the row that represents the
     * live state and so carries the "Current" badge with no restore action. 0
     * for a staged copy of which nothing was recorded yet: it can hold words
     * that no version has, so none of the page's is marked.
     */
    private function headVersion(): int
    {
        return (int) $this->getRelationship()
            ->whereIn('version', RecordSaves::versionsOf($this->getOwnerRecord())->select('aggregate_version'))
            ->max('version');
    }

    /**
     * The version whose content is live right now (head, or the rollback origin
     * when the head event is itself a rollback). Drives Back vs Forward framing.
     */
    private function activeContentVersion(int $headVersion): int
    {
        $page = $this->getOwnerRecord();

        if (! $page instanceof EventSourced) {
            return 0;
        }

        // Every version is one to go back to while nothing was recorded of the record itself.
        return $headVersion === 0 ? PHP_INT_MAX : resolve(RollbackService::class)->activeContentVersion($page->aggregateUuid(), $headVersion);
    }

    private function summaryFor(PageRevision $record): string
    {
        if ($record->is_rollback) {
            // The row has the number of the restore itself. The version it put back is in the event it recorded.
            return (string) __('capell-admin::event-sourcing.rollback_summary', [
                'version' => resolve(RollbackService::class)->activeContentVersion($record->page_uuid, $record->version),
            ]);
        }

        if ($record->label !== null) {
            return $record->label;
        }

        // Field names are part of the restricted diff, so only people who may
        // restore see them; everyone else reads the generic label.
        if (! $this->canRestoreVersions()) {
            return (string) __('capell-admin::event-sourcing.change_revision');
        }

        $changedFields = $this->changedFieldsFor($record);

        if ($changedFields === null) {
            return (string) __('capell-admin::event-sourcing.change_revision');
        }

        if ($changedFields['first']) {
            return (string) __('capell-admin::event-sourcing.first_version');
        }

        return resolve(PageVersionChangeSummary::class)->summary($changedFields['fields'], $changedFields['sentences']);
    }

    /**
     * What one version changed, in the words of its summary. A version never
     * changes once recorded, so the result is cached per revision row: a long
     * history rebuilds each version's state once, not on every render. Raise
     * the number in the key when versions are compared in another way; the
     * names of the fields are part of the key. Returns null for a version
     * whose stored events cannot be read, which degrades that row alone and is
     * not cached, so a repaired history recovers.
     *
     * @return array{first: bool, fields: list<string>, sentences: list<string>}|null
     */
    private function changedFieldsFor(PageRevision $record): ?array
    {
        $key = sprintf(
            'capell:page-version-changes:4:%s:%s:%d:%d',
            $this->namesFingerprint ??= resolve(ReadableChanges::class)->fingerprint($this->getOwnerRecord()::class),
            $record->page_uuid,
            $record->getKey(),
            $record->version,
        );

        // The cache only saves work: when the store is unavailable the summary
        // is computed uncached rather than failing the tab.
        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_array($cached)) {
            /** @var array{first: bool, fields: list<string>, sentences: list<string>} $cached */
            return $cached;
        }

        try {
            $changedFields = [
                'first' => $this->comparison($record)->previousVersion === null,
                ...resolve(PageVersionChangeSummary::class)->of($this->readableComparison($record)),
            ];
        } catch (EventSourcingException) {
            return null;
        }

        try {
            Cache::forever($key, $changedFields);
        } catch (Throwable) {
            // Uncached is still correct; the next render computes it again.
        }

        return $changedFields;
    }

    /**
     * Restoring also rewrites what visitors see, so on a page whose changes go
     * to review it needs the page's publish ability as well. Memoised.
     */
    private function canRollBackVersions(): bool
    {
        return $this->canRollBack ??= resolve(EventSourcedRestoreAccess::class)->allowsRestore($this->getOwnerRecord());
    }

    /**
     * The rollback permission and the page policy's update decision, both in the
     * page's own site team. Memoised for the request: every row asks.
     */
    private function canRestoreVersions(): bool
    {
        return $this->canRestore ??= resolve(EventSourcedRestoreAccess::class)->allows($this->getOwnerRecord());
    }

    /**
     * What a version changed compared with the one before it, memoised per
     * request because the summary column and the Changes panel both use it.
     */
    private function comparison(PageRevision $record): VersionComparisonData
    {
        return $this->comparisons[$record->version] ??= CompareWithPreviousVersionAction::run($this->eventSourcedOwner(), $record->version);
    }

    private function readableComparison(PageRevision $record): ReadableChangesData
    {
        return resolve(ReadableChanges::class)->from(
            resolve(RollbackChangeSetMapper::class)->comparisonToChangeSet($this->comparison($record), '', '')->fields,
            $this->getOwnerRecord()::class,
        );
    }

    /** An empty publishing date reads "Not published", which is wrong in a box that says the page goes live. */
    private function restoreChanges(ReadableChangesData $readable, RollbackPreviewData $preview): ReadableChangesData
    {
        if (! in_array('version_goes_live', array_column($preview->warnings(), 'code'), true)) {
            return $readable;
        }

        return new ReadableChangesData(array_map(
            static fn (ReadableChangeData $change): ReadableChangeData => $change->sentence === __('capell-admin::event-sourcing.not_published')
                ? new ReadableChangeData($change->label, sentence: (string) __('capell-admin::event-sourcing.live_straight_away'), sentenceSaysAll: true)
                : $change,
            $readable->changes,
        ), $readable->technical);
    }

    private function compareAction(): Action
    {
        return Action::make('compare')
            ->label(__('capell-admin::event-sourcing.compare_action'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            // The diff exposes every stored field, including ones a viewer may
            // not edit, so it sits behind the same permission as the restore
            // preview that showed it before.
            ->visible(fn (PageRevision $record): bool => $this->canRestoreVersions() && $this->hasReadableComparison($record))
            ->authorize(fn (): bool => $this->canRestoreVersions())
            ->slideOver()
            ->modalHeading(fn (PageRevision $record): string => __('capell-admin::event-sourcing.compare_heading', ['version' => $record->version]))
            ->modalDescription(__('capell-admin::event-sourcing.compare_description'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::event-sourcing.compare_close'))
            ->modalContent(function (PageRevision $record): HtmlString {
                try {
                    return new HtmlString(view('capell-admin::event-sourcing.version-comparison', [
                        'readable' => $this->readableComparison($record),
                        'isFirstVersion' => $this->comparison($record)->previousVersion === null,
                    ])->render());
                } catch (EventSourcingException) {
                    return new HtmlString(e(__('capell-admin::event-sourcing.compare_unreadable')));
                }
            });
    }

    private function hasReadableComparison(PageRevision $record): bool
    {
        return $this->changedFieldsFor($record) !== null;
    }

    private function eventSourcedOwner(): Model&EventSourced
    {
        $page = $this->getOwnerRecord();

        throw_unless($page instanceof EventSourced, LogicException::class, 'The Versions tab needs an event-sourced record.');

        return $page;
    }

    private function typeFor(PageVersionSource $source): string
    {
        return (string) match ($source) {
            PageVersionSource::Edit => __('capell-admin::event-sourcing.type_edit'),
            PageVersionSource::Rollback => __('capell-admin::event-sourcing.type_restore'),
            PageVersionSource::Import => __('capell-admin::event-sourcing.type_import'),
            PageVersionSource::Publish => __('capell-admin::event-sourcing.type_publish'),
        };
    }

    private function unattributedActorFor(PageVersionSource $source): string
    {
        return (string) match ($source) {
            PageVersionSource::Import => __('capell-admin::event-sourcing.import_actor'),
            PageVersionSource::Publish => __('capell-admin::event-sourcing.publish_actor'),
            PageVersionSource::Edit, PageVersionSource::Rollback => __('capell-admin::event-sourcing.system_actor'),
        };
    }

    private function unattributedActorHelpFor(PageVersionSource $source): string
    {
        return (string) match ($source) {
            PageVersionSource::Import => __('capell-admin::event-sourcing.import_actor_help'),
            PageVersionSource::Publish => __('capell-admin::event-sourcing.publish_actor_help'),
            PageVersionSource::Edit, PageVersionSource::Rollback => __('capell-admin::event-sourcing.system_actor_help'),
        };
    }

    private function isRestoreBlockedByContentLock(Model $page): bool
    {
        $user = auth()->user();
        $lock = ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
            record: $page,
            user: $user instanceof Authenticatable ? $user : null,
            operation: PageEditorLockOperation::Inspect,
        ));

        if (! $lock->isBlocked()) {
            return false;
        }

        Notification::make()
            ->danger()
            ->title(__('capell-admin::message.content_lock_active', ['name' => $this->contentLockOwnerName($lock->owner())]))
            ->body(__('capell-admin::event-sourcing.restore_locked'))
            ->send();

        return true;
    }

    private function contentLockOwnerName(?Authenticatable $owner): string
    {
        foreach (['name', 'email'] as $attribute) {
            $value = $owner instanceof Model ? $owner->getAttribute($attribute) : null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return (string) __('capell-admin::generic.another_user');
    }

    private function directionFor(PageRevision $record, int $activeContentVersion): RollbackDirection
    {
        return RollbackDirection::forVersions($record->version, $activeContentVersion);
    }

    /**
     * What a restore leaves as it is unless asked: the web address of now, and the languages added since the version.
     *
     * @return list<Checkbox>
     */
    private function restoreChoices(PageRevision $record): array
    {
        $page = $this->getOwnerRecord();

        if (! $page instanceof EventSourced) {
            return [];
        }

        try {
            $preview = BuildRollbackPreviewAction::run($page, $record->version);
        } catch (EventSourcingException) {
            return [];
        }

        $choices = [];

        if ($preview->oldAddresses !== []) {
            $choices[] = Checkbox::make('restore_address')
                ->label(__('capell-admin::event-sourcing.restore_old_address', [
                    'address' => implode(', ', array_unique(array_column($preview->oldAddresses, 'new'))),
                ]))
                ->helperText(__('capell-admin::event-sourcing.restore_old_address_help'));
        }

        if ($preview->addedLanguageIds !== []) {
            $choices[] = Checkbox::make('remove_added_languages')
                ->label(__('capell-admin::event-sourcing.restore_remove_languages', [
                    'languages' => Language::query()->whereKey($preview->addedLanguageIds)->orderBy('name')->pluck('name')->implode(', '),
                ]))
                ->helperText(__('capell-admin::event-sourcing.restore_remove_languages_help'));
        }

        return $choices;
    }

    private function rollbackAction(int $headVersion, int $activeContentVersion): Action
    {
        return Action::make('rollback')
            ->label(fn (PageRevision $record): string => __(
                $this->directionFor($record, $activeContentVersion)->actionLabelKey(),
            ))
            ->icon(fn (PageRevision $record): Heroicon => $this->directionFor($record, $activeContentVersion)->icon())
            ->color(fn (PageRevision $record): string => $this->directionFor($record, $activeContentVersion)->color())
            // Hidden on the live rows (the head row and the active-content row,
            // which differ only when the head event is a rollback) and when the
            // user lacks permission.
            ->visible(fn (PageRevision $record): bool => $record->version !== $headVersion
                && $this->directionFor($record, $activeContentVersion) !== RollbackDirection::Current
                // A package recorded it for a change that reached further than this page. The engine refuses it too.
                && ! isset($record->getAttributes()['is_not_restorable'])
                && $this->canRollBackVersions())
            // Server-side guard: visibility alone hides the button but does not
            // stop a forged action request from executing the restore.
            ->authorize(fn (): bool => $this->canRollBackVersions())
            ->modalHeading(fn (PageRevision $record): string => __(
                $this->directionFor($record, $activeContentVersion)->headingKey(),
                ['version' => $record->version],
            ))
            ->modalSubmitActionLabel(fn (PageRevision $record): string => __(
                $this->directionFor($record, $activeContentVersion)->confirmKey(),
            ))
            // The crucial reassurance: restoring is append-only and reversible.
            ->modalDescription(fn (PageRevision $record): string => __(
                $this->directionFor($record, $activeContentVersion)->helpKey(),
                ['version' => $record->version],
            ))
            // The old address and the removal of later languages come back only when ticked.
            ->schema(fn (PageRevision $record): array => $this->restoreChoices($record))
            ->modalContent(function (PageRevision $record) use ($activeContentVersion): ?HtmlString {
                $page = $this->getOwnerRecord();

                if (! $page instanceof EventSourced) {
                    return null;
                }

                $direction = $this->directionFor($record, $activeContentVersion);

                try {
                    $preview = BuildRollbackPreviewAction::run($page, $record->version);
                } catch (EventSourcingException) {
                    return new HtmlString(e(__('capell-admin::event-sourcing.restore_unreadable')));
                }

                $changeSet = resolve(RollbackChangeSetMapper::class)->toChangeSet(
                    $preview,
                    __($direction->summaryKey(), ['version' => $record->version]),
                    auth()->user()->name ?? '',
                );

                return new HtmlString(view('capell-admin::event-sourcing.rollback-preview', [
                    'preview' => $preview,
                    'readable' => $this->restoreChanges(resolve(ReadableChanges::class)->from($changeSet->fields, $page::class), $preview),
                    'direction' => $direction,
                    'targetVersion' => $record->version,
                    'targetActor' => $record->actor instanceof Model
                        ? (string) $record->actor->getAttribute('name')
                        : null,
                    'targetDate' => $record->occurred_at,
                ])->render());
            })
            ->action(function (PageRevision $record, array $data) use ($activeContentVersion): void {
                $page = $this->getOwnerRecord();

                if (! $page instanceof EventSourced) {
                    return;
                }

                // Restore writes the page, so it obeys the editor's content lock like Save does:
                // another editor's unsaved work would otherwise be replaced under them.
                if ($this->isRestoreBlockedByContentLock($page)) {
                    return;
                }

                // Re-check before applying so a blocked or no-op restore never
                // records a pointless PageRolledBack event — the modal may have
                // been open while the page changed underneath it.
                $restoreAddress = (bool) ($data['restore_address'] ?? false);
                $removeAddedLanguages = (bool) ($data['remove_added_languages'] ?? false);

                try {
                    $preview = BuildRollbackPreviewAction::run($page, $record->version, $restoreAddress, $removeAddedLanguages);
                } catch (EventSourcingException) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::event-sourcing.rollback_blocked'))
                        ->body(__('capell-admin::event-sourcing.restore_unreadable'))
                        ->send();

                    return;
                }

                if ($preview->isBlocked()) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::event-sourcing.rollback_blocked'))
                        ->body(implode(' ', array_map(
                            static fn ($issue): string => $issue->message,
                            $preview->blockingIssues(),
                        )))
                        ->send();

                    return;
                }

                if (! $preview->hasChanges()) {
                    Notification::make()
                        ->warning()
                        ->title(__('capell-admin::event-sourcing.rollback_no_changes'))
                        ->send();

                    return;
                }

                try {
                    // The modal showed what the version leaves as it is, and when its words may never have been published.
                    ApplyRollbackAction::run($page, $record->version, acceptPartial: true, restoreAddress: $restoreAddress, removeAddedLanguages: $removeAddedLanguages);

                    // The page editor reloads on this, so its form holds the
                    // restored content and a later save cannot write the old back.
                    // It also confirms the restore: a message sent from here would
                    // show on the page being left and vanish as it reloads.
                    $this->dispatch(
                        'page-version-restored',
                        pageId: (int) $page->getKey(),
                        direction: $this->directionFor($record, $activeContentVersion)->value,
                    );
                } catch (RollbackBlocked $rollbackBlocked) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::event-sourcing.rollback_blocked'))
                        ->body(implode(' ', array_map(
                            static fn (RollbackIssueData $issue): string => $issue->message,
                            $rollbackBlocked->issues,
                        )))
                        ->send();
                }
            });
    }
}
