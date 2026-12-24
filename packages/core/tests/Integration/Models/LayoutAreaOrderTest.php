<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\MySqlKeyOrder;
use Illuminate\Support\Facades\DB;

function layoutAsMySqlStoresIt(Layout $layout): Layout
{
    MySqlKeyOrder::store(TableName::resolve('layouts'), 'containers', $layout->getKey());

    return Layout::query()->whereKey($layout->getKey())->sole();
}

/** @return array<array-key, mixed> */
function areasOf(Layout $layout): array
{
    return (array) $layout->getAttribute('containers');
}

it('keeps the areas of a layout in the order they were given', function (): void {
    $areas = [
        'centre' => ['widgets' => [['widget_key' => 'page-content', 'occurrence' => 1]], 'meta' => ['colspan' => 6]],
        'aside' => ['widgets' => [], 'meta' => ['colspan' => 3]],
        'main' => ['widgets' => [], 'meta' => ['colspan' => 3]],
    ];
    $layout = layoutAsMySqlStoresIt(Layout::factory()->createOne(['containers' => $areas]));

    expect(array_keys(areasOf($layout)))->toBe(['centre', 'aside', 'main'])
        ->and($layout->containers)->toEqual($areas);

    $layout->update(['containers' => ['main' => $areas['main'], ...$areas]]);

    expect(array_keys(areasOf(layoutAsMySqlStoresIt($layout))))->toBe(['main', 'centre', 'aside']);
});

it('hands out the areas without the position it stores with them', function (): void {
    $layout = Layout::factory()->createOne(['containers' => ['centre' => ['widgets' => []], 'main' => ['widgets' => []]]]);

    expect($layout->containers)->toBe(['centre' => ['widgets' => []], 'main' => ['widgets' => []]])
        ->and($layout->toArray()['containers'])->toBe(['centre' => ['widgets' => []], 'main' => ['widgets' => []]])
        ->and(json_decode((string) $layout->getRawOriginal('containers'), true))->toEqual([
            'centre' => ['widgets' => [], 'position' => 0],
            'main' => ['widgets' => [], 'position' => 1],
        ]);
});

it('reads a layout stored before areas had positions in the order the database returns', function (): void {
    $layout = Layout::factory()->createOne();
    DB::table(TableName::resolve('layouts'))->where('id', $layout->getKey())->update(['containers' => '{"main":{"widgets":[]},"aside":{"widgets":[]},"centre":{"widgets":[]}}']);

    $stored = Layout::query()->whereKey($layout->getKey())->sole();

    expect(array_keys(areasOf($stored)))->toBe(['main', 'aside', 'centre'])
        ->and($stored->isDirty())->toBeFalse();

    $stored->update(['containers' => array_reverse(areasOf($stored))]);

    expect(array_keys(areasOf(layoutAsMySqlStoresIt($stored))))->toBe(['centre', 'aside', 'main']);
});

it('puts an area that has no position after the areas that do', function (): void {
    $layout = Layout::factory()->createOne();
    DB::table(TableName::resolve('layouts'))->where('id', $layout->getKey())->update(['containers' => '{"new":{"widgets":[]},"main":{"widgets":[],"position":1},"centre":{"widgets":[],"position":0}}']);

    expect(array_keys(areasOf(Layout::query()->whereKey($layout->getKey())->sole())))->toBe(['centre', 'main', 'new']);
});

it('sees a new order as a change, and the same settings in another key order as none', function (): void {
    $layout = layoutAsMySqlStoresIt(Layout::factory()->createOne([
        'containers' => ['centre' => ['widgets' => [], 'meta' => ['padding' => ['md'], 'gap' => 2]], 'main' => ['widgets' => []]],
    ]));

    $layout->setAttribute('containers', ['centre' => ['meta' => ['padding' => ['md'], 'gap' => 2], 'widgets' => []], 'main' => ['widgets' => []]]);

    expect($layout->isDirty('containers'))->toBeFalse();

    $layout->setAttribute('containers', array_reverse(areasOf($layout)));
    expect($layout->isDirty('containers'))->toBeTrue();
});

it('keeps no areas and empty areas apart', function (): void {
    expect(Layout::factory()->createOne(['containers' => null])->refresh()->containers)->toBeNull()
        ->and(Layout::factory()->createOne(['containers' => []])->refresh()->containers)->toBe([]);
});
