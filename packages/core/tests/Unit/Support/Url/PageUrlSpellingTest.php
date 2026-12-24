<?php

declare(strict_types=1);

use Capell\Core\Support\Url\PageUrlSpelling;

it('recognises another spelling of a stored address', function (string $stored, string $requested, bool $matches): void {
    expect(PageUrlSpelling::matches($stored, $requested))->toBe($matches);
})->with([
    'letter for letter' => ['/about-us', '/about-us', true],
    'letter case' => ['/about-us', '/About-US', true],
    'extra slashes' => ['/about/team', '//about///team/', true],
    'encoded letters and slashes' => ['/about/team', '/%61bout%2Fteam', true],
    'spaces at the end' => ['/about-us', '/about-us%20%20', true],
    'an accent for a plain letter' => ['/cafe', '/caf%C3%A9', true],
    'a plain letter for an accent' => ['/caf%C3%A9', '/cafe', false],
    'another accent' => ['/caf%C3%A9', '/caf%C3%A8', false],
    'a space inside' => ['/about-us', '/about%20-us', false],
    'encoded twice' => ['/about/team', '/about%252Fteam', false],
    'another address' => ['/about-us', '/about', false],
    'bytes that are not text' => ['/about-us', '/about-us%FF', false],
    'a control character' => ['/about-us', '/about-us%00', false],
]);

it("takes only the stored address, or its encoded form, as the page's own", function (): void {
    expect(PageUrlSpelling::isOwn('/about-us', '/about-us'))->toBeTrue()
        ->and(PageUrlSpelling::isOwn('/café', '/caf%C3%A9'))->toBeTrue()
        ->and(PageUrlSpelling::isOwn('/about-us', '/About-us'))->toBeFalse()
        ->and(PageUrlSpelling::isOwn('/about-us', '/about-us/'))->toBeFalse()
        ->and(PageUrlSpelling::isOwn('/caf%C3%A9', '/caf%c3%a9'))->toBeFalse();
});

it('puts one slash between segments and leaves the rest as written', function (string $path, string $expected): void {
    expect(PageUrlSpelling::singleSlashes($path))->toBe($expected);
})->with([
    ['', '/'], ['/', '/'], ['//', '/'], ['/About//Us/', '/About/Us'], ['//a%2F%2Fb', '/a%2F%2Fb'], ['/0/', '/0'],
]);

it('looks up every value a database can give for a matching address', function (string $stored, string $requested): void {
    // MySQL and PostgreSQL lower accented letters too; SQLite lowers a to z only.
    expect(PageUrlSpelling::lookupValues($requested))
        ->toContain(mb_strtolower($stored))
        ->toContain(strtolower($stored));
})->with([
    ['/About-Us', '/ABOUT-us/'], ['/caf%C3%A9', '/CAF%c3%89'], ['/cafe', '/Caf%C3%A9'], ['/Über', '/%C3%BCber'], ['/über', '/%C3%9Cber'],
]);

it('looks up nothing for a path that is not text', function (string $requested): void {
    expect(PageUrlSpelling::lookupValues($requested))->toBe([]);
})->with(['/%FF', '/about%00', '/about%0A']);

it('names every stored form of one address', function (string $requested, array $stored): void {
    expect(PageUrlSpelling::ownValues($requested))->toBe($stored);
})->with([
    'plain' => ['/about-us', ['/about-us']],
    'an accent' => ['/caf%C3%A9', ['/caf%C3%A9', '/caf%c3%a9', '/café']],
    'an encoded slash is not a slash' => ['/a%2Fb', ['/a%2Fb', '/a%2fb']],
    'bytes that are not text' => ['/a%FF', ['/a%FF', '/a%ff']],
]);
