<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Actions\Pages\AdoptAutosaveAsPageDraftAction;
use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Livewire\Attributes\Locked;

/**
 * Keeps the page form in the page's one draft, which it shares with everybody who may publish the page and with
 * the page's other editors. Somebody whose changes need a review keeps their own words instead, and so does
 * somebody whose colleague saved the draft first: nobody's words are written over.
 */
trait SharesPageDraft
{
    /** The draft this form shows, or null when the page had none. */
    #[Locked]
    public ?string $pageDraftRevision = null;

    /** The page form's part of that draft. Another editor that saves its own part does not get in this form's way. */
    #[Locked]
    public ?string $pageDraftFormHash = null;

    /** @var array<string, string> What changed on the live page since the draft, while this person is asked about it. */
    #[Locked]
    public array $liveChanges = [];

    /** The way of saving that was refused because of those changes. */
    #[Locked]
    public string $refusedSave = 'save';

    /** @var list<string> */
    private array $acceptedLiveChanges = [];

    private ?PageDraft $shownPageDraft = null;

    private bool $hasLookedForPageDraft = false;

    /** Puts the draft's words on the page for another editor of the page, which is publishing the whole draft. */
    #[Unexposed]
    public function writeDraftToPage(): void
    {
        $kept = $this->ownAutosave();

        // Whoever publishes has seen what changed since, so the older words go in without the question.
        if ($this->autosaveIsStale) {
            $this->autosaveIsStale = false;
            throw_unless($kept !== null && $this->applyOwnAutosave($kept), PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.form_not_ready'));
        }

        $this->wasSavedInThisRequest = false;
        parent::save(shouldRedirect: false, shouldSendSavedNotification: false);

        throw_unless($this->wasSavedInThisRequest, PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.form_not_ready'));
    }

    /** Whether what this form saves goes to the page itself: not to a staged copy, and not to a review. */
    protected function publishesPageDraft(): bool
    {
        return ! $this->isTrashedRecord() && ! $this->isWorkspaceRow() && ! $this->editsNeedReview() && auth()->user() instanceof User;
    }

    /** Whether this form is kept in the shared draft, and not in this person's own words. */
    protected function usesPageDraft(): bool
    {
        return $this->scratchDraftContext === self::PAGE_DRAFT_CONTEXT && ! $this->openedForReading && $this->publishesPageDraft();
    }

    protected function openPageDraft(): void
    {
        if (! $this->publishesPageDraft()) {
            return;
        }

        AdoptAutosaveAsPageDraftAction::run($this->record);

        $this->scratchDraftContext = self::PAGE_DRAFT_CONTEXT;
        $this->showPageDraft(PageDraft::of($this->record));
    }

    /**
     * Keeps the form in the page's draft, or takes it out with null.
     *
     * @param  array<string, mixed>|null  $form
     *
     * @throws PageDraftSavedMeanwhileException when somebody saved other words, published the draft or threw it away
     */
    protected function savePageDraft(?array $form): void
    {
        /** @var User $actor */
        $actor = auth()->user();
        $parts = [PageFormDraftPart::KEY => $form];

        try {
            $draft = SavePageDraftAction::run($this->record, $actor, $parts, $this->pageDraftRevision);
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            throw_if($this->hashOfForm($pageDraftSavedMeanwhileException->draft) !== $this->pageDraftFormHash, $pageDraftSavedMeanwhileException);

            $draft = SavePageDraftAction::run($this->record, $actor, $parts, $pageDraftSavedMeanwhileException->draft?->revision);
        }

        $this->showPageDraft($draft);
    }

    /**
     * Saves the form together with everything else in the page's draft, or nothing.
     *
     * @param  string  $save  the way of saving, to go on with when this person accepts what changed on the live page
     */
    protected function publishPageDraft(string $save, bool $makesVisible = false): bool
    {
        /** @var User $actor */
        $actor = auth()->user();
        $accepted = $this->acceptedLiveChanges;
        $this->acceptedLiveChanges = [];
        $form = $this->data;

        try {
            $this->recordingOneVersion(fn () => $this->runInRecordContext(fn (): mixed => PublishPageDraftAction::run(
                $this->record,
                $actor,
                $this->pageDraftRevision,
                $accepted,
                [PageFormDraftPart::KEY => function (): void {
                    parent::save(shouldRedirect: false, shouldSendSavedNotification: false);
                    throw_unless($this->wasSavedInThisRequest, Halt::class);
                }],
                $makesVisible,
            )));
        } catch (Halt) {
            return false;
        } catch (PageDraftSavedMeanwhileException $exception) {
            $this->data = $form;
            $this->keepWordsNextToDraft($exception->draft);
        } catch (AuthorizationException $exception) {
            Notification::make('page-publish-not-allowed')->warning()->title($exception->getMessage())->send();
        } catch (PageDraftNotPublishedException $exception) {
            $this->tellWhyNothingWasPublished($exception, $save);
        }

        if (isset($exception)) {
            // The form was written and then undone, so its new pictures have no file at their new address.
            $this->data = $form;
            $this->record->refresh();
            $this->wasSavedInThisRequest = false;

            return false;
        }

        $this->record->refresh();
        $this->showPageDraft(null);
        $this->notSavedBecauseOf = null;
        $this->liveChanges = [];

        return true;
    }

    /** Throws the whole draft away, with what other editors of the page keep in it. */
    protected function discardPageDraft(): bool
    {
        try {
            /** @var User $actor */
            $actor = auth()->user();
            DiscardPageDraftAction::run($this->record, $actor, (string) $this->pageDraftRevision);
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $this->tellWhoChangedTheDraft($pageDraftSavedMeanwhileException->draft);

            return false;
        }

        $this->showPageDraft(null);

        return true;
    }

    protected function tellWhoChangedTheDraft(?PageDraft $draft): void
    {
        Notification::make('page-draft-saved-meanwhile')
            ->warning()
            ->title($draft instanceof PageDraft
                ? __('capell-admin::page_drafts.saved_meanwhile', ['name' => $this->nameOf($draft->savedBy)])
                : __('capell-admin::page_drafts.gone_meanwhile'))
            ->body(__('capell-admin::page_drafts.saved_meanwhile_body'))
            ->actions([$this->reloadAction()])
            ->persistent()
            ->send();
    }

    /** Says that the form shows a draft, whose it is, and what else is in it. */
    protected function pageDraftNotice(): Callout
    {
        return Callout::make(__('capell-admin::page_drafts.notice_title'))
            ->description(fn (): string => $this->pageDraftSummary())
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('info')
            ->visible(fn (): bool => $this->usesPageDraft() && ! $this->autosaveIsStale && $this->pageDraft() instanceof PageDraft)
            ->extraAttributes(['class' => 'mb-8', 'data-capell-page-draft' => true]);
    }

    protected function pageDraftSummary(): string
    {
        $draft = $this->pageDraft();

        if (! $draft instanceof PageDraft) {
            return '';
        }

        $savedBy = $this->nameOf($draft->savedBy);
        $startedBy = $this->nameOf($draft->startedBy);
        $time = (string) $draft->saved_at?->diffForHumans();
        $known = resolve(PageDraftParts::class)->all();
        $others = array_diff(array_keys($draft->parts ?? []), [PageFormDraftPart::KEY]);

        return implode(' ', array_filter([
            (string) ($savedBy === $startedBy
                ? __('capell-admin::page_drafts.saved_by', ['name' => $savedBy, 'time' => $time])
                : __('capell-admin::page_drafts.started_and_saved_by', ['starter' => $startedBy, 'name' => $savedBy, 'time' => $time])),
            $others === [] ? null : (string) __('capell-admin::page_drafts.also_has', [
                'parts' => implode(', ', array_map(static fn (string $key): string => isset($known[$key]) ? $known[$key]->name() : $key, $others)),
            ]),
        ]));
    }

    /** @return list<string> the other pages that change for visitors when this draft goes live */
    protected function pagesPublishedWithDraft(): array
    {
        $draft = $this->publishesPageDraft() ? $this->pageDraft() : null;

        return $draft instanceof PageDraft ? resolve(PageDraftParts::class)->otherPages($this->record, $draft) : [];
    }

    protected function pageDraft(): ?PageDraft
    {
        if (! $this->hasLookedForPageDraft) {
            $this->shownPageDraft = PageDraft::of($this->record);
            $this->hasLookedForPageDraft = true;
        }

        return $this->shownPageDraft;
    }

    private function showPageDraft(?PageDraft $draft): void
    {
        $this->shownPageDraft = $draft;
        $this->hasLookedForPageDraft = true;
        $this->pageDraftRevision = $draft?->revision;
        $this->pageDraftFormHash = $this->hashOfForm($draft);
        $this->autosavedAt = $draft?->saved_at?->toIso8601String();
    }

    private function hashOfForm(?PageDraft $draft): ?string
    {
        $form = $draft?->part(PageFormDraftPart::KEY);

        return $form === null ? null : hash('xxh128', (string) json_encode($form));
    }

    private function keepWordsNextToDraft(?PageDraft $newerDraft): void
    {
        $wasShared = $this->usesPageDraft();
        $this->saveScratchDraft();

        // Moving this person's words out of the shared draft has told them already.
        if ($wasShared === $this->usesPageDraft()) {
            $this->tellWhoChangedTheDraft($newerDraft);
        }
    }

    private function tellWhyNothingWasPublished(PageDraftNotPublishedException $exception, string $save): void
    {
        $this->saveScratchDraft();

        if ($exception->changedSince === []) {
            Notification::make('page-draft-not-published')->warning()->title($exception->getMessage())->persistent()->send();

            return;
        }

        $this->liveChanges = $exception->changedSince;
        $this->refusedSave = $save;
        $this->mountAction('publishOverLiveChanges');
    }

    private function nameOf(mixed $person): string
    {
        $name = data_get($person, 'name');

        return is_string($name) && $name !== '' ? $name : (string) __('capell-admin::scratch_drafts.someone');
    }
}
