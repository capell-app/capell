<?php

declare(strict_types=1);

use Capell\Core\Support\Media\VideoChapters;

it('reads a time and a name on each line', function (): void {
    expect(VideoChapters::parse("0:00 Feeding the starter\n\n0:38 - How wet the dough should be\n1:02:07 Into the oven"))->toBe([
        ['seconds' => 0, 'name' => 'Feeding the starter'],
        ['seconds' => 38, 'name' => 'How wet the dough should be'],
        ['seconds' => 3727, 'name' => 'Into the oven'],
    ]);
});

it('names the line that cannot be a chapter', function (string $text, ?int $line): void {
    expect(VideoChapters::firstWrongLine($text))->toBe($line);
})->with([
    'all right' => ["0:00 One\n0:10 Two", null],
    'nothing' => ['', null],
    'no time' => ["0:00 One\nTwo", 2],
    'no name' => ["0:00 One\n0:10", 2],
    'goes back' => ["0:00 One\n0:10 Two\n0:05 Three", 3],
    'no such time' => ['0:75 One', 1],
]);
