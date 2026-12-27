<?php

declare(strict_types=1);

use Capell\Admin\Actions\GetFlatComponentKeysAction;
use Capell\Admin\Tests\Fixtures\Livewire;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

it('leaves out a field that is not saved with the form', function (): void {
    $form = Schema::make(Livewire::make())->components([
        TextInput::make('search')->dehydrated(false),
    ]);

    expect(GetFlatComponentKeysAction::run($form))->toBe([]);
});

it('nests fields under a container state path and a dotted name, as the saved translation stores them', function (): void {
    $translation = Schema::make(Livewire::make())->components([
        TextInput::make('title'),
        Section::make('Body')->schema([RichEditor::make('content')]),
        // The hero package's editor: a container bound to meta holding the hero text.
        Group::make()->statePath('meta')->schema([RichEditor::make('hero'), TextInput::make('title')]),
        Select::make('meta.hero_style')->options(['wide' => 'Wide']),
        Group::make()->statePath('meta')->schema([Group::make()->statePath('editor')->schema([TextInput::make('preset')])]),
    ]);

    expect(GetFlatComponentKeysAction::run($translation))->toBe([
        'title' => true,
        'content' => true,
        'meta' => ['hero' => true, 'title' => true, 'hero_style' => true, 'editor' => ['preset' => true]],
    ]);
});
