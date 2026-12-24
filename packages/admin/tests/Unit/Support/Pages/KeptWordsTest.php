<?php

declare(strict_types=1);

use Capell\Admin\Support\Pages\KeptWords;

it('lists what was typed and is not on the page, as plain text under the name of its field', function (): void {
    $page = ['name' => 'Opening hours', 'layout_id' => 'wide', 'translations' => ['record-1' => ['title' => 'Hours', 'content' => '<p>Open daily.</p>', 'meta' => ['slug' => 'hours']]]];
    $document = ['type' => 'doc', 'content' => [
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Sundays']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Open '], ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'ten to four']]],
    ]];
    $kept = [
        'name' => 'Opening hours',
        'layout_id' => 'narrow',
        'translations' => ['record-1' => ['title' => 'New hours', 'content' => $document, 'meta' => ['slug' => 'hours', 'description' => '<p>Fish &amp; chips</p><p>Every day</p>']]],
        'blocks' => ['7f3c1a2b' => ['type' => 'quote', 'data' => ['text' => 'A new quote']]],
        'order' => '12',
    ];

    expect(KeptWords::missingFrom($kept, $page))->toBe([
        ['label' => 'Title', 'text' => 'New hours'],
        ['label' => 'Content', 'text' => "Sundays\n\nOpen ten to four"],
        ['label' => 'Description', 'text' => "Fish & chips\n\nEvery day"],
        ['label' => 'Text', 'text' => 'A new quote'],
    ])->and(KeptWords::missingFrom($page, $page))->toBe([]);
});
