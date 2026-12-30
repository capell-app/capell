<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Filament\Actions\Concerns\KeepsNewerSavesInWindow;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

class EditAction extends \Filament\Actions\EditAction
{
    use KeepsNewerSavesInWindow;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNewerSaves();

        // The action is named "edit", but Laravel and host policies use "update".
        // Preserve component denials and the read-only relation-manager guard.
        $this->authorize(static function (self $action, Model $record): Response {
            $livewire = $action->getHasActionsLivewire();

            if ($livewire instanceof RelationManager && $livewire->isReadOnly()) {
                return Response::deny();
            }

            return $livewire?->getDefaultActionAuthorizationResponse($action)
                ?? Gate::inspect('update', $record);
        });
    }

    protected function stored(): ?string
    {
        $record = $this->getRecord();

        return $record instanceof Model ? StoredRecord::state($record) : null;
    }

    protected function lockStored(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Model) {
            StoredRecord::lock($record);
        }
    }

    protected function readStoredAgain(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Model) {
            $record->refresh();
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array{note: int, at: int}  $opened
     */
    protected function newerSaveOf(array $fields, string $stored, array $opened): ?NewerSave
    {
        $record = $this->getRecord();

        return $record instanceof Model ? NewerSave::of($record, $stored, $opened['at']) : null;
    }

    protected function noteSave(): void
    {
        $record = $this->getRecord();

        if ($record instanceof Model && $record->exists) {
            NewerSave::note($record, StoredRecord::state($record));
        }
    }
}
