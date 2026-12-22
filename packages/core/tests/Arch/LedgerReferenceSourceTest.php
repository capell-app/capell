<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

// This repository is public, so internal ticket numbers must not appear anywhere in
// it: comments, fixture titles, documentation or filenames. The specimens below are
// assembled from parts so that this file passes its own check.
function ledgerTextContainsReference(string $text): bool
{
    return preg_match('/\bCAP[-_][0-9]{3,}/i', $text) === 1;
}

function ledgerFilenameContainsReference(string $filename): bool
{
    return preg_match('/cap[-_]?[0-9]{3,}/i', basename($filename)) === 1;
}

function ledgerCheckedFiles(): Finder
{
    $root = dirname(__DIR__, 4);

    return Finder::create()->files()->ignoreDotFiles(false)->in([
        $root . '/.github',
        $root . '/docs',
        $root . '/packages',
        $root . '/scripts',
        $root . '/tests',
        $root . '/workbench',
    ])->exclude(['node_modules', 'vendor', 'output']);
}

it('keeps ledger references out of filenames', function (): void {
    $violations = [];

    foreach (ledgerCheckedFiles() as $file) {
        if (ledgerFilenameContainsReference($file->getFilename())) {
            $violations[] = $file->getPathname();
        }
    }

    expect($violations)->toBe([]);
});

it('keeps ledger references out of file contents', function (): void {
    $violations = [];

    foreach (ledgerCheckedFiles() as $file) {
        if (ledgerTextContainsReference($file->getContents())) {
            $violations[] = $file->getPathname();
        }
    }

    expect($violations)->toBe([]);
});

it('recognises a ledger reference in text', function (string $text, bool $expected): void {
    expect(ledgerTextContainsReference($text))->toBe($expected);
})->with([
    'comment' => ['// CAP-' . '1234: reason', true],
    'fixture title' => ["'title' => 'CAP-" . "0001 Golden Path'", true],
    'lower case' => ['cap-' . '1234', true],
    'placeholder' => ['CAP-XXXX', false],
    'ordinary word' => ['Handicap-1234', false],
]);

it('recognises a ledger reference in a filename', function (string $filename, bool $expected): void {
    expect(ledgerFilenameContainsReference($filename))->toBe($expected);
})->with([
    'class filename' => ['PrepareCap' . '1234EvidenceCommand.php', true],
    'document filename' => ['DECISION-cap-' . '1234-scope.md', true],
    'ordinary word' => ['Capabilities.php', false],
]);
