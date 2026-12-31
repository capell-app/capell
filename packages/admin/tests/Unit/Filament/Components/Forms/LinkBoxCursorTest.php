<?php

declare(strict_types=1);

use Capell\Admin\Filament\Components\Forms\Editor\LinkBox;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\EditorCommand;

/*
 * After "Add link" the next words typed must follow the link, neither replacing the linked words nor joining it.
 */

/**
 * @param  array<string, mixed>  $selection
 * @return list<mixed>
 */
function commandsAfterLinking(array $selection, ?string $url): array
{
    $sent = [];
    $editor = Mockery::mock(RichEditor::class)->makePartial();
    $editor->shouldReceive('runCommands')->andReturnUsing(function (array $commands, ?array $editorSelection = null) use (&$sent): void {
        $sent[] = [
            'commands' => array_map(static fn (EditorCommand $command): string => $command->toArray()['name'], $commands),
            'selection' => $editorSelection,
        ];
    });

    LinkBox::make()
        ->schemaComponent($editor)
        ->arguments(['editorSelection' => $selection])
        ->data(['url' => $url])
        ->callAfter();

    return $sent;
}

it('puts the cursor behind the linked words and ends the link there', function (): void {
    // Selected backwards, so the end of the words is the anchor.
    expect(commandsAfterLinking(['type' => 'text', 'anchor' => 12, 'head' => 7], '/boats'))->toBe([[
        'commands' => ['focus', 'unsetMark'],
        'selection' => ['type' => 'text', 'anchor' => 12, 'head' => 12],
    ]]);
});

it('leaves the cursor alone when no words were selected or the link is taken off', function (array $selection, ?string $url): void {
    expect(commandsAfterLinking($selection, $url))->toBe([]);
})->with([
    'a link changed with the cursor in it' => [['type' => 'text', 'anchor' => 9, 'head' => 9], '/boats'],
    'a link removed' => [['type' => 'text', 'anchor' => 7, 'head' => 12], null],
    'a linked picture' => [['type' => 'node', 'anchor' => 7], '/boats'],
]);
