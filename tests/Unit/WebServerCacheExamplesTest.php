<?php

declare(strict_types=1);

/** @return list<string> the first group of every match in a guide */
function webServerGuideMatches(string $guide, string $pattern): array
{
    preg_match_all($pattern, (string) file_get_contents(dirname(__DIR__, 2) . '/docs/operations/' . $guide), $matches);

    return $matches[1];
}

it('sends whoever is signed in past the stored pages, under every name Laravel gives the cookie', function (string $cookie, bool $isSignedIn): void {
    $web = [
        ...array_map(static fn (string $pattern): string => '~' . $pattern . '~i', webServerGuideMatches('web-server.md', '/if \(\$http_cookie ~\* "([^"]+)"\)/')),
        // Apache minds capitals unless the rule ends in [NC].
        ...array_map(
            static fn (string $rule): string => '~' . strtok($rule, ' ') . '~' . (str_contains($rule, '[NC]') ? 'i' : ''),
            webServerGuideMatches('web-server.md', '/RewriteCond %\{HTTP_COOKIE\} !(.+)/'),
        ),
    ];

    // One for nginx and two for Apache.
    expect(count($web))->toBeGreaterThanOrEqual(3);

    foreach ($web as $pattern) {
        expect(preg_match($pattern, $cookie) === 1)->toBe($isSignedIn, $pattern);
    }

    $edge = webServerGuideMatches('making-capell-fast.md', '/lower\(http\.cookie\) contains "([^"]+)"/');

    expect($edge)->not->toBeEmpty()
        ->and(array_any($edge, static fn (string $part): bool => str_contains(strtolower($cookie), $part)))->toBe($isSignedIn);
})->with([
    'a new application' => ['theme=dark; laravel-session=abc', true],
    'a new application with a name' => ['my-shop-session=abc', true],
    'an older application' => ['my_shop_session=abc', true],
    'a name of one word' => ['session=abc', true],
    'a name in capitals' => ['theme=dark; ACME_SESSION=abc', true],
    'somebody who stays signed in' => ['remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d=abc', true],
    'a visitor who chose a language' => ['language=en; theme=dark', false],
]);

it('points nginx at the stored pages below the public directory', function (): void {
    $roots = webServerGuideMatches('web-server.md', '/set \$page_cache_root (\S+);/');

    expect($roots)->not->toBeEmpty();

    // try_files adds each path to the root of the site, which is already Laravel's public directory.
    foreach ($roots as $root) {
        expect($root)->toStartWith('/page-cache/');
    }
});

it('keeps stylesheets on disk for whoever is signed in, and asks nginx about one header at a time', function (): void {
    preg_match('/### nginx.*?```nginx\n(.*?)```/s', (string) file_get_contents(dirname(__DIR__, 2) . '/docs/operations/web-server.md'), $matches);

    // A rewrite to index.php takes the site's files with it. nginx reads "$a$b" in an if as plain text,
    // so a rule that joins two headers never matches.
    expect($matches[1] ?? '')->toContain('try_files $uri ')
        ->not->toContain('rewrite ')
        ->and(preg_match('/if \(\$\w+\$/', $matches[1] ?? ''))->toBe(0);
});
