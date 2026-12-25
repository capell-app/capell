<?php

declare(strict_types=1);

use Capell\Admin\Actions\MutateContentPresenterAction;
use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\Editor\RichEditor;
use Capell\Admin\Tests\Fixtures\Livewire;
use Capell\Core\Enums\ContentStructure;
use Filament\Schemas\Schema;

const EDITOR_INLINE = ['text', 'image', 'hardBreak', 'mention', 'mergeTag'];

function storedHtmlEditor(): RichEditor
{
    $editor = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([ContentEditor::make('content', editor: EditorEnum::RichEditor)])
        ->getComponents()[0] ?? null;

    throw_unless($editor instanceof RichEditor, RuntimeException::class, 'The editor was not registered.');

    return $editor;
}

/** @return array<string, mixed> */
function openStoredHtml(string $html): array
{
    $state = $html;

    foreach (storedHtmlEditor()->getStateCasts() as $cast) {
        $state = $cast->set($state);
    }

    throw_unless(is_array($state), RuntimeException::class, 'The editor did not make a document.');

    return $state;
}

/** @param array<string, mixed> $document */
function saveStoredHtml(array $document): mixed
{
    return array_values(storedHtmlEditor()->getStateToDehydrate($document))[0];
}

/**
 * The rules of the editor in the browser for each block Capell offers.
 *
 * @param  array<string, mixed>  $node
 * @return list<string>
 */
function brokenEditorRules(array $node): array
{
    $type = $node['type'];
    $children = array_column($node['content'] ?? [], 'type');
    $areBlocks = array_intersect($children, [...EDITOR_INLINE, 'listItem', 'tableRow', 'tableCell', 'tableHeader', 'gridColumn', 'detailsSummary', 'detailsContent', 'looseBlock', 'tableCaption']) === [];
    $holds = match ($type) {
        'doc' => $areBlocks,
        'blockquote', 'tableCell', 'tableHeader', 'gridColumn', 'detailsContent', 'lead' => $areBlocks && $children !== [],
        'listItem' => $areBlocks && ($children[0] ?? null) === 'paragraph',
        'bulletList', 'orderedList' => array_unique($children) === ['listItem'],
        'table' => array_unique($children) === ['tableRow'],
        'tableRow' => array_diff($children, ['tableCell', 'tableHeader']) === [],
        'details' => $children === ['detailsSummary', 'detailsContent'],
        'grid' => array_unique($children) === ['gridColumn'],
        'detailsSummary' => array_diff($children, ['text']) === [],
        'paragraph', 'heading' => array_diff($children, EDITOR_INLINE) === [],
        default => true,
    };

    return [
        ...($holds ? [] : [$type . ' holds ' . (implode(', ', $children) ?: 'nothing')]),
        ...array_merge(...array_map(brokenEditorRules(...), $node['content'] ?? [])),
    ];
}

/**
 * @param  array<string, mixed>  $node
 * @return array<string, mixed>
 */
function replaceWord(array $node, string $from, string $to): array
{
    if (isset($node['text'])) {
        $node['text'] = str_replace($from, $to, $node['text']);
    }

    if (isset($node['content'])) {
        $node['content'] = array_map(static fn (array $child): array => replaceWord($child, $from, $to), $node['content']);
    }

    return $node;
}

dataset('stored pieces', [
    'table cells' => ['<h3>Bread</h3><table><tbody><tr><th>Item</th><th>Price</th></tr><tr><td>Sourdough</td><td>WORD</td></tr></tbody></table>'],
    'spanned and empty cells' => ['<table><tbody><tr><td colspan="2">WORD</td></tr><tr><td></td><td>b</td></tr></tbody></table>'],
    'editor made table' => ['<table><tbody><tr><td><p>WORD</p></td></tr></tbody></table>'],
    'heading and list in a cell' => ['<table><tbody><tr><td><h3>WORD</h3>Text<ul><li>One</li></ul></td></tr></tbody></table>'],
    'table caption' => ['<p>Before</p><table><caption>Our <strong>WORD</strong></caption><tbody><tr><td>One</td></tr></tbody></table>'],
    'list' => ['<ul><li>WORD</li><li>Two</li></ul>'],
    'nested list' => ['<ol><li>One<ul><li>WORD</li></ul></li><li><p>Two</p></li></ol>'],
    'list right inside a list' => ['<ul><li>One</li><ul><li>WORD</li></ul></ul>'],
    'item with only a list' => ['<ul><li><ul><li>WORD</li></ul></li></ul>'],
    'quote' => ['<blockquote>WORD</blockquote>'],
    'columns' => ['<div class="grid-layout" data-cols="2" style="--cols: repeat(2, minmax(0, 1fr));" data-from-breakpoint="lg"><div class="grid-layout-col" data-col-span="1" style="--col-span: span 1 / span 1;">WORD</div><div class="grid-layout-col" data-col-span="1" style="--col-span: span 1 / span 1;"><p>Two</p></div></div>'],
    'question and answer' => ['<details><summary>Question</summary>WORD</details>'],
    'question with a paragraph' => ['<details><summary>Question</summary><p>WORD</p></details>'],
    'text straight in the page' => ['WORD <strong>bold</strong><h2>Heading</h2>after'],
    'image straight in the page' => ['<img src="/photo.jpg" alt="Photo"><p>WORD</p>'],
]);

it('opens stored text in the form the editor asks for', function (string $html): void {
    expect(brokenEditorRules(openStoredHtml($html)))->toBe([]);
})->with('stored pieces');

it('saves untouched text as it was stored', function (string $html): void {
    expect(saveStoredHtml(openStoredHtml($html)))->toBe($html);
})->with('stored pieces');

it('changes one word and nothing else', function (string $html): void {
    expect(saveStoredHtml(replaceWord(openStoredHtml($html), 'WORD', 'changed')))->toBe(str_replace('WORD', 'changed', $html));
})->with('stored pieces');

it('keeps what the editor cannot hold when nobody changes the text', function (string $html): void {
    $document = openStoredHtml($html);

    expect(brokenEditorRules($document))->toBe([])
        ->and(saveStoredHtml($document))->toBe($html)
        ->and(MutateContentPresenterAction::run($document, ContentStructure::Html))->toBe($html);
})->with([
    'classes' => ['<p class="intro">Hello</p>'],
    'figure' => ['<figure><img src="/a.jpg" alt="A"><figcaption>A photo</figcaption></figure>'],
    'video first' => ['<iframe src="https://example.com/video"></iframe><p>Below</p>'],
    'only a video' => ['<iframe src="https://example.com/video"></iframe>'],
    'table head' => ['<table class="prices"><thead><tr><th>Item</th></tr></thead><tbody><tr><td>One</td></tr></tbody></table>'],
    'heading as a question' => ['<details open><summary><h3>Question</h3></summary><p>Answer</p></details>'],
    'indented' => ["<ul>\n    <li>One</li>\n    <li>Two</li>\n</ul>\n"],
]);

it('leaves no block in the text that the browser does not know', function (string $html): void {
    $document = json_encode(openStoredHtml($html), JSON_THROW_ON_ERROR);

    expect($document)->not->toContain('looseBlock')
        ->and($document)->not->toContain('tableCaption')
        ->and($document)->toContain('WORD')
        ->and(saveStoredHtml(openStoredHtml($html)))->toBe($html);
})->with([
    'lines of code' => ['<pre><div class="line">WORD</div><div class="line">two</div></pre>'],
    'a block in a row' => ['<table><tbody><tr><div>WORD</div><td>One</td></tr></tbody></table>'],
    'a caption outside a table' => ['<p>Text</p><caption>WORD</caption>'],
]);

it('keeps stored text when a form reads its text box twice on save', function (): void {
    $editor = storedHtmlEditor();
    $html = '<p class="intro">Hello</p>';
    $once = array_values($editor->getStateToDehydrate(openStoredHtml($html)))[0];

    expect($once)->toBe($html)
        ->and(array_values($editor->getStateToDehydrate($once))[0])->toBe($html)
        // Text that this text box did not write itself is still read by the editor's rules.
        ->and(array_values($editor->getStateToDehydrate('<p class="made-up">Hello</p>'))[0])->toBe('<p>Hello</p>');
});

it('writes text that arrives while the form is open by the rules of the editor', function (): void {
    $editor = storedHtmlEditor();
    $editor->rawState('<p class="intro">Hello <span data-made-up="1">there</span></p>');
    $editor->callAfterStateUpdated();

    $document = $editor->getRawState();

    expect($document)->toBeArray()
        ->and(json_encode($document))->not->toContain('"stored"')
        ->and(saveStoredHtml($document))->toBe('<p>Hello there</p>');

    $editor->rawState('Fish & chips');
    $editor->callAfterStateUpdated();

    expect(saveStoredHtml($editor->getRawState()))->toBe('<p>Fish &amp; chips</p>');
});

it('keeps the paragraphs the editor needs when the text arrived while the form was open', function (): void {
    $editor = storedHtmlEditor();
    $editor->rawState('<ul><li>Fish</li><li>Chips</li></ul><table><tr><td>£4.20</td></tr></table>');
    $editor->callAfterStateUpdated();

    $document = $editor->getRawState();

    expect(json_encode($document))->not->toContain('"bareIn"')
        ->and(saveStoredHtml($document))->toContain('<li><p>Fish</p></li>')->toContain('<p>£4.20</p></td>');
});

it('keeps the alignment of a paragraph in text that is stored as a document', function (): void {
    $editor = RichEditor::make('content')->json();
    Schema::make(Livewire::make())->statePath('data')->components([$editor])->getComponents();
    $editor->rawState('<p>Hello</p>');
    $editor->callAfterStateUpdated();

    expect(array_values($editor->getStateToDehydrate($editor->getRawState()))[0])->toBe([
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'start'], 'content' => [['type' => 'text', 'text' => 'Hello']]]],
    ]);
});

it('does not run the words of two blocks together', function (): void {
    $document = openStoredHtml('<div>One</div><div>Two</div>');

    expect(saveStoredHtml(replaceWord($document, 'Two', 'Three')))->toBe('<p>One</p><p>Three</p>');
});

it('writes two paragraphs when a person presses Enter in a cell', function (): void {
    $document = openStoredHtml('<table><tbody><tr><td>One</td></tr></tbody></table>');
    $paragraph = $document['content'][0]['content'][0]['content'][0]['content'][0];
    $document['content'][0]['content'][0]['content'][0]['content'][] = [...$paragraph, 'content' => [['type' => 'text', 'text' => 'Two']]];

    expect(saveStoredHtml($document))->toBe('<table><tbody><tr><td><p>One</p><p>Two</p></td></tr></tbody></table>');
});

it('keeps a paragraph that a person aligned or took out of its list', function (): void {
    $document = openStoredHtml('<ul><li>One</li></ul>');
    $paragraph = $document['content'][0]['content'][0]['content'][0];
    $document['content'][0]['content'][0]['content'][0]['attrs']['textAlign'] = 'center';

    expect(saveStoredHtml(['type' => 'doc', 'content' => [$paragraph]]))->toBe('<p>One</p>')
        ->and(saveStoredHtml($document))->toContain('<li><p style="text-align: center');
});

it('never saves stored text that a browser made up', function (): void {
    $document = openStoredHtml('<p class="intro">Hello</p>');
    $document['content'][0]['attrs']['stored']['html'] = '<script>alert(1)</script>';

    expect(saveStoredHtml($document))->toBe('<p>Hello</p>');
});

it('leaves a cleared text empty', function (): void {
    expect(saveStoredHtml(openStoredHtml('')))->toBeNull()
        ->and(openStoredHtml('')['content'])->toBe([]);
});

/** The browser half is packages/admin/tests/Browser/rich-editor-stored-html.spec.js. */
it('reads and writes what the browser test types in', function (string $piece): void {
    $path = __DIR__ . '/../../../../Fixtures/stored-html-documents.json';
    $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)[$piece];

    expect(openStoredHtml($fixture['html']))->toEqual($fixture['document'])
        ->and(saveStoredHtml($fixture['edited']))->toBe(str_replace($fixture['from'], $fixture['to'], $fixture['html']));
})->with(['table', 'list', 'caption', 'question', 'quote', 'page']);
