<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Core\Models\Page;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;

/**
 * The short form of a landing page, as a page field opens it with its pencil.
 *
 * @property Schema $form
 */
final class QuickPageForm extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public Page $record;

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(Page $record): void
    {
        $this->record = $record;
        $this->form->fill($record->attributesToArray());
    }

    public function form(Schema $schema): Schema
    {
        $schema->model($this->record)->operation('editOption')->statePath('data');

        return $schema->components(resolve(LandingPageConfigurator::class)->make($schema));
    }

    public function save(): void
    {
        $this->record->update($this->form->getState());
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
