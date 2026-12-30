<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Override;

/** KeepsNewerSaves for a form that does not save all or nothing. */
trait KeepsNewerSavesStepByStep
{
    use KeepsNewerSaves;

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
