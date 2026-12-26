<?php

declare(strict_types=1);

it('says in German too what goes with a deleted record, with the same names and numbers in it', function (string $file, string $prefix): void {
    $read = static function (string $locale) use ($file, $prefix): array {
        $path = dirname(__DIR__, 3) . sprintf('/resources/lang/%s/%s.php', $locale, $file);

        return is_file($path) ? array_filter(require $path, static fn (string $key): bool => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY) : [];
    };
    $placeholders = static function (string $text): array {
        preg_match_all('/:[a-z]+|\{1\}|\[2,\*\]/', $text, $found);

        return $found[0];
    };

    $english = $read('en');
    $german = $read('de');

    expect($english)->not->toBeEmpty()
        ->and(array_keys($german))->toBe(array_keys($english));

    foreach ($english as $key => $text) {
        expect($german[$key])->not->toBe($text)
            ->and($placeholders($german[$key]))->toBe($placeholders($text), $key);
    }
})->with([
    'the numbers' => ['generic', 'deletion_impact_'],
    'the pages under it' => ['page_deletion', ''],
]);
