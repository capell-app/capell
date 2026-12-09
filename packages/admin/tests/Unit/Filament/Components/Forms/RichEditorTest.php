<?php

declare(strict_types=1);

use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Capell\Admin\Tests\Fixtures\Livewire;
use Filament\Forms\Components\RichEditor as FilamentRichEditor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Schemas\Schema;

function richEditorStateTestComponent(EditorEnum $editor): RichEditor|TinyEditor
{
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([ContentEditor::make('content', editor: $editor)]);
    $component = $schema->getComponents()[0] ?? null;

    throw_if(! $component instanceof RichEditor && ! $component instanceof TinyEditor, RuntimeException::class, 'The content editor component was not registered.');

    return $component;
}

it('does not serialize the default Filament text color palette for every editor instance', function (): void {
    expect(RichEditor::make('content')->getTextColorsForJs())->toBe([]);
});

it('preserves media-only html when editor state is dehydrated', function (EditorEnum $editor, string $html): void {
    $component = richEditorStateTestComponent($editor);
    $dehydrated = $component->getStateToDehydrate($html);

    expect($dehydrated)->toHaveCount(1)
        ->and(array_values($dehydrated))->toBe([$html]);
})->with([
    'rich editor image' => [EditorEnum::RichEditor, '<img src="/photo.jpg" alt="Photo">'],
    'TinyMCE image' => [EditorEnum::TinyMCE, '<img src="/photo.jpg" alt="Photo">'],
    'TinyMCE video' => [EditorEnum::TinyMCE, '<video controls src="/film.mp4"></video>'],
]);

it('still normalises empty editor placeholder markup to null', function (EditorEnum $editor): void {
    $component = richEditorStateTestComponent($editor);

    expect(array_values($component->getStateToDehydrate('<p><br></p>')))->toBe([null]);
})->with(EditorEnum::cases());

it('shows a short toolbar and keeps every other tool under More', function (): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([RichEditor::make('content'), FilamentRichEditor::make('reference')]);
    [$editor, $filament] = $schema->getComponents();

    throw_unless($editor instanceof RichEditor && $filament instanceof FilamentRichEditor, RuntimeException::class, 'The two editors were not registered.');

    $toolbar = $editor->getToolbarButtons();
    $more = array_pop($toolbar);
    $group = $more[0] ?? null;

    throw_unless($group instanceof ToolbarButtonGroup, RuntimeException::class, 'The toolbar has no More group.');

    expect($toolbar)->toBe([['bold', 'italic', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList']])
        ->and($more)->toHaveCount(1)
        ->and($group->getName())->toBe(__('capell-admin::button.more'))
        // Nothing Filament offers is lost, it has only moved.
        ->and([...array_merge(...$toolbar), ...$group->getButtons()])
        ->toEqualCanonicalizing(array_merge(...$filament->getToolbarButtons()));
});

it('keeps the More button as itself whichever tool is active', function (): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([RichEditor::make('content')]);
    $editor = $schema->getComponents()[0] ?? null;

    throw_unless($editor instanceof RichEditor, RuntimeException::class, 'The editor was not registered.');

    $toolbar = $editor->getToolbarButtons();
    $group = array_pop($toolbar)[0] ?? null;

    throw_unless($group instanceof ToolbarButtonGroup, RuntimeException::class, 'The toolbar has no More group.');

    $html = $group->resolve($editor->getTools())->toEmbeddedHtml();

    throw_if($html === '', RuntimeException::class, 'The More group rendered nothing.');

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);
    $effect = (string) $xpath->evaluate('string(//div/@x-effect)');
    $highlight = (string) $xpath->evaluate('string(//button[contains(@class, "dropdown-tool-trigger")]/@*[name() = "x-bind:class"])');

    // "Align start" is active on ordinary text: it must not replace the icon or light the button.
    expect($effect)->toStartWith('triggerContent = ')->not->toContain('$getEditor')
        ->and($highlight)->toContain('underline')->not->toContain('start');
});
