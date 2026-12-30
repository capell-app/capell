<?php

declare(strict_types=1);

use Capell\Admin\Support\Livewire\FormMerge;
use Illuminate\Support\Str;

/**
 * @param  array<array-key, mixed>  $opened
 * @param  array<array-key, mixed>  $mine
 * @param  array<array-key, mixed>  $newest
 */
function mergeForms(array $opened, array $mine, array $newest): FormMerge
{
    return FormMerge::of(FormMerge::remember($opened), $mine, $newest);
}

/** @return array<string, mixed> */
function formattedText(string $words): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $words]]]]];
}

it('keeps both changes when each changed another field', function (array $opened, array $mine, array $theirs, array $both): void {
    $merge = mergeForms($opened, $mine, $theirs);

    expect($merge->conflicts)->toBe([])
        ->and($merge->data)->toEqual($both);
})->with([
    'fields beside each other' => [['a' => 1, 'b' => 1], ['a' => 2, 'b' => 1], ['a' => 1, 'b' => 2], ['a' => 2, 'b' => 2]],
    'fields in one group' => [['meta' => ['a' => 1, 'b' => 1]], ['meta' => ['a' => 2, 'b' => 1]], ['meta' => ['a' => 1, 'b' => 2]], ['meta' => ['a' => 2, 'b' => 2]]],
    'a group that was empty' => [['meta' => null], ['meta' => ['a' => 1]], ['meta' => ['b' => 2]], ['meta' => ['a' => 1, 'b' => 2]]],
    'one form for each language' => [
        ['words' => [2 => ['title' => 'a'], 3 => ['title' => 'b']]],
        ['words' => [2 => ['title' => 'mine'], 3 => ['title' => 'b']]],
        ['words' => [2 => ['title' => 'a'], 3 => ['title' => 'theirs']]],
        ['words' => [2 => ['title' => 'mine'], 3 => ['title' => 'theirs']]],
    ],
    'a field I emptied' => [['a' => 'x', 'b' => 1], ['a' => '', 'b' => 1], ['a' => 'x', 'b' => 2], ['a' => '', 'b' => 2]],
    'a field they emptied' => [['a' => 'x', 'b' => 1], ['a' => 'x', 'b' => 2], ['a' => null, 'b' => 1], ['a' => null, 'b' => 2]],
    'the same change twice' => [['a' => 1], ['a' => '2'], ['a' => 2], ['a' => '2']],
    'records of their own' => [
        ['rows' => ['record-1' => ['url' => 'a', 'default' => true], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-1' => ['url' => 'mine', 'default' => true], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-1' => ['url' => 'a', 'default' => false], 'record-3' => ['url' => 'c']]],
        ['rows' => ['record-1' => ['url' => 'mine', 'default' => false], 'record-3' => ['url' => 'c']]],
    ],
    'a record I deleted' => [
        ['rows' => ['record-1' => ['url' => 'a'], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-1' => ['url' => 'a']]],
        ['rows' => ['record-1' => ['url' => 'theirs'], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-1' => ['url' => 'theirs']]],
    ],
]);

it('adds my new rows to theirs', function (): void {
    $new = (string) Str::uuid();
    $merge = mergeForms(['rows' => []], ['rows' => [$new => ['url' => 'mine']]], ['rows' => ['record-7' => ['url' => 'theirs']]]);

    expect($merge->conflicts)->toBe([])
        ->and($merge->data)->toBe(['rows' => ['record-7' => ['url' => 'theirs'], $new => ['url' => 'mine']]]);
});

it('keeps the order I gave the rows', function (): void {
    $row = static fn (string $url): array => ['url' => $url];
    $merge = mergeForms(
        ['rows' => ['record-1' => $row('a'), 'record-2' => $row('b')]],
        ['rows' => ['record-2' => $row('b'), 'record-1' => $row('a')]],
        ['rows' => ['record-1' => $row('a'), 'record-2' => $row('theirs')]],
    );

    expect($merge->conflicts)->toBe([])
        ->and($merge->data['rows'])->toBe(['record-2' => $row('theirs'), 'record-1' => $row('a')]);
});

it('takes the order they gave the rows when I left it', function (): void {
    $merge = mergeForms(
        ['rows' => ['record-1' => ['url' => 'a'], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-1' => ['url' => 'mine'], 'record-2' => ['url' => 'b']]],
        ['rows' => ['record-2' => ['url' => 'b'], 'record-1' => ['url' => 'a']]],
    );

    expect($merge->conflicts)->toBe([])
        ->and($merge->data['rows'])->toBe(['record-2' => ['url' => 'b'], 'record-1' => ['url' => 'mine']]);
});

it('leaves a field both changed to the person, with mine in the form', function (mixed $opened, mixed $mine, mixed $theirs, string $field): void {
    $merge = mergeForms(['a' => $opened, 'b' => 1], ['a' => $mine, 'b' => 1], ['a' => $theirs, 'b' => 2]);

    expect($merge->conflicts)->toBe([$field])
        ->and($merge->data)->toEqual(['a' => $mine, 'b' => 2]);
})->with([
    'a word' => ['x', 'mine', 'theirs', 'a'],
    'a list' => [['x'], ['x', 'mine'], ['x', 'theirs'], 'a'],
    'a text with its formatting' => [formattedText('x'), formattedText('mine'), formattedText('theirs'), 'a'],
    'a field in a group' => [['c' => 1], ['c' => 2], ['c' => 3], 'a.c'],
    'the order of the rows' => [
        ['record-1' => ['url' => 'a'], 'record-2' => ['url' => 'b'], 'record-3' => ['url' => 'c']],
        ['record-2' => ['url' => 'b'], 'record-1' => ['url' => 'a'], 'record-3' => ['url' => 'c']],
        ['record-3' => ['url' => 'c'], 'record-1' => ['url' => 'a'], 'record-2' => ['url' => 'b']],
        'a',
    ],
    'a row they changed and I deleted' => [['record-1' => ['url' => 'x']], [], ['record-1' => ['url' => 'theirs']], 'a.record-1'],
]);

it('does not take a new key of the same rows, or a number that came back as text, for a change', function (): void {
    $rows = static fn (string ...$words): array => array_combine(array_map(static fn (): string => (string) Str::uuid(), $words), array_map(static fn (string $word): array => ['text' => $word], $words));
    $merge = mergeForms(['rows' => $rows('one', 'two'), 'order' => 5], ['rows' => $rows('one', 'two'), 'order' => '5'], ['rows' => $rows('one', 'theirs'), 'order' => 6]);

    expect($merge->conflicts)->toBe([])
        ->and(array_values($merge->data['rows']))->toBe([['text' => 'one'], ['text' => 'theirs']])
        ->and($merge->data['order'])->toBe(6);
});
