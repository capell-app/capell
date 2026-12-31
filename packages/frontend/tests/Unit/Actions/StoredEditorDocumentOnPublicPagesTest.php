<?php

declare(strict_types=1);

use Capell\Core\Actions\Content\ExtractTextContentAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Support\Content\StoredEditorDocument;
use Capell\Frontend\Actions\BuildPublicContentDataAction;
use Capell\Frontend\Actions\RenderContentAction;
use Capell\Frontend\Actions\RenderHtmlContentAction;

/** The text of a copied page as it was once stored, here with what a visitor must never get. */
function storedEditorDocument(): string
{
    return json_encode(['type' => 'doc', 'content' => [
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Fresh <script>alert(1)</script>']]],
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Every '],
            ['type' => 'text', 'text' => 'day', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' boats', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com/boats']]]],
            ['type' => 'text', 'text' => ' trap', 'marks' => [['type' => 'link', 'attrs' => ['href' => "java\tscript:alert(1)"]]]],
        ]],
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Cod']]]]]]],
        ['type' => 'image', 'attrs' => ['src' => '/storage/fish.png', 'alt' => 'Fish" onerror="alert(1)']],
    ]], JSON_THROW_ON_ERROR);
}

it('shows visitors the text of a stored editor document, not its code', function (): void {
    $html = BuildPublicContentDataAction::run(storedEditorDocument(), ContentStructure::Html, 'Title')->bodyHtml;

    $page = new DOMDocument;
    $page->loadHTML($html, LIBXML_NOERROR);

    $handlers = new DOMXPath($page)->query('//@*[starts-with(name(), "on")]');

    expect($handlers)->not->toBeFalse()->toHaveCount(0)
        ->and($html)->toContain('<h2>')->toContain('<strong>day</strong>')->toContain('https://example.com/boats')->toContain('Cod')->toContain('/storage/fish.png')
        ->not->toContain('"type"')->not->toContain('<script')->not->toContain('script:')
        ->and(RenderContentAction::run(storedEditorDocument()))->toBeString()->toContain('<strong>day</strong>')->not->toContain('"type"');
});

it('turns only a certain document into text, also inside blocks', function (): void {
    $document = json_decode(storedEditorDocument(), true, flags: JSON_THROW_ON_ERROR);
    $blocks = StoredEditorDocument::asHtml(['0191f3a2-1111-4000-8000-000000000001' => ['type' => 'content', 'data' => ['content' => $document]]]);

    expect($blocks['0191f3a2-1111-4000-8000-000000000001']['data']['content'])->toContain('<strong>day</strong>')
        ->and(StoredEditorDocument::asHtml('<p>{"type":"doc","content":[]}</p>'))->toBe('<p>{"type":"doc","content":[]}</p>')
        ->and(StoredEditorDocument::asHtml('{"type":"doc","content":"one"}'))->toBe('{"type":"doc","content":"one"}')
        ->and(StoredEditorDocument::asHtml(null))->toBeNull();
});

it('leaves a document that a block keeps as a setting of its own', function (): void {
    $blocks = [['type' => 'quote', 'data' => ['note' => json_decode(storedEditorDocument(), true)]]];

    expect(StoredEditorDocument::asHtml($blocks))->toBe($blocks);
});

// A theme has a content view of its own, and lists and search descriptions read text only.
it('reads a stored document as words where a theme renders text and where a list shortens it', function (): void {
    expect(RenderHtmlContentAction::run(__(storedEditorDocument(), ['title' => 'x']))->toHtml())->toContain('<strong>day</strong>')->not->toContain('"type"')
        ->and(ExtractTextContentAction::run(storedEditorDocument(), decode: true, withoutSettings: true))->toContain('Every day boats')
        ->not->toContain('heading')->not->toContain('paragraph')->not->toContain('start');
});
