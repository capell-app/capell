<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Closure;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\DB;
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
    private bool $isInsideOneSave = false;

    private bool $undoesThisSave = false;

    private bool $hasUndoneSave = false;

    private bool $hasCommittedSave = false;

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

        $this->beginDatabaseTransaction();
        $this->isInsideOneSave = true;
        $this->undoesThisSave = false;

        try {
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

        DB::beginTransaction();
        DB::afterCommit(function (): void {
            $this->hasCommittedSave = true;
        });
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

        try {
            DB::rollBack();
        } catch (Throwable) {
            // Inside another transaction, which the database has undone already: there is no savepoint left.
            DB::rollBack(0);
        }

        $this->afterSaveUndone();
    }

    /** For what the save changed outside the database. */
    protected function afterSaveUndone(): void {}
}
