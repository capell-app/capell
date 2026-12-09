<?php

declare(strict_types=1);

use Capell\Core\Actions\Content\ExtractTextContentAction;

it('extracts plain text from HTML strings', function (): void {
    $input = '<p>Hello <strong>World</strong></p>';

    $output = ExtractTextContentAction::run($input);

    expect($output)->toBe('Hello World');
});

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
