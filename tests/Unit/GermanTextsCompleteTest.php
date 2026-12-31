<?php

declare(strict_types=1);

use Illuminate\Support\Arr;

/** @return array<string, string> */
function textsOf(string $file): array
{
    return is_file($file) ? array_filter(Arr::dot(require $file), is_string(...)) : [];
}

/** @return list<string> */
function blanksToFill(string $text): array
{
    // Laravel fills `:count` in `:countd` and `:counth` too, so the letter behind it is a word of its own.
    preg_match_all('/:count(?=[dh]\b)|:[a-z_]+/i', $text, $blanks);
    $blanks = array_values(array_unique($blanks[0]));
    sort($blanks);

    return $blanks;
}

/** @return array<string, array{string, string}> */
function germanTextFiles(): array
{
    $files = [];

    foreach (glob(dirname(__DIR__, 2) . '/packages/*/resources/lang/en/*.php') ?: [] as $english) {
        $files[basename(dirname($english, 4)) . '/' . basename($english)] = [$english, dirname($english, 2) . '/de/' . basename($english)];
    }

    return $files;
}

it('fills in the same values and forms in German as in English', function (string $english, string $german): void {
    $texts = textsOf($english);
    $wrong = [];

    foreach (array_intersect_key(textsOf($german), $texts) as $key => $translated) {
        $sameForms = substr_count($translated, '|') === substr_count($texts[$key], '|');
        $empty = trim($translated) === '' && trim($texts[$key]) !== '';

        if ($empty || ! $sameForms || blanksToFill($translated) !== blanksToFill($texts[$key])) {
            $wrong[$key] = $translated;
        }
    }

    expect($wrong)->toBe([]);
})->with(germanTextFiles());

/*
 * A text may be added in English first: this names what still shows in English and lets the change through.
 * The Coverage workflow runs on main every night and before a release. It sets CAPELL_GERMAN_MUST_BE_COMPLETE, and
 * there a missing text fails.
 */
it('gives a person who works in German every text in German', function (): void {
    $missing = [];

    foreach (germanTextFiles() as $name => [$english, $german]) {
        foreach (array_keys(array_diff_key(textsOf($english), textsOf($german))) as $key) {
            $missing[] = $name . ' ' . $key;
        }
    }

    if ($missing !== [] && getenv('CAPELL_GERMAN_MUST_BE_COMPLETE') !== '1') {
        $this->markTestIncomplete("Not written in German yet:\n" . implode("\n", $missing));
    }

    expect($missing)->toBe([], 'These still show in English');
});

/*
 * Laravel fills `:theme` wherever it stands, inside `capell:make:theme` too, and the command in the advice is then
 * one nobody can run. A value that is part of a command is passed in as a whole, or under another name.
 */
it('has no text whose own value also stands inside a word', function (string $english, string $german): void {
    $wrong = [];

    foreach (['en' => textsOf($english), 'de' => textsOf($german)] as $locale => $texts) {
        foreach ($texts as $key => $text) {
            preg_match_all('/(?<!\pL):([a-z_]+)/iu', $text, $blanks);

            foreach (array_unique($blanks[1]) as $blank) {
                if (preg_match('/\pL:' . $blank . '/iu', $text) === 1) {
                    $wrong[$locale . ' ' . $key] = $text;
                }
            }
        }
    }

    expect($wrong)->toBe([]);
})->with(germanTextFiles());
