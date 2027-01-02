<?php

declare(strict_types=1);

use Capell\Admin\Actions\GetTextImageLimitAction;
use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Filament\Components\Forms\Editor\TinyEditor;
use Capell\Admin\Support\Media\LibraryUploadRule;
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

it('shows an Add image button with its words, unless the text box takes no images', function (): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([RichEditor::make('content'), RichEditor::make('plain')->fileAttachments(false)]);
    [$editor, $plain] = $schema->getComponents();

    throw_unless($editor instanceof RichEditor && $plain instanceof RichEditor, RuntimeException::class, 'The two editors were not registered.');

    $button = $editor->getTools()['attachFiles']->toEmbeddedHtml();

    expect($button)->toContain('aria-label="Add image"')
        ->and($button)->toContain('fi-fo-rich-editor-tool-label">Add image<')
        ->and($editor->getExtraAttributes())->toHaveKey('data-text-images')
        ->and($plain->getExtraAttributes())->not->toHaveKey('data-text-images')
        ->and(json_encode($plain->getToolbarButtons()))->not->toContain('attachFiles');
});

it('tells the script for pasted photos the limit that really applies', function (): void {
    GetTextImageLimitAction::shouldRun()->andReturn(2048);
    $schema = Schema::make(Livewire::make())->statePath('data')->components([RichEditor::make('content')]);
    $editor = $schema->getComponents()[0] ?? null;

    throw_unless($editor instanceof RichEditor, RuntimeException::class, 'The editor was not registered.');

    $told = json_decode(html_entity_decode((string) $editor->getExtraAttributes()['data-text-images']), true, flags: JSON_THROW_ON_ERROR);

    expect($told['maxBytes'])->toBe(2_097_152)
        ->and($told['statePath'])->toBe('data.content')
        ->and($told['messages']['size'])->toBe('This photo is :size MB. Your site accepts photos up to 2 MB. Save it as a JPG, or choose a smaller one.')
        ->and($told['messages']['type'])->toContain('PNG, JPG, GIF, WebP')
        ->and($told['messages']['lost'])->toContain(':count');
});

it('takes and names the same size in a text as anywhere else in the site', function (): void {
    config()->set('media-library.max_file_size', 1024 * 1024);
    $schema = Schema::make(Livewire::make())->statePath('data')->components([RichEditor::make('content')]);
    $editor = $schema->getComponents()[0] ?? null;

    throw_unless($editor instanceof RichEditor, RuntimeException::class, 'The editor was not registered.');

    $told = json_decode(html_entity_decode((string) $editor->getExtraAttributes()['data-text-images']), true, flags: JSON_THROW_ON_ERROR);

    expect($editor->getFileAttachmentsMaxSize())->toBe(LibraryUploadRule::maximumKilobytes())
        ->and($told['messages']['size'])->toContain(LibraryUploadRule::maximumSize());
});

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

    expect($toolbar)->toBe([['bold', 'italic', 'link'], ['h2', 'h3'], ['bulletList', 'orderedList'], ['attachFiles']])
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
