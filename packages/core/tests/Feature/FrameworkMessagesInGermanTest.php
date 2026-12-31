<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/** @return array<string, string> */
function frameworkTexts(string $file): array
{
    return array_filter(Arr::dot(require $file), is_string(...));
}

/** @return list<string> the values a text fills in, whatever their capitals */
function frameworkBlanks(string $text): array
{
    preg_match_all('/:[a-z]+/i', $text, $blanks);
    $names = array_values(array_unique(array_map(mb_strtolower(...), $blanks[0])));
    sort($names);

    return $names;
}

it('names a field and its problem in German', function (): void {
    app()->setLocale('de');

    $errors = Validator::make(
        ['farbe' => 'blau', 'name' => ''],
        ['farbe' => 'regex:/^#[0-9a-f]{6}$/', 'name' => 'required'],
        attributes: ['farbe' => 'hauptfarbe', 'name' => 'name'],
    )->errors();

    expect($errors->first('farbe'))->toBe('„Hauptfarbe“ hat nicht das richtige Format.')
        ->and($errors->first('name'))->toBe('Füllen Sie „Name“ aus.')
        ->and(__('passwords.sent'))->toBe('Wir haben Ihnen einen Link zum Zurücksetzen des Passworts geschickt.');
});

it('leaves English as Laravel has it', function (): void {
    app()->setLocale('en');

    expect(__('validation.required', ['attribute' => 'name']))->toBe('The name field is required.');
});

it('reads the wording of the app last, so it wins', function (): void {
    $loader = resolve('translation.loader');
    assert($loader instanceof FileLoader);
    resolve(Illuminate\Contracts\Translation\Translator::class);
    $paths = array_map(realpath(...), $loader->paths());

    expect(array_search(realpath(dirname(__DIR__, 2) . '/resources/framework-lang'), $paths, true))->toBeInt()
        ->and(end($paths))->toBe(realpath(app()->langPath()));
});

it('fills in the same values as Laravel, and names a message Laravel has added', function (): void {
    $missing = [];
    $wrong = [];

    foreach (glob(dirname((string) new ReflectionClass(Translator::class)->getFileName()) . '/lang/en/*.php') ?: [] as $file) {
        $german = frameworkTexts(dirname(__DIR__, 2) . '/resources/framework-lang/de/' . basename($file));

        foreach (Arr::except(frameworkTexts($file), 'custom.attribute-name.rule-name') as $key => $text) {
            if (! isset($german[$key])) {
                $missing[] = basename($file, '.php') . '.' . $key;
            } elseif (frameworkBlanks($german[$key]) !== frameworkBlanks($text)) {
                $wrong[$key] = $german[$key];
            }
        }
    }

    expect($wrong)->toBe([]);

    if ($missing !== []) {
        $this->markTestIncomplete('Still in English: ' . implode(', ', $missing));
    }
});
