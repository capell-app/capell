<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Components\Forms\Editor\ContentBuilder;
use Capell\Core\Models\Page;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Schemas\Schema;
use Livewire\Component;

/** A form with a content builder on a page, saved the way an edit screen saves. */
final class ContentBlockPictureForm extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;

    public Page $record;

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<int, mixed> */
    public array $stored = [];

    /** @param array<int, mixed> $stored */
    public function mount(Page $record, array $stored = []): void
    {
        $this->record = $record;
        $this->stored = $stored;
        $this->form->fill(['content' => $stored]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->model($this->record)->components([ContentBuilder::make('content')]);
    }

    public function save(): void
    {
        $this->stored = $this->form->getState()['content'];
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
