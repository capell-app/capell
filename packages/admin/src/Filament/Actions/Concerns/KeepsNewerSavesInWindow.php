<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Concerns;

use Capell\Admin\Support\Livewire\FormMerge;
use Capell\Admin\Support\Livewire\NewerSave;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * For a form in a window over a list: what KeepsNewerSaves does for a form on a page of its own. What the window
 * remembers is kept with it, in its arguments, and "Save mine anyway" is a button of the window.
 *
 * @phpstan-require-extends Action
 */
trait KeepsNewerSavesInWindow
{
    /** The window as it was opened: a mark for each field, and what the database held then. */
    private const string OPENED = 'openedForm';

    /** What the database held when the person was asked whose version is right. */
    private const string ASKED = 'askedAboutSave';

    private const string MINE_ANYWAY = 'mineAnyway';

    /** @var array{stored: string, note: int, at: int}|null */
    private ?array $storedAtOpen = null;

    /** What the database holds of what is edited here, or null when there is nothing yet. */
    abstract protected function stored(): ?string;

    abstract protected function lockStored(): void;

    abstract protected function readStoredAgain(): void;

    /**
     * Who saved what these fields hold now, or null when it was a program, which nobody has to be asked about.
     *
     * @param  list<string>  $fields
     * @param  array{note: int, at: int}  $opened
     */
    abstract protected function newerSaveOf(array $fields, string $stored, array $opened): ?NewerSave;

    public function callBeforeFormFilled(): mixed
    {
        // Read before the form is, so that a save in between counts as newer.
        $this->storedAtOpen = $this->lookAtStored();

        return parent::callBeforeFormFilled();
    }

    public function callAfterFormFilled(): mixed
    {
        $this->rememberWindow($this->storedAtOpen);

        return parent::callAfterFormFilled();
    }

    public function callBeforeFormValidated(): mixed
    {
        $this->takeInNewerSave();

        return parent::callBeforeFormValidated();
    }

    public function callAfter(): mixed
    {
        $this->noteSave();

        return parent::callAfter();
    }

    protected function setUpNewerSaves(): void
    {
        // The lock on what is edited holds until the window is saved.
        $this->databaseTransaction();

        $this->extraModalFooterActions(static fn (Action $action): array => isset($action->getArguments()[self::ASKED])
            ? [$action->makeModalSubmitAction('saveMineAnyway', [self::MINE_ANYWAY => true])
                ->label(__('capell-admin::button.save_mine_anyway'))
                ->color('gray')]
            : []);
    }

    /** For settings, where only a note says whether a person stored them. */
    protected function lastNote(): int
    {
        return 0;
    }

    protected function noteSave(): void {}

    /** The same window with the newer version, over the same list. */
    protected function newerSaveUrl(): string
    {
        $livewire = $this->getLivewire();
        $record = $this->getRecord();

        if (! $livewire instanceof HasTable || $record === null) {
            return url()->previous();
        }

        return Str::before(url()->previous(), '?') . '?' . http_build_query([
            'tableAction' => $this->getName(),
            'tableActionRecord' => $record instanceof Model ? $record->getKey() : $livewire->getTableRecordKey($record),
        ]);
    }

    /** @throws Halt when both changed the same field and the person has not said yet whose is right */
    private function takeInNewerSave(): void
    {
        $arguments = $this->getArguments();
        /** @var array{fields: array<array-key, mixed>, stored: string, note: int, at: int}|null $opened */
        $opened = $arguments[self::OPENED] ?? null;
        $schema = $this->windowForm();

        if ($opened === null || ! $schema instanceof Schema) {
            return;
        }

        // The lock comes first: MySQL goes on showing what was there at the first plain read.
        $this->lockStored();
        $stored = $this->stored();

        if ($stored === null || $stored === $opened['stored']) {
            return;
        }

        $mine = $this->fieldsOf($schema);
        $this->readStoredAgain();
        $now = $this->lookAtStored();
        $this->mount(['form' => $schema, 'schema' => $schema]);
        $merge = FormMerge::of($opened['fields'], $mine, $this->fieldsOf($schema));
        $isAnswered = ($arguments[self::MINE_ANYWAY] ?? false) === true && ($arguments[self::ASKED] ?? null) === $stored;
        $newer = $merge->conflicts === [] || $isAnswered ? null : $this->newerSaveOf($merge->conflicts, $stored, ['note' => $opened['note'], 'at' => $opened['at']]);

        if ($newer instanceof NewerSave) {
            $schema->rawState($mine);
            $this->rememberInWindow([self::ASKED => $stored]);
            $newer->ask(NewerSave::MESSAGE . '-' . Str::uuid(), NewerSave::labels($schema, $merge->conflicts), $this->newerSaveUrl())->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        $this->rememberWindow($now);
        $schema->rawState($merge->data);
    }

    /** @return array{stored: string, note: int, at: int}|null */
    private function lookAtStored(): ?array
    {
        $note = $this->lastNote();
        $stored = $this->stored();

        return $stored === null ? null : ['stored' => $stored, 'note' => $note, 'at' => now()->getTimestamp()];
    }

    /** @param  array{stored: string, note: int, at: int}|null  $stored */
    private function rememberWindow(?array $stored): void
    {
        $schema = $this->windowForm();

        if ($stored !== null && $schema instanceof Schema) {
            $this->rememberInWindow([
                self::OPENED => ['fields' => FormMerge::remember($this->fieldsOf($schema)), ...$stored],
                self::ASKED => null,
            ]);
        }
    }

    /** @param  array<string, mixed>  $arguments */
    private function rememberInWindow(array $arguments): void
    {
        $livewire = $this->getLivewire();

        if ($livewire instanceof HasActions) {
            $livewire->mergeMountedActionArguments($arguments);
        }
    }

    private function windowForm(): ?Schema
    {
        $livewire = $this->getLivewire();

        return $livewire instanceof HasSchemas ? $livewire->getSchema('mountedActionSchema' . $this->getNestingIndex()) : null;
    }

    /** @return array<array-key, mixed> */
    private function fieldsOf(Schema $schema): array
    {
        $state = $schema->getRawState();

        return $state instanceof Arrayable ? $state->toArray() : $state;
    }
}
