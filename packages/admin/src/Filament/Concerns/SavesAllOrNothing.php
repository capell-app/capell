<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Exceptions\SavedMeanwhileException;
use Capell\Admin\Support\Livewire\FilesOfOneSave;
use Capell\Admin\Support\Livewire\StoppedSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Closure;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Override;
use Throwable;

/**
 * For a form whose save touches several records: all of it is saved, or none of it. A save the database
 * stops because of someone else's is tried again; see Capell\Admin\Support\Livewire\StoppedSave.
 *
 * It overrides Filament's method and not its property, so the panel's own setting cannot turn it off.
 */
trait SavesAllOrNothing
{
    /**
     * The last message of each kind that something was not saved. Each one has an id of its own: a closed message
     * stays closed in the browser, so the next one with the same id could arrive without being seen.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $notSavedMessages = [];

    private bool $isInsideOneSave = false;

    private bool $undoesThisSave = false;

    private bool $hasUndoneSave = false;

    private bool $hasCommittedSave = false;

    /** What the database held of the record when this save, or the one it repeats, looked at it. */
    private ?string $storedBefore = null;

    private ?string $storedBeforeUndoneSave = null;

    /** When the form is shown again because its save was stopped, it remembers the message that says so. */
    #[Unexposed]
    public function hydrateSavesAllOrNothing(): void
    {
        foreach (StoppedSave::messageIds() as $kind => $id) {
            $this->rememberNotSaved($kind, $id);
        }
    }

    #[Override]
    #[Unexposed]
    public function hasDatabaseTransactions(): bool
    {
        return true;
    }

    /** Whether a save in this request was undone and none was committed, so it can be done again. */
    #[Unexposed]
    public function canSaveAgain(): bool
    {
        return $this->hasUndoneSave && ! $this->hasCommittedSave;
    }

    /** Whether something of this form was saved in this request. */
    #[Unexposed]
    public function hasCommittedSave(): bool
    {
        return $this->hasCommittedSave;
    }

    /** Whether what is being edited was saved elsewhere since this form was opened, so saving again would replace that. */
    #[Unexposed]
    public function isSavedElsewhere(): bool
    {
        return false;
    }

    #[Unexposed]
    public function storedBeforeUndoneSave(): ?string
    {
        return $this->storedBeforeUndoneSave;
    }

    /** A message that something was not saved takes the place of the last one of its kind. */
    protected function rememberNotSaved(string $kind, string $id): void
    {
        $earlier = $this->notSavedMessages[$kind] ?? null;

        if ($earlier !== null && $earlier !== $id) {
            $this->dispatch('close-notification', id: $earlier);
        }

        $this->notSavedMessages[$kind] = $id;
    }

    /** Something this form does beside its save was undone by the database, all of it, so it can be done again. */
    protected function wasUndoneByDatabase(): void
    {
        $this->hasUndoneSave = true;
    }

    /**
     * Do several steps as one save, for a form that does more than Filament's own save.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @return TResult
     */
    protected function saveAllOrNothing(Closure $save): mixed
    {
        if ($this->isInsideOneSave) {
            return $save();
        }

        try {
            $this->beginDatabaseTransaction();
            $this->isInsideOneSave = true;
            $this->undoesThisSave = false;

            $result = $save();
        } catch (Throwable $throwable) {
            $this->isInsideOneSave = false;
            $this->rollBackDatabaseTransaction();

            throw $throwable;
        }

        $this->isInsideOneSave = false;
        $this->undoesThisSave ? $this->rollBackDatabaseTransaction() : $this->commitDatabaseTransaction();

        return $result;
    }

    #[Override]
    protected function beginDatabaseTransaction(): void
    {
        if ($this->isInsideOneSave) {
            return;
        }

        $repeated = StoppedSave::storedBefore();
        $mustBeUnchanged = $repeated !== null || $this->storedBefore !== null;
        $this->storedBefore = $repeated ?? $this->storedBefore ?? $this->stored();
        resolve(FilesOfOneSave::class)->begin($this);

        DB::beginTransaction();
        DB::afterCommit(function (): void {
            $this->hasCommittedSave = true;
            $this->storedBefore = null;
            // An earlier "Not saved" of this form stays until it is closed, and is not true any more.
            if (isset($this->notSavedMessages[StoppedSave::MESSAGE])) {
                $this->dispatch('close-notification', id: $this->notSavedMessages[StoppedSave::MESSAGE]);
            }

            resolve(FilesOfOneSave::class)->finish();
        });

        if ($mustBeUnchanged) {
            // The lock comes first: MySQL goes on showing what was there at the first plain read.
            $this->lockStored();

            throw_if($this->stored() !== $this->storedBefore, SavedMeanwhileException::class);
        }
    }

    #[Override]
    protected function commitDatabaseTransaction(): void
    {
        if ($this->isInsideOneSave) {
            return;
        }

        try {
            DB::commit();
        } catch (Throwable $throwable) {
            if (! $this->hasCommittedSave) {
                $this->rollBackDatabaseTransaction();

                throw $throwable;
            }

            // It is saved, so the person is told so. What failed is work that waited for the commit.
            report($throwable);
        }
    }

    #[Override]
    protected function rollBackDatabaseTransaction(): void
    {
        if ($this->isInsideOneSave) {
            $this->undoesThisSave = true;

            return;
        }

        $this->hasUndoneSave = true;
        $this->storedBeforeUndoneSave = $this->storedBefore;
        $this->storedBefore = null;

        try {
            DB::rollBack();
        } catch (Throwable) {
            // Inside another transaction, which the database has undone already: there is no savepoint left.
            DB::rollBack(0);
        }

        resolve(FilesOfOneSave::class)->undo($this);

        $this->afterSaveUndone();
    }

    /** For a form that looks for a newer save before it starts its own: the save then stops if one comes in between. */
    protected function rememberStored(): void
    {
        $this->storedBefore = $this->stored();
    }

    /** What the database holds of the record that is edited, or null while there is none. */
    protected function stored(): ?string
    {
        $record = $this->editedRecord();

        return $record instanceof Model ? StoredRecord::state($record) : null;
    }

    protected function lockStored(): void
    {
        $record = $this->editedRecord();

        if ($record instanceof Model) {
            StoredRecord::lock($record);
        }
    }

    /** For what the save changed outside the database. */
    protected function afterSaveUndone(): void {}

    private function editedRecord(): ?Model
    {
        $record = data_get($this, 'record');

        return $record instanceof Model && $record->exists ? $record : null;
    }
}
