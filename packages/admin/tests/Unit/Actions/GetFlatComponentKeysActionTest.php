<?php

declare(strict_types=1);

use Capell\Admin\Actions\GetFlatComponentKeysAction;
use Capell\Admin\Tests\Fixtures\Livewire;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

it('flattens nested components to keys', function (): void {
    $child = test()->createMock(Field::class);
    $child->method('isDehydrated')->willReturn(true);
    $child->method('getStatePath')->with(false)->willReturn('b');
    $child->method('getChildComponents')->willReturn([]);

    $parent = test()->createMock(Component::class);
    $parent->method('isDehydrated')->willReturn(true);
    $parent->method('getStatePath')->with(false)->willReturn('a');
    $parent->method('getChildComponents')->willReturn([$child]);

    $keys = GetFlatComponentKeysAction::run($parent);

    expect($keys)->toHaveKey('b');
});

it('returns empty for no components', function (): void {
    $component = test()->createMock(Field::class);
    $component->method('getChildComponents')->willReturn([]);
    $component->method('isDehydrated')->willReturn(false);
    $component->method('getStatePath')->with(false)->willReturn('');

    expect(GetFlatComponentKeysAction::run($component))->toBeArray()->toBeEmpty();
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
