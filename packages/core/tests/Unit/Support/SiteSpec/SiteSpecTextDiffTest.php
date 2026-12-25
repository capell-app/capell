<?php

declare(strict_types=1);

use Capell\Core\Support\SiteSpec\SiteSpecTextDiff;

/*
 * Bug caught: "х" and "à" hold the byte 0x85, which a pattern that does not read UTF-8 takes for a line end, so the letter was cut in two.
 */
it('keeps every letter of the words it compares', function (string $words): void {
    expect(SiteSpecTextDiff::lines($words, $words . "\r\nNext\rLast\nEnd"))
        ->toBe(['  ' . $words, '+ Next', '+ Last', '+ End']);
})->with([
    'a Cyrillic word' => ['успех'],
    'an accented letter' => ['голосà вниз'],
    // Named, because a broken byte in a test's own name breaks the results file that parallel runs merge.
    'a broken byte' => ["caf\xE9"],
]);
