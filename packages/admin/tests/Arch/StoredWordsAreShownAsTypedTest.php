<?php

declare(strict_types=1);

use Capell\Tests\Support\StoredWordsInMarkup;

/*
 * A name, title or address is shown as somebody typed it, on every admin screen. A plain string does that by itself.
 * Words inside an HtmlString, or in an option of a list that takes HTML, go through e() first.
 */
it('shows stored words as they were typed in every heading, column and list', function (): void {
    $root = dirname(__DIR__, 4);
    // What is printed here is not something a person typed, or it was escaped before it came here.
    $known = [
        // The button Filament drew.
        'packages/admin/src/Filament/Components/Forms/Editor/ContentBuilder.php: $triggerHtml',
        // The field hands on the options of the screen that uses it, and that screen is read itself.
        'packages/admin/src/Filament/Components/Forms/OptionMorphToSelect.php: $types[$typeAlias]->getOptionLabel($select, $value)',
        'packages/admin/src/Filament/Components/Forms/OptionMorphToSelect.php: $options',
        'packages/admin/src/Filament/Components/Forms/OptionMorphToSelect.php: array_slice($options, 0, $limit, true)',
        'packages/admin/src/Filament/Components/Forms/OptionMorphToSelect.php: $state',
        // Both callers in the column escape it.
        'packages/admin/src/Filament/Components/Tables/Columns/Page/PageSummaryColumn.php: $title',
    ];

    $directories = array_map(static fn (string $directory): string => 'packages/' . basename(dirname($directory)) . '/src', glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: []);
    $found = StoredWordsInMarkup::scan($root, $directories);

    expect($directories)->not->toBeEmpty()
        ->and(array_values(array_diff($found, $known)))->toBe([], 'Return a plain string, or put e() round each stored word.')
        ->and(array_values(array_diff($known, $found)))->toBe([], 'This is no longer found, so take it off the list.');
});

it('knows a stored word in markup', function (string $source, bool $reported): void {
    expect(StoredWordsInMarkup::inSource("<?php\n" . $source) !== [])->toBe($reported);
})->with([
    'a name in a heading' => ['function getTitle($record) { return new HtmlString("<b>" . $record->name . "</b>"); }', true],
    'a name through a variable' => ['function getTitle($record) { $name = trim($record->name); return new HtmlString("<b>{$name}</b>"); }', true],
    'a name through a method of the same class' => ['class Page { function title() { return new HtmlString($this->label()); } function label() { return $this->record->name; } }', true],
    'a name in a translated line' => ['function hint($record) { return new HtmlString(__("a.key", ["name" => $record->name])); }', true],
    'names in a list that takes HTML' => ['Select::make("tag")->allowHtml()->options(fn ($tags) => $tags->map(fn ($tag) => $tag->name));', true],
    'a name through e()' => ['function getTitle($record) { return new HtmlString("<b>" . e($record->name) . "</b>"); }', false],
    'names, each through e()' => ['function names($tags) { return new HtmlString(implode(", ", array_map(e(...), $tags))); }', false],
    'a name in JavaScript' => ['function show($name) { return new HtmlString(sprintf("open[%s]", Js::from($name))); }', false],
    'a number' => ['function total(int $total) { return new HtmlString("<b>" . $total . "</b>"); }', false],
    'a name in a list of plain words' => ['Select::make("tag")->options(fn ($tags) => $tags->map(fn ($tag) => $tag->name));', false],
]);
