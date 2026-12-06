<?php

declare(strict_types=1);

use Capell\Tests\Support\QueryMatcher;

it('reads the keys of an eager load whatever the driver quotes identifiers with', function (string $sql): void {
    expect(QueryMatcher::keysLoaded($sql, 'blueprints'))->toBe(['3', '7']);
})->with([
    'SQLite and PostgreSQL' => 'select * from "blueprints" where "blueprints"."id" in (3, 7) and "blueprints"."deleted_at" is null',
    'MySQL and MariaDB' => 'select * from `blueprints` where `blueprints`.`id` in (3, 7) and `blueprints`.`deleted_at` is null',
]);

it('reads bound keys from the bindings', function (): void {
    expect(QueryMatcher::keysLoaded('select * from `blueprints` where `blueprints`.`id` in (?, ?)', 'blueprints', ['a1', 'b2']))
        ->toBe(['a1', 'b2']);
});

it('ignores queries that are not an eager load of that table', function (string $sql): void {
    expect(QueryMatcher::keysLoaded($sql, 'blueprints'))->toBeNull();
})->with([
    'another table' => 'select * from `pages` where `pages`.`id` in (3)',
    'a subquery on the table' => 'select * from `pages` where exists (select * from `blueprints` where `pages`.`blueprint_id` = `blueprints`.`id`)',
    'another column' => 'select * from `blueprints` where `blueprints`.`parent_id` in (3)',
]);
