<?php

declare(strict_types=1);

use Capell\Core\EventSourcing\Rollback\Support\StateDiffer;

it('finds no change in keys that a database holds in an order of its own', function (): void {
    $page = [
        'attributes' => ['name' => 'About', 'meta' => ['note' => 'first', 'colour' => 'green']],
        'translations' => [['title' => 'About us', 'language_id' => 1]],
    ];
    // As MySQL and PostgreSQL do with a JSON column.
    $recorded = [
        'attributes' => ['meta' => ['colour' => 'green', 'note' => 'first'], 'name' => 'About'],
        'translations' => [['language_id' => 1, 'title' => 'About us']],
    ];

    expect((new StateDiffer)->diff($page, $recorded))->toBe([]);
});

it('finds a change in the order of a list, and in a value under keys in another order', function (): void {
    $page = [
        'attributes' => ['name' => 'About', 'layout' => 'wide'],
        'terms' => [['id' => 1, 'order' => 0], ['id' => 2, 'order' => 1]],
    ];
    $recorded = [
        'attributes' => ['layout' => 'narrow', 'name' => 'About'],
        'terms' => [['id' => 2, 'order' => 1], ['id' => 1, 'order' => 0]],
    ];

    expect(array_column((new StateDiffer)->diff($page, $recorded), 'path'))->toBe(['attributes', 'terms']);
});
