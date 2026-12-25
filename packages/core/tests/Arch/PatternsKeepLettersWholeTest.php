<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * Without the `u` flag a pattern works on bytes, and \R, \v and \h then match single bytes that are half of a
 * letter: \R and \v match the second byte of "Å" and "х", \h the second byte of "à". A name is cut in two and shown
 * as a broken character. To split text into lines, write '/\r\n|\n|\r/': it needs no flag and, unlike a pattern with
 * the `u` flag, it still answers when the text holds a broken byte.
 */

/** @return list<string> the patterns in the source that can cut a letter in half */
function patternsThatCutLetters(string $source): array
{
    preg_match_all('/([\'"])([\/~#@%])((?:\\\\.|(?!\1|\\\\).)*)\2([a-zA-Z]*)\1/s', $source, $matches, PREG_SET_ORDER);

    return array_values(array_map(
        static fn (array $match): string => $match[0],
        array_filter($matches, static fn (array $match): bool => ! str_contains($match[4], 'u')
            && ! str_contains($match[3], "\n")
            // A backslash may be written once or twice in a PHP string.
            && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\[RhHvV](?![a-zA-Z])/', str_replace('\\\\', '\\', $match[3])) === 1),
    ));
}

it('finds a pattern that cuts letters in half, and leaves the others alone', function (string $source, bool $cuts): void {
    expect(patternsThatCutLetters($source) !== [])->toBe($cuts);
})->with([
    'lines without the flag' => ["preg_split('/\\R/', \$text)", true],
    'paragraphs without the flag' => ["preg_split('/\\R{2,}/', \$text)", true],
    'spaces without the flag' => ["preg_replace('/\\h+/', ' ', \$text)", true],
    'with another flag' => ['preg_match("~a\\R~ms", $text)', true],
    'with an escaped backslash' => ["preg_split('/\\\\R/', \$text)", true],
    'with the flag' => ["preg_replace('/\\s*\\R\\s*/u', '', \$text)", false],
    'plain line ends' => ["preg_split('/\\r\\n|\\n|\\r/', \$text)", false],
    'a class name' => ["'/App\\\\Report/'", false],
]);

it('splits text without cutting letters in half', function (): void {
    $found = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 4) . '/packages')->name('*.php')->exclude(['tests', 'vendor', 'node_modules']) as $file) {
        foreach (patternsThatCutLetters($file->getContents()) as $pattern) {
            $found[] = $file->getRelativePathname() . ': ' . $pattern;
        }
    }

    expect($found)->toBe([]);
});
