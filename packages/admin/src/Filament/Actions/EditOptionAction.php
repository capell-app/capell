<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Filament\Actions\Concerns\KeepsNewerSavesInWindow;
use Capell\Admin\Support\Livewire\NewerSave;
use Capell\Admin\Support\Livewire\StoredRecord;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\View\FormsIconAlias;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

use function Livewire\store;

use LogicException;
use Override;

/**
 * The pencil beside a list of choices, which opens the chosen record in a window. It is Filament's own, and keeps what
 * somebody else saved in that record meanwhile. A list uses it as `->editOptionAction(fn (self $component) =>
 * EditOptionAction::of($component))`.
 */
final class EditOptionAction extends Action
{
    use KeepsNewerSavesInWindow;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNewerSaves();

        $this->label(__('filament-forms::components.select.actions.edit_option.label'))
            ->schema(static fn (Select $component, Schema $schema): array|Schema|null => $component->getEditOptionActionForm($schema->model($component->getSelectedRecord())))
            ->fillForm(static fn (Select $component): ?array => $component->getEditOptionActionFormData())
            ->action(static function (Select $component, array $data, Schema $schema): void {
                $update = $component->getUpdateOptionUsing();
                throw_unless($update instanceof Closure, LogicException::class, sprintf('Select field [%s] needs updateOptionUsing().', $component->getStatePath()));

                $component->evaluate($update, ['data' => $data, 'form' => $schema, 'schema' => $schema]);
                store($component->getLivewire())->unset('rememberedSelectRelationshipOptions');
                $component->refreshSelectedOptionLabel();
            })
            ->color('gray')
            ->icon(FilamentIcon::resolve(FormsIconAlias::COMPONENTS_SELECT_ACTIONS_EDIT_OPTION) ?? Heroicon::PencilSquare)
            ->iconButton()
            ->modalSubmitActionLabel(__('filament-forms::components.select.actions.edit_option.modal.actions.save.label'))
            ->visible(static fn (Select $component): bool => filled($component->getState()));
    }

    public static function of(Select $component): static
    {
        // The oldest Filament 5 that Capell allows does not tie this action to its field by itself.
        return self::make($component->getEditOptionActionName())->schemaComponent($component);
    }

    protected function stored(): ?string
    {
        $record = $this->chosenRecord();

        return $record instanceof Model ? StoredRecord::state($record) : null;
    }

    protected function lockStored(): void
    {
        $record = $this->chosenRecord();

        if ($record instanceof Model) {
            StoredRecord::lock($record);
        }
    }

    protected function readStoredAgain(): void
    {
        $this->chosenRecord()?->refresh();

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
        $record = $this->chosenRecord();

        return $record instanceof Model ? NewerSave::of($record, $stored, $opened['at']) : null;
    }

    /** The page with the list of choices, where the pencil opens the newer version. */
    protected function newerSaveUrl(): string
    {
        return url()->previous();
    }

    protected function noteSave(): void
    {
        $record = $this->chosenRecord();

        if ($record instanceof Model) {
            NewerSave::note($record, StoredRecord::state($record));
        }
    }

    private function chosenRecord(): ?Model
    {
        $component = $this->getSchemaComponent();
        $record = $component instanceof Select ? $component->getSelectedRecord() : null;

        return $record instanceof Model && $record->exists ? $record : null;
    }
}
