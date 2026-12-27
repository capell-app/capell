<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Livewire;

use Capell\Admin\Actions\Pages\ResolvePagePublishStateAction;
use Capell\Admin\Actions\Pages\ResolvePublishPanelViewAction;
use Capell\Admin\Actions\Publishing\BuildPublishReadinessAction;
use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\PublishRecordAction;
use Capell\Admin\Actions\Publishing\RevertRecordToDraftAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\ToggleRecordStatusAction;
use Capell\Admin\Actions\Publishing\UnpublishRecordAction;
use Capell\Admin\Actions\Reports\BuildPublishingReadinessReportAction;
use Capell\Admin\Contracts\Extenders\PublishPanelExtender;
use Capell\Admin\Data\Pages\PublishPanelViewData;
use Capell\Admin\Data\Pages\PublishVisibilityActionResultData;
use Capell\Admin\Data\Publishing\PublishReadinessData;
use Capell\Admin\Filament\Components\Forms\ScheduleDateTimePicker;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\Publishing\SetupAdviceWarning;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Statusable;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishAbility;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatedUser;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * WordPress-style publish panel for any publishable admin resource. Owns the
 * publish lifecycle (publish now, schedule, revert to draft, schedule/cancel
 * unpublish) plus an optional Active/Inactive status toggle for {@see Statusable}
 * models — acting immediately on the record, independent of the form's Save button.
 *
 * Polymorphic: keyed by a locked (recordClass, recordId), typed to the
 * Publishable/Statusable contracts rather than Page, so every resource editor
 * (Page, Widget, Section, Article, Event, …) drops in the same component. State
 * is recomputed fresh each render via {@see ResolvePublishPanelViewAction}; after
 * any action the panel busts its computed cache and dispatches `refresh-alerts`
 * + `$refresh` so the parent editor updates in lockstep.
 */
final class PublishStatusPanel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var class-string<Model> */
    #[Locked]
    public string $recordClass;

    #[Locked]
    public int $recordId;

    /**
     * The History link opens the page editor's drawer, which only the page editor and
     * the editors built on it offer, so other publishable records show no link.
     */
    public static function linksToHistoryOf(?Model $record): bool
    {
        return $record instanceof Page || ($record instanceof EventSourced && ReviewableRecords::includes($record));
    }

    /**
     * @param  class-string<Model>  $recordClass
     */
    public function mount(string $recordClass, int $recordId): void
    {
        $this->recordClass = $recordClass;
        $this->recordId = $recordId;
    }

    /** An editor that does not name its kind of record is the page editor. */
    #[On('page-editor-saved')]
    public function refreshAfterPageSaved(int $pageId, ?string $recordClass = null): void
    {
        $recordClass ??= Page::class;

        if ($pageId !== $this->recordId || (! is_a($recordClass, $this->recordClass, true) && ! is_a($this->recordClass, $recordClass, true))) {
            $this->skipRender();

            return;
        }

        $this->invalidateComputedState();
    }

    #[Computed]
    public function viewData(): PublishPanelViewData
    {
        return ResolvePublishPanelViewAction::run($this->record());
    }

    #[Computed]
    public function readiness(): PublishReadinessData
    {
        $record = $this->record();

        throw_unless($record instanceof Publishable, InvalidArgumentException::class, 'Publish readiness requires a publishable record.');

        return $this->inRecordContext(static fn (): PublishReadinessData => BuildPublishReadinessAction::run($record));
    }

    /**
     * Everything stopping a page from being published, each with the way to fix it: the editor's
     * own checks first, then any Critical publishing-readiness finding they do not cover. Only
     * pages are checked, so other records have none.
     *
     * @return list<array{message: string, fix: string}>
     */
    #[Computed]
    public function blockers(): array
    {
        $record = $this->record();

        if (! $record instanceof Page) {
            return [];
        }

        $checks = $this->readiness()->blockingCheckIds;
        $blockers = array_values(array_map(fn (string $check): array => [
            'message' => $this->blockerMessage($check),
            'fix' => $this->blockerFix($check),
        ], $checks));

        $findings = $this->inRecordContext(static fn (): array => BuildPublishingReadinessReportAction::make()->criticalFindings([$record->getKey()]))[$record->getKey()] ?? [];

        foreach ($findings as $finding) {
            $check = (string) ($finding->evidence['check'] ?? '');

            // Publishing puts the page back, so an end date that has passed stops nothing. The summary says it.
            if ($check === 'publishing.expired') {
                continue;
            }

            if (! in_array($check, $checks, true)) {
                $blockers[] = ['message' => $finding->title, 'fix' => $this->blockerFix($check, $finding->remediation)];
            }
        }

        return $blockers;
    }

    /**
     * How many images on a page have no alt text and are not marked decorative.
     * It is a warning, never a blocker: alt text is asked for, not required, so
     * the page can still be published.
     */
    #[Computed]
    public function imagesMissingAlt(): int
    {
        $record = $this->record();

        if (! $record instanceof Page) {
            return 0;
        }

        $attachedIds = SiteAccess::current()->query(AssetAttachment::class)
            ->where('related_type', $record->getMorphClass())
            ->where('related_id', $record->getKey())
            ->where('asset_type', (new Media)->getMorphClass())
            ->pluck('asset_id');

        return SiteAccess::current()->query(Media::class)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $own) => $own->where('model_type', $record->getMorphClass())->where('model_id', $record->getKey()))
                ->orWhereIn('id', $attachedIds))
            ->with('translations')
            ->get()
            ->filter(fn (Media $media): bool => $media->isImage() && ! $media->isDecorative() && blank($media->getAltText()))
            ->count();
    }

    /** Somebody sent the page for review and nobody has published it since. */
    #[Computed]
    public function isWaitingForReview(): bool
    {
        return PagesWaitingForReview::includes($this->record());
    }

    /**
     * Extender slots — only Page carries the `PagePublishStateData` contract the
     * `PublishPanelExtender` API expects (workspace/preview info from add-ons), so
     * non-Page records render no extensions.
     *
     * @return array<int, View|string>
     */
    #[Computed]
    public function extensions(): array
    {
        $record = $this->record();

        if (! $record instanceof Page) {
            return [];
        }

        $state = ResolvePagePublishStateAction::run($record);

        return collect(app()->tagged(PublishPanelExtender::TAG))
            ->map(fn (PublishPanelExtender $extender): View|string|null => $extender->extendPanel($state))
            ->filter()
            ->values()
            ->all();
    }

    public function publishNowAction(): Action
    {
        return Action::make('publishNow')
            ->label(__('capell-admin::publish_panel.publish_now'))
            ->icon('heroicon-m-rocket-launch')
            ->color('primary')
            ->button()
            ->extraAttributes(['class' => 'whitespace-nowrap'])
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::publish_panel.publish_now_heading'))
            ->modalDescription(fn (): string => SetupAdviceWarning::before(SetupAdviceWarning::for($this->record()), (string) __('capell-admin::publish_panel.publish_now_description')))
            ->modalSubmitActionLabel(__('capell-admin::publish_panel.publish_now'))
            ->visible(fn (): bool => $this->canPublish() && ! $this->viewData()->isLive())
            ->action(function (): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublicationTransitionResultData => PublishRecordAction::run($record, $actor),
                    'published_notification',
                );
            });
    }

    public function schedulePublishAction(): Action
    {
        return Action::make('schedulePublish')
            ->label(fn (): string => $this->viewData()->isScheduled()
                ? __('capell-admin::publish_panel.reschedule')
                : __('capell-admin::publish_panel.set_date'))
            ->icon('heroicon-m-calendar')
            ->link()
            ->visible(fn (): bool => $this->canPublish())
            ->modalDescription(fn (): ?string => SetupAdviceWarning::for($this->record()))
            ->fillForm(fn (): array => [
                'publish_at' => $this->viewData()->goesLiveAt?->toDateTimeString(),
            ])
            ->schema([
                ScheduleDateTimePicker::make('publish_at')
                    ->label(__('capell-admin::publish_panel.schedule'))
                    ->zone(fn (): string => $this->viewData()->timezone),
            ])
            ->action(function (array $data): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublicationTransitionResultData => ScheduleRecordPublishAction::run(
                        $record,
                        $actor,
                        CarbonImmutable::parse((string) $data['publish_at']),
                    ),
                    'scheduled_publish_notification',
                    (string) $data['publish_at'],
                );
            });
    }

    public function setExpiryAction(): Action
    {
        return $this->unpublishDateAction(Action::make('setExpiry'))
            ->label(__('capell-admin::publish_panel.edit'))
            ->tooltip(__('capell-admin::publish_panel.edit'))
            ->icon('heroicon-m-pencil')
            ->iconButton()
            ->visible(fn (): bool => $this->canEditUnpublishDate() && $this->viewData()->hasScheduledUnpublish());
    }

    /**
     * Offered in the footer menu while a live or scheduled record has no unpublish date, because
     * the "Unpublishes on" row only appears once a real date is set.
     */
    public function scheduleUnpublishAction(): Action
    {
        return $this->unpublishDateAction(Action::make('scheduleUnpublish'))
            ->label(__('capell-admin::publish_panel.schedule_unpublish'))
            ->icon('heroicon-m-calendar-days')
            ->color('gray')
            ->visible(fn (): bool => $this->canEditUnpublishDate() && ! $this->viewData()->hasScheduledUnpublish());
    }

    public function revertToDraftAction(): Action
    {
        return Action::make('revertToDraft')
            ->label(__('capell-admin::publish_panel.switch_to_draft'))
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->link()
            ->visible(fn (): bool => $this->canEdit() && $this->viewData()->isPublishable() && ! $this->viewData()->isDraft() && ! $this->changesNeedReview())
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::publish_panel.switch_to_draft'))
            ->modalDescription(__('capell-admin::publish_panel.switch_to_draft_confirmation'))
            ->action(function (): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublicationTransitionResultData => RevertRecordToDraftAction::run($record, $actor),
                    'reverted_to_draft_notification',
                );
            });
    }

    public function unpublishAction(): Action
    {
        return Action::make('unpublish')
            ->label(__('capell-admin::button.unpublish'))
            ->icon('heroicon-m-eye-slash')
            ->color('gray')
            ->button()
            ->extraAttributes(['class' => 'whitespace-nowrap'])
            ->visible(fn (): bool => $this->canPublish() && $this->viewData()->isLive())
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::button.unpublish'))
            ->modalDescription(__('capell-admin::message.unpublish_page_confirmation'))
            ->action(function (): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublicationTransitionResultData => UnpublishRecordAction::run($record, $actor),
                    'unpublished_notification',
                );
            });
    }

    public function cancelScheduledUnpublishAction(): Action
    {
        return Action::make('cancelScheduledUnpublish')
            ->label(__('capell-admin::button.cancel_scheduled_unpublish'))
            ->icon('heroicon-m-x-mark')
            ->color('gray')
            ->link()
            ->visible(fn (): bool => $this->canEdit() && $this->viewData()->isPublishable() && $this->viewData()->hasScheduledUnpublish() && ! $this->changesNeedReview())
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::button.cancel_scheduled_unpublish'))
            ->modalDescription(__('capell-admin::message.cancel_scheduled_unpublish_confirmation'))
            ->action(function (): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublishVisibilityActionResultData => CancelScheduledRecordUnpublishAction::run($record, $actor),
                    'scheduled_unpublish_cancelled_notification',
                );
            });
    }

    public function toggleStatusAction(): Action
    {
        return Action::make('toggleStatus')
            ->label(fn (): string => $this->viewData()->isEnabled()
                ? __('capell-admin::publish_panel.deactivate')
                : __('capell-admin::publish_panel.activate'))
            ->icon(fn (): string => $this->viewData()->isEnabled() ? 'heroicon-m-pause-circle' : 'heroicon-m-play-circle')
            ->color('gray')
            ->button()
            ->visible(fn (): bool => $this->canEdit() && $this->viewData()->isStatusable())
            ->action(function (): void {
                $record = $this->record();

                if (! $record instanceof Statusable) {
                    return;
                }

                $actor = $this->actor();

                if (! $actor instanceof AuthenticatedUser) {
                    return;
                }

                $this->afterChange(
                    ToggleRecordStatusAction::run($record, $actor),
                    $record->isEnabled() ? 'deactivated_notification' : 'activated_notification',
                );
            });
    }

    public function render(): View
    {
        return view('capell-admin::livewire.publish-status-panel');
    }

    /**
     * Whether the current user may run any publish action — drives whether the
     * footer action bar and inline reveal links render at all.
     */
    public function canManage(): bool
    {
        return $this->canEdit();
    }

    /**
     * The footer's publish actions. The page editor offers them in its Publish
     * button's menu instead, so a page's panel shows its status only.
     */
    public function showsActionBar(): bool
    {
        return $this->canEdit() && ! $this->record() instanceof Page;
    }

    /** The top of a page's form says where it stands and when it goes live, and has every button for that. */
    public function isPage(): bool
    {
        return is_a($this->recordClass, Pageable::class, true);
    }

    public function showsVersionHistoryLink(): bool
    {
        return self::linksToHistoryOf($this->record());
    }

    public function pageUrlRecoveryInstruction(): string
    {
        $user = $this->actor();
        $record = $this->record();
        if (! $user instanceof AuthenticatedUser || ! $record instanceof Page || ! $this->canEdit()) {
            return __('capell-admin::publish_panel.blocker_ask_editor');
        }

        $gate = Gate::forUser($user);
        if (! $gate->allows('viewAny', PageUrl::class)) {
            return __('capell-admin::publish_panel.blocker_ask_editor');
        }

        foreach (SiteAccess::current()->query(PageUrl::class)
            ->where('pageable_type', $record->getMorphClass())
            ->where('pageable_id', $record->getKey())
            ->where('site_id', $record->site_id)
            ->where(fn (Builder $query) => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect))
            ->status(false)
            ->whereHas('language')
            ->with('site')
            ->lazy() as $url) {
            if ($gate->allows('view', $url) && $gate->allows('update', $url)) {
                return __('capell-admin::publish_panel.blocker_next_url_enable');
            }
        }

        return $gate->allows('create', PageUrl::class)
            ? __('capell-admin::publish_panel.blocker_next_url_active_missing')
            : __('capell-admin::publish_panel.blocker_ask_editor');
    }

    private function blockerMessage(string $check): string
    {
        return match ($check) {
            'publishing.blueprint.missing' => __('capell-admin::publish_panel.blocker_blueprint_missing'),
            'publishing.layout.missing' => __('capell-admin::publish_panel.blocker_layout_missing'),
            'publishing.translation.missing' => __('capell-admin::publish_panel.blocker_translation_missing'),
            'publishing.url.active-missing' => __('capell-admin::publish_panel.blocker_url_active_missing'),
            default => __('capell-admin::publish_panel.blocker_unknown'),
        };
    }

    /**
     * What to do about a blocker. Someone who cannot make the change is told to ask an editor.
     */
    private function blockerFix(string $check, ?string $remediation = null): string
    {
        $askEditor = __('capell-admin::publish_panel.blocker_ask_editor');

        if ($check === 'publishing.url.active-missing') {
            $instruction = $this->pageUrlRecoveryInstruction();

            return $instruction === $askEditor ? $askEditor : ($remediation ?? $instruction);
        }

        if (! $this->canEdit()) {
            return $askEditor;
        }

        return $remediation ?? match ($check) {
            'publishing.blueprint.missing' => __('capell-admin::publish_panel.blocker_next_blueprint_missing'),
            'publishing.layout.missing' => __('capell-admin::publish_panel.blocker_next_layout_missing'),
            'publishing.translation.missing' => __('capell-admin::publish_panel.blocker_next_translation_missing'),
            default => $askEditor,
        };
    }

    /**
     * A copy staged for review has its translations and addresses in its workspace, and looks
     * without any from outside it.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function inRecordContext(Closure $callback): mixed
    {
        /** @var class-string<Model> $class */
        $class = $this->recordClass;

        return PageReviewGuard::runForRecordKey($class, $this->recordId, $callback);
    }

    private function record(): Model
    {
        /** @var class-string<Model> $class */
        $class = $this->recordClass;

        throw_unless(
            is_a($class, Model::class, true)
                && (is_a($class, Publishable::class, true) || is_a($class, Statusable::class, true)),
            InvalidArgumentException::class,
            sprintf('[%s] must be a publishable or statusable model.', $class),
        );

        $record = PageReviewGuard::runForRecordKey($class, $this->recordId, fn (): Model => $class::query()->findOrFail($this->recordId));
        $gate = Gate::forUser($this->actor());
        $policy = $gate->getPolicyFor($record);

        // A global Gate bypass or Filament's fallback can allow policy-less models.
        throw_unless(is_object($policy) && is_callable([$policy, 'view']), AuthorizationException::class);
        $gate->authorize('view', $record);

        return $record;
    }

    private function unpublishDateAction(Action $action): Action
    {
        return $action
            ->fillForm(fn (): array => [
                'unpublish_at' => $this->viewData()->expiresAt?->toDateTimeString(),
            ])
            ->schema([
                ScheduleDateTimePicker::make('unpublish_at')
                    ->label(__('capell-admin::publish_panel.expires'))
                    ->zone(fn (): string => $this->viewData()->timezone),
            ])
            ->action(function (array $data): void {
                $this->perform(
                    fn (Model&Publishable $record, AuthenticatedUser $actor): PublicationTransitionResultData => ScheduleRecordUnpublishAction::run(
                        $record,
                        $actor,
                        CarbonImmutable::parse((string) $data['unpublish_at']),
                    ),
                    'scheduled_unpublish_notification',
                    (string) $data['unpublish_at'],
                );
            });
    }

    private function canEditUnpublishDate(): bool
    {
        return $this->canPublish() && ($this->viewData()->isLive() || $this->viewData()->isScheduled());
    }

    private function actor(): ?AuthenticatedUser
    {
        $user = auth()->user();

        return $user instanceof AuthenticatedUser ? $user : null;
    }

    /**
     * Taking a page visitors see back to draft, or keeping it past its expiry,
     * changes what visitors see, so it needs review when edits to the page do,
     * and a staged copy frozen for review keeps its dates as reviewed.
     */
    private function changesNeedReview(): bool
    {
        return PageReviewGuard::refusesPublicationChange($this->actor(), $this->record());
    }

    private function canEdit(): bool
    {
        $user = $this->actor();

        return $user instanceof AuthenticatedUser && Gate::forUser($user)->allows('update', $this->record());
    }

    /** The same question the server asks before it puts a record live, schedules it or takes it down. */
    private function canPublish(): bool
    {
        $user = $this->actor();

        return $user instanceof AuthenticatedUser
            && $this->canEdit()
            && $this->viewData()->isPublishable()
            && PublishAbility::allows($user, $this->record());
    }

    /**
     * Resolve the actor, run the given publish mutation against the record, and
     * refresh when it changed or say so when it was refused.
     *
     * @param  callable(Model&Publishable, AuthenticatedUser): (PublicationTransitionResultData|PublishVisibilityActionResultData)  $runner
     */
    private function perform(callable $runner, string $messageKey, ?string $scheduledFor = null): void
    {
        $actor = $this->actor();

        if (! $actor instanceof AuthenticatedUser) {
            return;
        }

        $record = $this->record();

        if (! $record instanceof Publishable) {
            return;
        }

        $before = $this->inRecordContext(static fn (): int => RecordSaves::latest($record));
        $result = $runner($record, $actor);
        $after = $this->inRecordContext(fn (): int => RecordSaves::latest($this->record()));

        $this->afterChange($result, $messageKey, $scheduledFor);

        if ($after !== $before) {
            $this->dispatch('editor-record-changed-here', recordId: $this->recordId, before: $before, after: $after);
        }
    }

    private function invalidateComputedState(): void
    {
        unset($this->viewData, $this->readiness, $this->extensions, $this->blockers, $this->imagesMissingAlt, $this->isWaitingForReview);
    }

    private function afterChange(
        PublicationTransitionResultData|PublishVisibilityActionResultData $result,
        string $messageKey,
        ?string $scheduledFor = null,
    ): void {
        $changed = $result instanceof PublicationTransitionResultData
            ? $result->changed()
            : $result->changed;

        if (! $changed) {
            Notification::make()
                ->warning()
                ->title(__('capell-admin::message.publication_change_refused'))
                ->send();

            return;
        }

        $this->invalidateComputedState();

        Notification::make()
            ->title(__('capell-admin::message.' . $messageKey))
            ->body($scheduledFor === null ? null : ScheduleTime::confirm(CarbonImmutable::parse($scheduledFor), $this->viewData()->timezone))
            ->success()
            ->send();

        if ($this->record() instanceof Page) {
            $this->dispatch('page-publish-state-changed', pageId: $this->recordId);
        }

        $this->dispatch('refresh-alerts');
        $this->dispatch('$refresh');
    }
}
