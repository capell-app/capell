<?php

declare(strict_types=1);

use Illuminate\Support\Arr;

it('says everything about confirming an address in German too, with the same names and numbers in it', function (): void {
    $read = static fn (string $locale): array => Arr::dot(require dirname(__DIR__, 3) . sprintf('/resources/lang/%s/address_confirmation.php', $locale));
    $placeholders = static function (string $text): array {
        preg_match_all('/:[a-z]+/', $text, $found);

        return array_values(Arr::sort(array_unique($found[0])));
    };

    $english = $read('en');
    $german = $read('de');

    expect(array_keys($german))->toBe(array_keys($english));

    foreach ($english as $key => $text) {
        expect($placeholders($german[$key]))->toBe($placeholders($text), $key);
    }
});
