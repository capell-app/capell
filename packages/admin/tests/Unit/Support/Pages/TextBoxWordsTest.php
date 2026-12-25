<?php

declare(strict_types=1);

use Capell\Admin\Support\Pages\TextBoxWords;

it('tells an empty text box from one that holds something', function (mixed $state, bool $words): void {
    expect(TextBoxWords::areIn($state))->toBe($words);
})->with([
    'nothing stored' => [null, false],
    'an empty string' => ['', false],
    'an empty paragraph' => ['<p></p>', false],
    'spaces and an empty line' => ["<p>&nbsp;<br></p>\n<p> \u{200B}</p>", false],
    'an empty list of blocks' => ['[]', false],
    'an empty document' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'start']]]], false],
    'a document with an empty line' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'hardBreak']]]]], false],
    'words' => ['<p>Open on Sundays</p>', true],
    'a zero' => ['<p>0</p>', true],
    'words that start like a list' => ['[draft] Open on Sundays', true],
    'a picture without words' => ['<p><img src="/van.jpg"></p>', true],
    'text that cannot be read' => ["\xC3\x28", true],
    'a document with words' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]], true],
    'a document with a picture' => [['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => '/van.jpg']]]], true],
    'stored blocks' => ['[{"type":"paragraph-block","data":{}}]', true],
    'blocks in the form' => [['a1' => ['type' => 'paragraph', 'data' => ['text' => 'Hello']]], true],
]);
