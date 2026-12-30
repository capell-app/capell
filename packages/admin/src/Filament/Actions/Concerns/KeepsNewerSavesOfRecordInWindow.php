<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Concerns;

use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

/**
 * KeepsNewerSavesInWindow for a window that edits a record: the one of the row, the one chosen in a list, or one the
 * row belongs to.
 *
 * @phpstan-require-extends Action
 */
trait KeepsNewerSavesOfRecordInWindow
{
    use KeepsNewerSavesInWindow;

    /** The record the window edits, or null while there is none. */
    abstract protected function editedRecord(): ?Model;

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

    protected function readStoredAgain(): void
    {
        $this->editedRecord()?->refresh();

        // The window saves the record it was drawn with, which can be another copy of the same one.
        $record = $this->windowForm()?->getRecord();

        if ($record instanceof Model && $record->exists) {
            $record->refresh();
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array{note: int, at: int}  $opened
     */
    protected function newerSaveOf(array $fields, string $stored, array $opened): ?NewerSave
    {
        $record = $this->editedRecord();

        return $record instanceof Model ? NewerSave::of($record, $stored, $opened['at']) : null;
    }

    protected function noteSave(): void
    {
        $record = $this->editedRecord();

        if ($record instanceof Model && $record->exists) {
            NewerSave::note($record, StoredRecord::state($record));
        }
    }
}
