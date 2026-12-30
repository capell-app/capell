<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Support\Livewire\FormMerge;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Filament\Actions\Action;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Override;

/**
 * For a form that saves a whole record, while somebody else may have the same one open. What they saved stays: this
 * form saves the fields its own person changed. Where both changed one field, nothing is saved until the person says
 * whose is right, and everything they typed stays on the screen.
 *
 * A form that saves with SavesAllOrNothing has this too, and one that saves step by step uses
 * KeepsNewerSavesStepByStep. A form that looks for newer saves in its own way returns false from keepsNewerSaves().
 */
trait KeepsNewerSaves
{
    /**
     * The form as it was opened: a mark for each field, and what the database held then.
     *
     * @var array{fields: array<array-key, mixed>, unseen?: array<string, string>, stored: string, note: int, at: int}|null
     */
    #[Locked]
    public ?array $openedForm = null;

    /** What the database held when the person was asked whose version is right. */
    #[Locked]
    public ?string $askedAboutSave = null;

    /**
     * The last message of each kind that something was not saved. Each one has an id of its own: a closed message
     * stays closed in the browser, so the next one with the same id could arrive without being seen.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $notSavedMessages = [];

    private bool $savesMineAnyway = false;

    /** What the database holds with this save in it, or null while none has begun. */
    private ?string $storedBySave = null;

    /** The last note while nobody could save in between. */
    private int $noteBySave = 0;

    /** The answer to the message. If somebody saved once more after it was sent, that is asked again. */
    #[On('capell-save-mine-anyway')]
    public function saveMineAnyway(string $form): void
    {
        if ($form !== $this->getId() || $this->askedAboutSave === null || ! method_exists($this, 'save')) {
            return;
        }

        $this->savesMineAnyway = true;
        $this->save();
    }

    #[Override]
    protected function fillForm(): void
    {
        if (! $this->keepsNewerSaves()) {
            parent::fillForm();

            return;
        }

        // Read before the form is, so that a save in between counts as newer.
        $note = $this->lastNote();
        $stored = $this->stored();
        $record = $this->editedRecord();

        if ($record instanceof Model && ! StoredRecord::isNewest($record)) {
            $record->refresh();
        }

        parent::fillForm();

        $this->rememberOpenedForm($stored, $note);
    }

    /** Filament calls this when the form is saved, and once when it is opened. */
    #[Override]
    protected function rememberData(): void
    {
        parent::rememberData();

        $stored = $this->storedBySave;

        if ($stored === null) {
            return;
        }

        $this->rememberOpenedForm($stored, $this->noteBySave);
        $record = $this->editedRecord();

        if ($record instanceof Model) {
            NewerSave::note($record, $stored);
        }

        $this->storedBySave = null;
        $this->closeNotSaved(NewerSave::MESSAGE);
    }

    protected function keepsNewerSaves(): bool
    {
        return true;
    }

    /**
     * Puts this person's changes on top of what was saved since the form was opened, before the form is read.
     *
     * @throws Halt when both changed the same field and the person has not said yet whose is right
     */
    protected function takeInNewerSave(): void
    {
        [$opened, $mine] = [$this->openedForm, $this->data];

        if ($opened === null || ! $this->keepsNewerSaves() || ! is_array($mine)) {
            return;
        }

        // The lock comes first: MySQL goes on showing what was there at the first plain read.
        $this->lockStored();
        $this->storedBySave = $this->stored();
        $stored = $this->storedBySave;

        if ($stored === null || $stored === $opened['stored']) {
            return;
        }

        $isAnswered = $this->savesMineAnyway && $this->askedAboutSave === $stored;
        $this->readStoredAgain();
        $this->fillForm();

        $merge = FormMerge::of($opened['fields'], $mine, $this->data ?? []);
        $conflicts = [...$merge->conflicts, ...$this->unseenConflicts($opened['unseen'] ?? [], $mine)];
        $newer = $conflicts === [] || $isAnswered ? null : $this->newerSaveOf($conflicts, $stored, ['note' => $opened['note'], 'at' => $opened['at']]);

        if ($newer instanceof NewerSave) {
            [$this->openedForm, $this->data] = [$opened, $mine];
            $this->askedAboutSave = $stored;
            $this->storedBySave = null;
            $this->askWhoseIsRight($newer, $conflicts);

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        $this->data = $merge->data;
        $this->afterNewerSaveTakenIn();
    }

    /** For a form that remembers something else of the record it was opened from. */
    protected function afterNewerSaveTakenIn(): void {}

    /** What the database holds of the record that is edited, or null while there is none. */
    protected function stored(): ?string
    {
        $record = $this->editedRecord();

        return $record instanceof Model ? StoredRecord::state($record, $this->savedWithRecord()) : null;
    }

    /**
     * Relations that only this form saves with its record, such as a list of a package's own.
     *
     * @return list<string>
     */
    protected function savedWithRecord(): array
    {
        return [];
    }

    /**
     * What is stored behind fields that always open empty, such as a password: the form cannot show that somebody
     * else changed it.
     *
     * @return array<string, string|null> by the name of the field
     */
    protected function storedBehindEmptyFields(): array
    {
        return [];
    }

    protected function lockStored(): void
    {
        $record = $this->editedRecord();

        if ($record instanceof Model) {
            StoredRecord::lock($record);
        }
    }

    protected function readStoredAgain(): void
    {
        $this->editedRecord()?->refresh();
    }

    /** For settings, where only a note says whether a person stored them. */
    protected function lastNote(): int
    {
        return 0;
    }

    /**
     * Who saved what these fields hold now, or null when it was a program, which nobody has to be asked about.
     *
     * @param  list<string>  $fields
     * @param  array{note: int, at: int}  $opened
     */
    protected function newerSaveOf(array $fields, string $stored, array $opened): ?NewerSave
    {
        $record = $this->editedRecord();

        return $record instanceof Model ? NewerSave::of($record, $stored, $opened['at']) : null;
    }

    /** Where the newer version can be seen beside this one. */
    protected function newerSaveUrl(): string
    {
        $record = $this->editedRecord();

        return static::getUrl($record instanceof Model ? ['record' => $record] : []);
    }

    /** Called while nobody can save in between, so that whatever is stored after it is newer than the form. */
    protected function lookAtOwnSave(): void
    {
        if ($this->storedBySave !== null) {
            $this->storedBySave = $this->stored();
            $this->noteBySave = $this->lastNote();
        }
    }

    /** A message that something was not saved takes the place of the last one of its kind. */
    protected function rememberNotSaved(string $kind, string $id): void
    {
        if (($this->notSavedMessages[$kind] ?? null) !== $id) {
            $this->closeNotSaved($kind);
        }

        $this->notSavedMessages[$kind] = $id;
    }

    /** An earlier "Not saved" of this form stays until it is closed, and is not true any more. */
    protected function closeNotSaved(string $kind): void
    {
        if (isset($this->notSavedMessages[$kind])) {
            $this->dispatch('close-notification', id: $this->notSavedMessages[$kind]);
        }
    }

    protected function editedRecord(): ?Model
    {
        $record = data_get($this, 'record');

        return $record instanceof Model && $record->exists ? $record : null;
    }

    private function rememberOpenedForm(?string $stored, int $note): void
    {
        $this->askedAboutSave = null;
        $this->openedForm = $stored === null || ! $this->keepsNewerSaves()
            ? null
            : ['fields' => FormMerge::remember($this->data ?? []), 'unseen' => $this->unseenMarks(), 'stored' => $stored, 'note' => $note, 'at' => now()->getTimestamp()];
    }

    /** @return array<string, string> marks nobody can turn back into what is stored */
    private function unseenMarks(): array
    {
        return array_map(
            static fn (?string $stored): string => substr(hash_hmac('sha256', (string) $stored, Config::string('app.key', '')), 0, 12),
            $this->storedBehindEmptyFields(),
        );
    }

    /**
     * @param  array<string, string>  $opened
     * @param  array<array-key, mixed>  $mine
     * @return list<string>
     */
    private function unseenConflicts(array $opened, array $mine): array
    {
        $changed = array_diff_assoc($this->unseenMarks(), $opened);

        return array_values(array_filter(array_keys($changed), static fn (string $field): bool => filled(data_get($mine, $field))));
    }

    /** @param  list<string>  $conflicts */
    private function askWhoseIsRight(NewerSave $newer, array $conflicts): void
    {
        $id = NewerSave::MESSAGE . '-' . Str::uuid();
        $this->rememberNotSaved(NewerSave::MESSAGE, $id);

        $newer->ask($id, NewerSave::labels($this->form, $conflicts), $this->newerSaveUrl(), Action::make('saveMineAnyway')
            ->dispatch('capell-save-mine-anyway', ['form' => $this->getId()])
            ->close())
            ->send();
    }
}
