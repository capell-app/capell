<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Actions\Users\ResolveAdminLocaleForUserAction;
use Capell\Admin\Support\Locale\SiteOwnLocale;
use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Actions\PageDrafts\DiscardPageDraftAction;
use Capell\Core\Actions\PageDrafts\SavePageDraftAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Opens the page form on the page's one draft, which everybody who may edit the page shares, and saves it there when
 * somebody presses Save draft. What is typed and not saved is never put in it: that stays with whoever typed it.
 */
trait SharesPageDraft
{
    /** The draft this form shows, or null when the page had none. */
    #[Locked]
    public ?string $pageDraftRevision = null;

    /** The page form's part of that draft. Another editor that saves its own part does not get in this form's way. */
    #[Locked]
    public ?string $pageDraftFormHash = null;

    /** @var array<string, string> What other editors of the page kept in the draft when it was opened here, by part. */
    #[Locked]
    public array $otherPartsSeen = [];

    /** @var list<string> The names of those parts that a colleague changed since, and this person has not opened yet. */
    #[Locked]
    public array $unseenParts = [];

    /** The colleague who did. */
    #[Locked]
    public string $unseenPartsBy = '';

    /** Whether this form was restored over a draft with a colleague's words in it, which they have not had back yet. */
    #[Locked]
    public bool $replacesColleaguesWords = false;

    /** @var array<string, string> What changed on the live page since the draft, while this person is asked about it. */
    #[Locked]
    public array $liveChanges = [];

    /** The way of saving that was refused because of those changes. */
    #[Locked]
    public string $refusedSave = 'save';

    /**
     * What changed on the live page since the draft in this form was started, and nobody has chosen to replace yet.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $liveChangesSinceDraft = [];

    /** Set when this form cannot take the page's draft, such as after the page got another kind of content. */
    #[Locked]
    public bool $cannotShowDraft = false;

    /** @var list<string> */
    private array $acceptedLiveChanges = [];

    /** The draft that this request put live, so that the editor in the form knows it as its own. */
    private ?string $publishedDraftRevision = null;

    private ?PageDraft $shownPageDraft = null;

    private bool $hasLookedForPageDraft = false;

    /** Puts the draft's words on the page for another editor of the page, which is publishing the whole draft. */
    #[Unexposed]
    public function writeDraftToPage(): void
    {
        $lock = $this->conflictingContentLock();

        $refusal = match (true) {
            $lock->isBlocked() && ! $this->goesLiveByItself() => __('capell-admin::message.content_lock_not_saved', ['name' => ResolveContentLockHolderNameAction::run($lock->owner())]),
            $this->editsNeedReview() => __('capell-admin::message.page_changes_need_review'),
            $this->cannotShowDraft => __('capell-admin::page_drafts.form_not_ready'),
            $this->saveChangesAddresses() && PageReviewGuard::requiresReviewIncludingDescendants($this->currentUser(), $this->record) => __('capell-admin::message.page_address_needs_review'),
            default => null,
        };
        throw_if($refusal !== null, PageDraftNotPublishedException::class, is_string($refusal) ? $refusal : '');

        $this->wasSavedInThisRequest = false;
        parent::save(shouldRedirect: false, shouldSendSavedNotification: false);

        throw_unless($this->wasSavedInThisRequest, PageDraftNotPublishedException::class, (string) __('capell-admin::page_drafts.form_not_ready'));
    }

    /**
     * An editor that stands in this form saved its own part of the draft. The form goes on from that draft, so its one Save
     * takes both. Whatever else changed in it is not this person's, and stays for the save to ask about.
     */
    #[On('page-draft-saved-in-editor')]
    public function goOnFromDraftOfEditor(int $pageId, string $revision): void
    {
        if (! $this->usesPageDraft() || (int) $this->record->getKey() !== $pageId) {
            return;
        }

        $draft = PageDraft::of($this->record);
        $actor = auth()->user();

        if (! $draft instanceof PageDraft || ! $actor instanceof User || $draft->revision !== $revision
            || (string) $draft->saved_by !== (string) $actor->getAuthIdentifier()
            || $this->hashOfForm($draft) !== $this->pageDraftFormHash) {
            return;
        }

        $this->rememberUnseenParts($draft, $actor);
        $this->showPageDraft($draft);
    }

    /** Whether what this form saves goes to the page itself: not to a staged copy, and not to a review. */
    protected function publishesPageDraft(): bool
    {
        return $this->usesPageDraft() && ! $this->editsNeedReview();
    }

    /** Whether this form opens on the page's draft: not for a staged copy, nor for changes that are held in one. */
    protected function usesPageDraft(): bool
    {
        return ! $this->isTrashedRecord() && ! $this->isWorkspaceRow() && ! $this->stagesEdits() && auth()->user() instanceof User;
    }

    /** Whether Save draft leaves the page as it is, because visitors see it or will. */
    protected function keepsDraftBesidePage(): bool
    {
        return $this->usesPageDraft()
            && ($this->hasVisibilityState(PublishVisibilityStateEnum::published) || $this->editsNeedReview());
    }

    /** Whether the draft being published now goes live at its date, with nobody at the screen. */
    protected function goesLiveByItself(): bool
    {
        return resolve(PageDraftParts::class)->publishing()?->isDue() === true;
    }

    protected function openPageDraft(): void
    {
        if (! $this->usesPageDraft()) {
            return;
        }

        $draft = PageDraft::of($this->record);
        $form = KeptPageForm::shared($draft);
        $this->showPageDraft($draft, isOpening: true);

        if (! $draft instanceof PageDraft || ! $form instanceof KeptPageForm) {
            return;
        }

        $this->cannotShowDraft = ! $this->showKeptForm($form);
        $this->liveChangesSinceDraft = $this->changedSinceDraft($draft);
    }

    /** Saves the form in the page's draft, where everybody who may edit the page finds it. The live page stays as it is. */
    protected function keepFormInPageDraft(): bool
    {
        if ($this->isFormRefused(reviews: false) || ! $this->hasEveryUpload()) {
            return false;
        }

        try {
            $this->runInRecordContext(function (): void {
                $kept = KeptPageForm::shared($this->pageDraft())->payload ?? [];
                $this->savePageDraft([
                    ...$this->formToKeep(),
                    // It still replaces what somebody changed on the live page, so whoever publishes it is asked.
                    ...($this->liveChangesSinceDraft === [] ? [] : Arr::only($kept, [PageFormDraftPart::VERSION_KEY, PageFormDraftPart::SAVED_AT_KEY])),
                ]);

                // Continued work that a colleague's save came after: whoever publishes it from this tab is asked as well.
                if ($this->editorSinceContinued() !== null && $this->pageDraft() instanceof PageDraft) {
                    $this->liveChangesSinceDraft = $this->changedSinceDraft($this->pageDraft());
                }

                $this->discardEditorScratchDraft();
            });
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $this->keepWords();
            $this->tellWhoChangedTheDraft($pageDraftSavedMeanwhileException->draft);

            return false;
        }

        $this->notifyEditorSaved();

        return true;
    }

    /** The form took words that began on another draft: whoever wrote in this one must not lose theirs to them. */
    protected function restoresOverPageDraft(): void
    {
        $this->replacesColleaguesWords = $this->usesPageDraft() && KeptPageForm::colleaguesOf($this->pageDraft(), auth()->id()) !== [];
    }

    /** After a change to the page itself in this tab, such as its dates, the draft goes on from the page as it is now. */
    protected function catchUpPageDraft(): void
    {
        if (! $this->usesPageDraft() || $this->liveChangesSinceDraft !== [] || $this->pageDraftRevision === null) {
            return;
        }

        $this->withAutosavesLocked(function (): void {
            $draft = PageDraft::of($this->record, lock: true);
            $form = $draft?->part(PageFormDraftPart::KEY);

            if ($form === null || $draft?->revision !== $this->pageDraftRevision) {
                return;
            }

            $base = Arr::only($this->autosaveBase(), [PageFormDraftPart::VERSION_KEY, PageFormDraftPart::SAVED_AT_KEY]);
            $draft->forceFill(['parts' => [...$draft->parts ?? [], PageFormDraftPart::KEY => [...$form, ...$base]]])->save();
            $this->showPageDraft($draft);
        });
    }

    protected function showPageDraft(?PageDraft $draft, bool $isOpening = false): void
    {
        $this->shownPageDraft = $draft;
        $this->hasLookedForPageDraft = true;
        $this->pageDraftRevision = $draft?->revision;
        $this->pageDraftFormHash = $this->hashOfForm($draft);

        if ($isOpening || ! $draft instanceof PageDraft) {
            $this->sawOtherParts($draft);
        }

        if (! $draft instanceof PageDraft) {
            $this->liveChangesSinceDraft = [];
            $this->cannotShowDraft = false;
        }
    }

    /**
     * Shows the draft after a change to the page's dates. That is no look at what a colleague saved in it meanwhile, so
     * the form then still goes on from the draft it was opened on.
     */
    protected function showPageDraftAfterDates(): void
    {
        $draft = PageDraft::of($this->record);

        if ($draft?->revision === $this->pageDraftRevision) {
            $this->showPageDraft($draft);

            return;
        }

        $this->hasLookedForPageDraft = false;
    }

    /**
     * Whether the draft has something of a colleague that was not in it when it was opened here. Saving the form leaves
     * that as it is, so it goes on. Whoever puts the draft live, dates it or throws it away does that to all of it.
     */
    protected function hasUnseenParts(): bool
    {
        if ($this->unseenParts === []) {
            return false;
        }

        $this->keepWords(onlyUnsaved: true);

        Notification::make('page-draft-unseen')
            ->warning()
            ->title(__('capell-admin::page_drafts.saved_meanwhile', ['name' => $this->unseenPartsBy]))
            ->body(__('capell-admin::page_drafts.unseen_body', ['changes' => implode(', ', $this->unseenParts)]))
            ->actions([$this->lookAtChangesAction(PageDraft::of($this->record))])
            ->persistent()
            ->send();

        return true;
    }

    /**
     * Saves the form together with everything else in the page's draft, or nothing.
     *
     * @param  string  $save  the way of saving, to go on with when this person accepts what changed on the live page
     */
    protected function publishPageDraft(string $save, bool $makesVisible = false): bool
    {
        if ($this->hasUnseenParts()) {
            return false;
        }

        /** @var User $actor */
        $actor = auth()->user();
        $accepted = $this->acceptedLiveChanges;
        $this->acceptedLiveChanges = [];
        $unseen = array_diff_key($this->liveChangesSinceDraft, array_flip($accepted));

        if ($unseen !== []) {
            $this->keepWords();
            $this->askAboutLiveChanges($unseen, $save);

            return false;
        }

        $form = $this->data;
        $this->wasGoingLive = $makesVisible || $this->hasVisibilityState(PublishVisibilityStateEnum::published);

        try {
            $this->recordingOneVersion(fn () => $this->runInRecordContext(function () use ($actor, $accepted, $makesVisible): void {
                // A page that moves takes its turn in the page tree before anything locks the page itself.
                $this->lockStored();
                $this->giveReplacedWordsBack(PageDraft::of($this->record, lock: true));

                PublishPageDraftAction::run(
                    $this->record,
                    $actor,
                    $this->pageDraftRevision,
                    $accepted,
                    [PageFormDraftPart::KEY => function (): void {
                        // The form says that it saved while it is being written.
                        $this->publishedDraftRevision = $this->pageDraftRevision;
                        parent::save(shouldRedirect: false, shouldSendSavedNotification: false);
                        throw_unless($this->wasSavedInThisRequest, Halt::class);
                    }],
                    $makesVisible,
                );
            }));
        } catch (Halt) {
            return false;
        } catch (PageDraftSavedMeanwhileException|AuthorizationException|PageDraftNotPublishedException $exception) {
            // The form was written and then undone: what it names now was never stored. It goes back before anything keeps it.
            $this->data = $form;
            $this->record->refresh();
            $this->wasSavedInThisRequest = false;

            $this->keepWords();

            match (true) {
                $exception instanceof PageDraftSavedMeanwhileException => $this->tellWhoChangedTheDraft($exception->draft),
                $exception instanceof PageDraftNotPublishedException => $this->tellWhyNothingWasPublished($exception, $save),
                default => Notification::make('page-publish-not-allowed')->warning()->title($exception->getMessage())->send(),
            };

            return false;
        }

        // Something undid the save after the form was written, without an error: nothing of it is live.
        if (! $this->wasSavedInThisRequest) {
            $this->data = $form;
            $this->record->refresh();

            // Inside a larger save, such as Schedule, this is undone with it: a draft written here would be gone
            // again, and the form would name one that is not there.
            if (! $this->isInsideOneSave) {
                $this->keepWords();
            }

            $messageId = 'page-save-undone-' . Str::uuid();
            $this->rememberNotSaved('page-save-undone', $messageId);

            Notification::make($messageId)
                ->warning()
                ->title(__('capell-admin::message.save_undone'))
                ->body(__('capell-admin::message.save_undone_body'))
                ->persistent()
                ->send();

            return false;
        }

        $this->record->refresh();
        $this->showPageDraft(null);
        $this->replacesColleaguesWords = false;
        $this->notSavedBecauseOf = null;
        $this->liveChanges = [];
        // The words are in the page now. Keeping them again would make a draft of what is live.
        $this->wordsAreNotKept = false;

        return true;
    }

    /** Throws the whole draft away, with what other editors of the page keep in it. */
    protected function discardPageDraft(): bool
    {
        if ($this->hasUnseenParts()) {
            return false;
        }

        try {
            /** @var User $actor */
            $actor = auth()->user();
            $this->withAutosavesLocked(function () use ($actor): void {
                $this->giveWordsBack(PageDraft::of($this->record, lock: true));
                DiscardPageDraftAction::run($this->record, $actor, (string) $this->pageDraftRevision);
            });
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
            ->actions([$draft instanceof PageDraft ? $this->lookAtChangesAction($draft) : $this->reloadAction()])
            ->persistent()
            ->send();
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

    /** @return array<string, string> */
    private function changedSinceDraft(PageDraft $draft): array
    {
        $changes = [];

        foreach ($this->record->getConnection()->transaction(fn (): array => resolve(PageFormDraftPart::class)->changedSince($this->record, $draft->part(PageFormDraftPart::KEY) ?? [])) as $change => $name) {
            $changes[PageFormDraftPart::KEY . ':' . $change] = $name;
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $form
     *
     * @throws PageDraftSavedMeanwhileException when somebody saved other words in the draft
     */
    private function savePageDraft(array $form): void
    {
        /** @var User $actor */
        $actor = auth()->user();

        try {
            $draft = $this->storeInPageDraft($actor, $form, $this->pageDraftRevision);
        } catch (PageDraftSavedMeanwhileException $pageDraftSavedMeanwhileException) {
            $newer = $this->hashOfForm($pageDraftSavedMeanwhileException->draft);
            // When its words were published there is nothing left that these could replace. They remember which page they
            // were typed on, so whoever opens them is asked about the newer one. A draft that was dropped stays dropped.
            $wasPublished = $newer === null && $this->savesSinceOpen() !== [];
            throw_if($newer !== $this->pageDraftFormHash && ! $wasPublished, $pageDraftSavedMeanwhileException);
            $this->rememberUnseenParts($pageDraftSavedMeanwhileException->draft, $actor);

            $draft = $this->storeInPageDraft($actor, $form, $pageDraftSavedMeanwhileException->draft?->revision);
        }

        $this->replacesColleaguesWords = false;
        $this->showPageDraft($draft);
        $this->rememberWhereWordsAre();
    }

    /** The form goes on from a draft somebody saved another part in. Asked now: once the form is saved, this person saved it last. */
    private function rememberUnseenParts(?PageDraft $draft, User $actor): void
    {
        $changed = array_diff_assoc($this->printsOfOtherParts($draft), $this->otherPartsSeen);

        if (! $draft instanceof PageDraft || $changed === []) {
            return;
        }

        // Their own change in another tab. More than one part can hold a colleague's change that was saved before it.
        if (count($changed) === 1 && (string) $draft->saved_by === (string) $actor->getAuthIdentifier()) {
            $this->sawOtherParts($draft);

            return;
        }

        $kinds = resolve(PageDraftParts::class)->all();
        $this->unseenParts = array_map(
            static fn (string $key): string => isset($kinds[$key]) ? $kinds[$key]->name() : $key,
            array_keys($changed),
        );
        $this->unseenPartsBy = $this->nameOf($draft->savedBy);
    }

    private function sawOtherParts(?PageDraft $draft): void
    {
        $this->otherPartsSeen = $this->printsOfOtherParts($draft);
        $this->unseenParts = [];
        $this->unseenPartsBy = '';
    }

    /** @return array<string, string> */
    private function printsOfOtherParts(?PageDraft $draft): array
    {
        return array_map(
            static fn (array $part): string => hash('xxh128', (string) json_encode($part)),
            Arr::except($draft->parts ?? [], PageFormDraftPart::KEY),
        );
    }

    /**
     * Opens the page again on the draft as it is now, where the changes show: in the editor for the layout when only that
     * was changed and this person may open it, otherwise in the form. What was typed and not saved is offered in the form.
     */
    private function lookAtChangesAction(?PageDraft $draft): Action
    {
        $action = $this->reloadAction()->label(__('capell-admin::page_drafts.look_at_changes'));
        $url = $this->onlyOtherPartsChanged($draft) && $this->record instanceof Page
            ? resolve(ResolvePageEditorProviderAction::class)->offeredWordsEditor($this->record)?->url
            : null;

        return $url === null ? $action : $action->url($url);
    }

    /** Whether the draft has the words this form knows, and something else in it was changed. */
    private function onlyOtherPartsChanged(?PageDraft $draft): bool
    {
        return $draft instanceof PageDraft
            && $this->hashOfForm($draft) === $this->pageDraftFormHash
            && ($this->unseenParts !== [] || array_diff_assoc($this->printsOfOtherParts($draft), $this->otherPartsSeen) !== []);
    }

    /**
     * Says who wrote in the form. When it takes the place of a colleague's words, they get theirs back in the same
     * transaction, so there is no moment without a copy.
     *
     * @param  array<string, mixed>  $form
     */
    private function storeInPageDraft(User $actor, array $form, ?string $revision): ?PageDraft
    {
        return $this->withAutosavesLocked(function () use ($actor, $form, $revision): ?PageDraft {
            $before = PageDraft::of($this->record, lock: true);

            $this->giveReplacedWordsBack($before);
            $keptBefore = KeptPageForm::shared($before);
            // Opening somebody's draft and changing nothing does not make it yours.
            $isUnchanged = $keptBefore !== null && $this->withLanguagesOfRecord($this->withoutAutosaveMeta($keptBefore->payload)) === $this->withoutAutosaveMeta($form);
            $wrote = $isUnchanged ? [] : [(string) $actor->getAuthIdentifier()];
            $form[KeptPageForm::WRITERS_KEY] = ! $isUnchanged && ($this->replacesColleaguesWords || $keptBefore === null)
                ? $wrote
                : array_values(array_unique([...KeptPageForm::writersOf($before), ...$wrote]));

            return SavePageDraftAction::run($this->record, $actor, [PageFormDraftPart::KEY => $form], $revision);
        });
    }

    private function giveReplacedWordsBack(?PageDraft $draft): void
    {
        if ($this->replacesColleaguesWords) {
            $this->giveWordsBack($draft);
        }
    }

    private function hashOfForm(?PageDraft $draft): ?string
    {
        return KeptPageForm::shared($draft)?->revision;
    }

    /**
     * Before this person drops a draft, the others who wrote in it get its words back as their own. The words of
     * somebody whose account is gone stay with the person who drops them.
     */
    private function giveWordsBack(?PageDraft $draft): void
    {
        $form = KeptPageForm::shared($draft);

        if (! $draft instanceof PageDraft || ! $form instanceof KeptPageForm) {
            return;
        }

        $keepers = [];

        foreach (KeptPageForm::colleaguesOf($draft, auth()->id()) as $writer) {
            $keeper = $writer ?? auth()->user();

            if ($keeper instanceof Authenticatable) {
                $keepers[(string) $keeper->getAuthIdentifier()] = $keeper;
            }
        }

        foreach ($keepers as $keeper) {
            $this->keepForWriter($keeper, $form->payload, self::AUTOSAVE_CONTEXT . ':' . Str::uuid());
        }
    }

    /** @param  array<string, mixed>  $form */
    private function keepForWriter(Authenticatable $writer, array $form, string $context): void
    {
        // Their own words are looked for in the language they use the admin in, which may not be this person's.
        $locale = (string) $writer->getAuthIdentifier() === (string) auth()->id()
            ? app()->getLocale()
            : ResolveAdminLocaleForUserAction::run($writer instanceof Model ? $writer : null, resolve(SiteOwnLocale::class)->locale);

        SaveEditorScratchDraftAction::run(
            record: $this->record,
            user: $writer,
            locale: $locale,
            context: $context,
            payload: $form,
            ttlMinutes: SaveEditorScratchDraftAction::KEPT_TTL_MINUTES,
        );
    }

    private function tellWhyNothingWasPublished(PageDraftNotPublishedException $exception, string $save): void
    {
        if ($exception->changedSince === []) {
            Notification::make('page-draft-not-published')->warning()->title($exception->getMessage())->persistent()->send();

            return;
        }

        $this->askAboutLiveChanges([...$this->liveChangesSinceDraft, ...$exception->changedSince], $save);
    }

    /** @param  array<string, string>  $changes */
    private function askAboutLiveChanges(array $changes, string $save): void
    {
        $this->liveChanges = $changes;
        $this->refusedSave = $save;
        // In place of the button that was pressed: beneath it the question would not be found, and nobody would be asked.
        $this->mountedActions === [] ? $this->mountAction('publishOverLiveChanges') : $this->replaceMountedAction('publishOverLiveChanges');
    }

    private function nameOf(mixed $person): string
    {
        $name = data_get($person, 'name');

        return is_string($name) && $name !== '' ? $name : (string) __('capell-admin::scratch_drafts.someone');
    }
}
