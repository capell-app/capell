<?php

declare(strict_types=1);

use Capell\Tests\Support\StylesheetRuntime;

/*
 * A theme writes its brand and link colours whole ("#0f766e"), and its text colours as numbers ("15 23 42"). A whole
 * colour inside rgb() is no colour: the browser drops it, and links in page text looked like the text around them.
 */
it('uses the brand and link colours of a theme as whole colours', function (string $stylesheet): void {
    $css = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $stylesheet);

    expect($css)->not->toBeEmpty()
        ->not->toMatch('/rgb\(\s*var\(\s*--color-(primary|link)/');
})->with([
    'resources/css/base/base.css',
    'resources/css/base/typography.css',
    'resources/css/base/links.css',
    'resources/css/base/interactions.css',
    'publishes/build/capell-frontend.css',
]);

it('gives links in page text the link colour of the theme, in the built stylesheet too', function (): void {
    $stylesheet = StylesheetRuntime::inspect(dirname(__DIR__, 3) . '/publishes/build/capell-frontend.css');

    // The first variable is the colour that is used; those after it are what is left when a theme sets none.
    $colours = collect($stylesheet['rules'])
        ->filter(static fn (array $rule): bool => $rule['classes'] === ['content-component'])
        ->flatMap(static fn (array $rule): array => $rule['declarations'])
        ->filter(static fn (array $declaration): bool => $declaration['property'] === 'color')
        ->map(static fn (array $declaration): ?string => $declaration['variables'][0] ?? null);

    expect($colours->all())->toContain('--color-link');
});

it('writes the small line above the heading of an error page dark enough to read', function (): void {
    $page = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/errors/minimal.blade.php');
    $luminance = static function (string $pattern) use ($page): float {
        expect(preg_match($pattern, $page, $found))->toBe(1);
        [$red, $green, $blue] = array_map(static function (string $part): float {
            $value = hexdec($part) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split($found[1], 2));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    };

    $paper = $luminance('/body \\{[^}]*background: #([0-9a-f]{6})/');
    $ink = $luminance('/\\.error-page__code \\{[^}]*?color: #([0-9a-f]{6})/');

    expect(($paper + 0.05) / ($ink + 0.05))->toBeGreaterThan(4.5);
});
