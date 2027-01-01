<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Livewire\FormContent;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\PageDrafts\SavedSinceSentence;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Admin\Support\Publishing\SavingMoment;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Admin\Support\TypedWork\SecretFields;
use Capell\Admin\Support\TypedWork\TypedWorkStore;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Models\EditorScratchDraft;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Add this to an edit or create screen, and what somebody types there is kept for them alone until they save. Who
 * comes back is asked whether to continue. {@see EditPage} and {@see CreatePage} have their own, with drafts of a page.
 *
 * A save of the screen clears it. An action that stores the form in another way calls `forgetTypedWork()` afterwards.
 *
 * @property-read EditorScratchDraft|null $typedWorkLeftBehind
 */
trait KeepsTypedWork
{
    use KeepsImagesInDrafts;
    use KeepsUploadsInDrafts;
    use RestoresRecoveredFormState;

    private const string TYPED_IMAGES_KEY = '_capell_draft_images';

    /** What KeepsNewerSaves remembers of the form as it was opened, so that a save of continued words is asked about. */
    private const string TYPED_OPENED_KEY = '_capell_opened_form';

    /** When this tab's words were last kept, as it is said to the person. */
    #[Locked]
    public ?string $typedWorkKeptAt = null;

    /** Why they were not kept, as a sentence. */
    #[Locked]
    public ?string $typedWorkProblem = null;

    /** The form as this tab opened or saved it, as a hash: a form that still equals it holds nothing typed. */
    #[Locked]
    public ?string $typedWorkStoredForm = null;

    /** @var array<string, int|null> Where the record stood then: its version, and when it was last saved. */
    #[Locked]
    public array $typedWorkOpenedOn = [];

    public function dehydrateKeepsTypedWork(): void
    {
        if ($this->typedWorkStoredForm === null) {
            $this->rememberStoredTypedWork();
        }
    }

    /** Called by the browser a few seconds after somebody stops typing, and when they leave the tab. */
    public function keepTypedWork(): void
    {
        $store = $this->typedWorkStore();

        if (! $store instanceof TypedWorkStore || ! is_array($this->data) || $this->getSchema('form')?->isDisabled() === true) {
            return;
        }

        if ($this->hashOfTypedWork() === $this->typedWorkStoredForm) {
            $store->forget($this->typedWorkTab());
            $this->typedWorkKeptAt = null;
            $this->typedWorkProblem = null;

            return;
        }

        $form = SecretFields::leftOut(Arr::except($this->data, $this->typedWorkMeta()), $this->getSchema('form'));
        $form = $this->withKeptUploads($this->withKeptImages($form));

        $payload = [
            ...$form,
            ...($this->draftImages === [] ? [] : [self::TYPED_IMAGES_KEY => $this->draftImages]),
            ...$this->typedWorkOpenedOn,
            ...($this->typedWorkOpenedForm() === null ? [] : [self::TYPED_OPENED_KEY => $this->typedWorkOpenedForm()]),
        ];

        if (SaveEditorScratchDraftAction::isTooLarge($payload)) {
            $this->typedWorkProblem = (string) __('capell-admin::page_saving.not_kept_too_large');

            return;
        }

        $site = $this->typedWorkRecord()?->getAttributes()['site_id'] ?? $this->data['site_id'] ?? null;
        $isKept = $store->keep($this->typedWorkTab(), is_numeric($site) ? (int) $site : null, app()->getLocale(), $payload);

        $this->typedWorkProblem = $isKept ? null : (string) __('capell-admin::page_saving.not_kept');
        $this->typedWorkKeptAt = $isKept ? SavingMoment::brief(CarbonImmutable::now(), $this->typedWorkZone()) : $this->typedWorkKeptAt;
    }

    public function continueTypedWork(int $id, string $revision): void
    {
        $store = $this->typedWorkStore();
        $work = $this->typedWorkLeftBehind;

        if (! $store instanceof TypedWorkStore || ! $work instanceof EditorScratchDraft || $work->id !== $id || $work->revision !== $revision) {
            $this->sayTypedWorkChanged();

            return;
        }

        $this->useDraftImages($work->payload[self::TYPED_IMAGES_KEY] ?? null);
        $form = Arr::except($work->payload, array_diff($this->typedWorkMeta(), [self::DRAFT_UPLOADS_KEY]));

        if (! $this->restoreRecoveredFormState($this->withUploadsBack($this->withLanguagesOfRecord($form), $this->data))) {
            return;
        }

        $this->leaveOutDeletedFiles();
        $store->takeOver($work, $this->typedWorkTab());
        // They were typed on the record as it was then. Left again, they still say who has saved it since.
        $this->typedWorkOpenedOn = Arr::only($work->payload, [PageFormDraftPart::VERSION_KEY, PageFormDraftPart::SAVED_AT_KEY]);
        $opened = $work->payload[self::TYPED_OPENED_KEY] ?? null;

        if (is_array($opened) && $this->typedWorkOpenedForm() !== null) {
            // The save compares with what this person had before them when they typed, and asks where both changed one field.
            $this->openedForm = [
                ...($this->openedForm ?? []),
                'fields' => is_array($opened['fields'] ?? null) ? $opened['fields'] : [],
                'stored' => (string) ($opened['stored'] ?? ''),
                'note' => (int) ($opened['note'] ?? 0),
                'at' => (int) ($opened['at'] ?? 0),
            ];
        }

        unset($this->typedWorkLeftBehind);
        $this->typedWorkKeptAt = SavingMoment::brief(CarbonImmutable::parse((string) $work->getRawOriginal('saved_at'), 'UTC'), $this->typedWorkZone());
    }

    public function discardTypedWork(int $id, string $revision): void
    {
        $isDiscarded = $this->typedWorkStore()?->discard($id, $revision) === true;
        unset($this->typedWorkLeftBehind);

        if (! $isDiscarded) {
            $this->sayTypedWorkChanged();
        }
    }

    /** What this person left here on another visit. */
    #[Computed]
    public function typedWorkLeftBehind(): ?EditorScratchDraft
    {
        return $this->typedWorkStore()?->leftBehind($this->typedWorkTab());
    }

    /** @return array{work: EditorScratchDraft|null, time: string|null, since: string|null, kept: string|null, problem: string|null} */
    public function typedWorkNotice(): array
    {
        $work = $this->typedWorkLeftBehind;
        $record = $this->typedWorkRecord();

        return [
            'work' => $work,
            'time' => $work instanceof EditorScratchDraft
                ? SavingMoment::say(CarbonImmutable::parse((string) $work->getRawOriginal('saved_at'), 'UTC'), $this->typedWorkZone())
                : null,
            'since' => $work instanceof EditorScratchDraft && $record instanceof Model ? SavedSinceSentence::for($record, $work->payload) : null,
            'kept' => $this->typedWorkKeptAt === null ? null : (string) __('capell-admin::page_saving.kept', ['time' => $this->typedWorkKeptAt]),
            'problem' => $this->typedWorkProblem,
        ];
    }

    /** The form is stored now, so nothing in this tab is unsaved. A save around it that is undone keeps the words. */
    public function forgetTypedWork(): void
    {
        // A record that was just made has a key now, and its words were kept before it had one.
        $store = $this->typedWorkStore(isSaved: true);

        DB::afterCommit(function () use ($store): void {
            $store?->forget($this->typedWorkTab());
            $this->typedWorkKeptAt = null;
            $this->typedWorkProblem = null;
            // Read again once the save is through with the form.
            $this->typedWorkStoredForm = null;
        });
    }

    private function typedWorkStore(bool $isSaved = false): ?TypedWorkStore
    {
        $person = auth()->user();
        $record = $this->typedWorkRecord();
        $resource = static::getResource();
        /** @var class-string<Model> $model */
        $model = $resource::getModel();

        return match (true) {
            ! $person instanceof Authenticatable => null,
            $record instanceof Model => $isSaved || $resource::canEdit($record) ? TypedWorkStore::for($person, $record) : null,
            default => $isSaved || $resource::canCreate() ? TypedWorkStore::for($person, $model) : null,
        };
    }

    private function typedWorkRecord(): ?Model
    {
        return $this instanceof EditRecord ? $this->getRecord() : null;
    }

    private function typedWorkTab(): string
    {
        return hash('xxh128', (string) $this->getId());
    }

    private function typedWorkZone(): string
    {
        return ScheduleTime::zoneFor($this->typedWorkRecord());
    }

    private function hashOfTypedWork(): string
    {
        return hash('xxh128', json_encode(FormContent::of($this->data), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function rememberStoredTypedWork(): void
    {
        $record = $this->typedWorkRecord();
        $this->typedWorkStoredForm = $this->hashOfTypedWork();
        $this->typedWorkOpenedOn = $record instanceof Model ? [
            PageFormDraftPart::VERSION_KEY => RecordSaves::version($record),
            PageFormDraftPart::SAVED_AT_KEY => RecordSaves::savedAt($record)?->getTimestamp(),
        ] : [];
    }

    /** @return list<string> */
    private function typedWorkMeta(): array
    {
        return [self::DRAFT_UPLOADS_KEY, self::TYPED_IMAGES_KEY, PageFormDraftPart::VERSION_KEY, PageFormDraftPart::SAVED_AT_KEY, self::TYPED_OPENED_KEY];
    }

    /** @return array<string, mixed>|null */
    private function typedWorkOpenedForm(): ?array
    {
        // Only a screen with KeepsNewerSaves has it.
        $opened = get_object_vars($this)['openedForm'] ?? null;

        // Not even a mark of a password is stored.
        return is_array($opened)
            ? [...$opened, 'fields' => SecretFields::leftOut($opened['fields'] ?? [], $this->getSchema('form')), 'unseen' => []]
            : null;
    }

    private function sayTypedWorkChanged(): void
    {
        Notification::make('typed-work-changed')->warning()->title(__('capell-admin::scratch_drafts.recovery_changed'))->send();
    }
}
