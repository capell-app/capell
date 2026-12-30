<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Override;

/**
 * KeepsNewerSaves for a form that writes its record and what belongs to it in one go, without trying again when the
 * database stops the save.
 */
trait KeepsNewerSavesStepByStep
{
    use KeepsNewerSaves;

    /** The lock on the record holds until the save is stored, whatever the panel says about transactions. */
    #[Override]
    public function hasDatabaseTransactions(): bool
    {
        return true;
    }

    #[Override]
    protected function beginDatabaseTransaction(): void
    {
        parent::beginDatabaseTransaction();

        $this->takeInNewerSave();
    }

    #[Override]
    protected function commitDatabaseTransaction(): void
    {
        $this->lookAtOwnSave();

        parent::commitDatabaseTransaction();
    }
}
