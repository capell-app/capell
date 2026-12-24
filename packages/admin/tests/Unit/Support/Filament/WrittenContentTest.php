<?php

declare(strict_types=1);

use Capell\Admin\Support\Filament\WrittenContent;

it('takes what somebody chose or wrote for content', function (mixed $value): void {
    expect(WrittenContent::isIn($value))->toBeTrue();
})->with([
    'text' => 'Words',
    'an image alone' => '<p><img src="/a.jpg"></p>',
    'a block without settings' => [['id' => ['type' => 'latest-posts', 'data' => ['heading' => null]]]],
    'a divider alone' => [['type' => 'doc', 'content' => [['type' => 'horizontalRule']]]],
    'a kind an extension stores' => [['schema' => ['type' => 'article']]],
    'a text block with words' => [['id' => ['type' => 'content', 'data' => ['content' => '<p>Words</p>']]]],
]);

it('takes a field nobody touched for empty', function (mixed $value): void {
    expect(WrittenContent::isIn($value))->toBeFalse();
})->with([
    'nothing' => null,
    'an empty line' => '<p>&nbsp;</p>',
    'an empty text editor' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'start']]]]],
    'the text block a language starts with' => [['id' => ['type' => 'content', 'data' => ['content' => null, 'mediaOrdering' => 'before', '__capell' => ['instance_id' => 'a-number']]]]],
]);
