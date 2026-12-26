<?php

declare(strict_types=1);

use Capell\Core\Actions\Content\ExtractTextContentAction;
use Capell\Core\Models\Translation;

it('extracts plain text from HTML strings', function (): void {
    $input = '<p>Hello <strong>World</strong></p>';

    $output = ExtractTextContentAction::run($input);

    expect($output)->toBe('Hello World');
});

it('puts a space between blocks of text, but not inside a word', function (string|array $content, string $text): void {
    expect(ExtractTextContentAction::run($content))->toBe($text);
})->with([
    'paragraphs' => ['<p>It took four people to carry it in.</p><p><img src="/oven.jpg"><u>And here is the first loaf.</u></p>', 'It took four people to carry it in. And here is the first loaf.'],
    'heading and list' => ['<h2>Bread</h2><ul><li>Rye</li><li>Spelt</li></ul>', 'Bread Rye Spelt'],
    'line break' => ['One<br>two<br />three', 'One two three'],
    'table cells' => ['<table><tr><td>Flour</td><td>500g</td></tr></table>', 'Flour 500g'],
    'blocks already on their own lines' => ["<p>One</p>\n<p>Two</p>", "One\nTwo"],
    'inline markup' => ['<p>un<strong>believ</strong>able</p>', 'unbelievable'],
    'stored blocks' => [[['type' => 'content', 'data' => ['content' => '<p>One.</p><p>Two.</p>']]], 'One. Two.'],
]);

it('extracts text from JSON content field', function (): void {
    $input = json_encode(['content' => ['Hello', 'World']]);

    $output = ExtractTextContentAction::run($input);

    expect($output)->toBe('Hello World');
});

it('extracts text from JSON encoded content blocks without structural labels', function (): void {
    $input = json_encode([[
        'type' => 'content',
        'data' => ['content' => '<p>Hello from blocks</p>'],
    ]], JSON_THROW_ON_ERROR);

    expect(ExtractTextContentAction::run($input))->toBe('Hello from blocks');
});

it('extracts text from nested array content', function (): void {
    $input = ['content' => ['Hello', ['World', 'from'], 'Capell']];

    $output = ExtractTextContentAction::run($input);

    expect($output)->toBe('Hello World from Capell');
});

it('strips HTML from nested array content', function (): void {
    $input = ['content' => ['content', '<p>Le Lorem</p>', ['<strong>Ipsum</strong>']]];

    $output = ExtractTextContentAction::run($input);

    expect($output)->toBe('content Le Lorem Ipsum');
});

it('applies word-safe limit without splitting words', function (): void {
    $input = 'Hello amazing world of content';

    $output = ExtractTextContentAction::run($input, 12);

    // 12 chars would cut after 'Hello amazing', but we trim to last whitespace
    expect($output)->toBe('Hello');

    $output2 = ExtractTextContentAction::run($input, 20);
    expect($output2)->toBe('Hello amazing world');
});

it('returns hard slice when no whitespace exists', function (): void {
    $input = 'Supercalifragilisticexpialidocious';

    $output = ExtractTextContentAction::run($input, 10);

    expect($output)->toBe('Supercalif');
});

it('handles multibyte characters safely', function (): void {
    $input = 'Привет мир контент';

    $output = ExtractTextContentAction::run($input, 12);

    // 12-char limit, keep whole words when possible
    expect(mb_strlen((string) $output))->toBeLessThanOrEqual(12);
    expect($output)->not()->toEndWith(' ');
});

it('leaves block types and editor state out of the text of any builder block', function (): void {
    $input = [[
        'type' => 'capell-app.before-after',
        'data' => [
            'beforeLabel' => 'Before',
            'afterLabel' => 'After',
            '__capell' => ['instance_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'field_path' => 'content.0.data'],
        ],
    ]];

    expect(ExtractTextContentAction::run($input))->toBe('Before After');
});

it('writes coded characters as themselves when asked, and counts them as one', function (): void {
    $input = '<p>Hollin &amp; Rudge&nbsp;fit stoves</p>';

    expect(ExtractTextContentAction::run($input))->toBe('Hollin &amp; Rudge&nbsp;fit stoves')
        ->and(ExtractTextContentAction::run($input, decode: true))->toBe('Hollin & Rudge fit stoves')
        ->and(ExtractTextContentAction::run($input, 16, decode: true))->toBe('Hollin & Rudge')
        ->and(ExtractTextContentAction::run('&lt;b&gt;', decode: true))->toBe('<b>');
});

it('leaves the settings of a block out of text that people read', function (): void {
    $input = [[
        'type' => 'cards',
        'data' => [
            'heading' => 'Our stoves',
            'heading_level' => 'h2',
            'align' => 'text-center',
            'link' => 'https://example.com/stoves',
            'colour' => '#0F766E',
            'items' => [['title' => 'Oak', 'text' => '<p>burns slowly</p>', 'icon' => 'heroicon-o-fire']],
        ],
    ], ['type' => 'content', 'data' => ['content' => '<p>roses</p>']]];

    expect(ExtractTextContentAction::run($input, withoutSettings: true))->toBe('Our stoves Oak burns slowly roses')
        ->and(ExtractTextContentAction::run($input))->toContain('h2');
});

it('makes the automatic description of a page from words, not from the settings of its blocks', function (): void {
    $translation = new Translation;
    $translation->content = json_encode([['type' => 'cards', 'data' => ['heading_level' => 'h2', 'heading' => 'Our stoves']]], JSON_THROW_ON_ERROR);

    expect($translation->meta_description)->toBe('Our stoves');

    $translation->meta = ['description' => 'h2 on purpose'];
    expect($translation->meta_description)->toBe('h2 on purpose');
});

it('makes the automatic summary of a page from words, not from the settings of its blocks', function (): void {
    $translation = new Translation;
    $translation->content = json_encode([
        ['type' => 'cards', 'data' => ['heading_level' => 'h2', 'heading' => 'Our stoves']],
        ['type' => 'content', 'data' => ['content' => '<p>roses</p>']],
    ], JSON_THROW_ON_ERROR);

    expect($translation->summary)->toBe('Our stoves roses');

    $translation->meta = ['summary' => 'h2 on purpose'];
    expect($translation->summary)->toBe('h2 on purpose');
});
