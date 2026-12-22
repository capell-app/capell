<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

// This repository is public, so internal ticket numbers must not appear anywhere in
// it: comments, fixture titles, documentation or filenames. The specimens below are
// assembled from parts so that this file passes its own check.
function ledgerTextContainsReference(string $text): bool
{
    // A number on its own word, with or without a separator, or inside a camel-case name.
    return preg_match('/(?:(?<![A-Za-z])(?i:cap)|(?<=[a-z])Cap)[-_]?\d{3,}/', $text) === 1;
}

function ledgerFilenameContainsReference(string $filename): bool
{
    return preg_match('/cap[-_]?[0-9]{3,}/i', basename($filename)) === 1;
}

// Generated screenshot evidence sits in a folder named after a ticket and records that path.
// The evidence is not edited by hand, so these exact files and that exact path are allowed.
function ledgerCheckedText(string $path, string $contents): string
{
    $receipts = 'docs/screenshot-receipts/cap' . '0100/';

    if (in_array($path, [$receipts . 'full-authenticated-queue.json', $receipts . 'targeted-authenticated-queue.json'], true)) {
        return '';
    }

    return $path === 'scripts/screenshots/prepare-marketplace-gallery.test.mjs'
        ? str_replace($receipts, '', $contents)
        : $contents;
}

/** @param list<string> $directories */
function ledgerCheckedFiles(?string $root = null, array $directories = ['.github', 'docs', 'packages', 'scripts', 'tests', 'workbench']): Finder
{
    $root ??= dirname(__DIR__, 4);

    return Finder::create()->files()->ignoreDotFiles(false)
        ->in(array_map(fn (string $directory): string => $root . '/' . $directory, $directories))
        ->exclude(['node_modules', 'vendor', 'output'])
        ->ignoreVCSIgnored(true);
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
        $path = substr($file->getPathname(), strlen(dirname(__DIR__, 4)) + 1);

        if (ledgerTextContainsReference(ledgerCheckedText($path, $file->getContents()))) {
            $violations[] = $file->getPathname();
        }
    }

    expect($violations)->toBe([]);
});

it('scans the committed files', function (): void {
    $root = dirname(__DIR__, 4);
    $paths = array_map(fn (SplFileInfo $file): string => $file->getPathname(), iterator_to_array(ledgerCheckedFiles(), false));

    expect($paths)->toContain(
        __FILE__,
        $root . '/.github/workflows/split-monorepo.yml',
        $root . '/docs/packages/core-next-major-compatibility-decision.json',
        $root . '/scripts/hooks/pre-push.py',
        $root . '/tests/fixtures/editor-public-golden-path.json',
    );
});

it('skips files that git ignores', function (): void {
    $root = sys_get_temp_dir() . '/ledger-guard-' . bin2hex(random_bytes(8));
    $files = new Filesystem;
    $files->ensureDirectoryExists($root . '/.git');
    $files->ensureDirectoryExists($root . '/docs/local');
    $files->put($root . '/.gitignore', "/docs/local\n");
    $files->put($root . '/docs/kept.md', '');
    $files->put($root . '/docs/local/notes.md', '');

    try {
        $names = array_map(fn (SplFileInfo $file): string => $file->getFilename(), iterator_to_array(ledgerCheckedFiles($root, ['docs']), false));

        expect($names)->toBe(['kept.md']);
    } finally {
        $files->deleteDirectory($root);
    }
});

it('allows only the named screenshot evidence', function (): void {
    $reference = 'docs/screenshot-receipts/cap' . '0100/targeted-authenticated-queue.json';

    expect(ledgerCheckedText($reference, $reference))->toBe('')
        ->and(ledgerTextContainsReference(ledgerCheckedText('scripts/screenshots/prepare-marketplace-gallery.test.mjs', $reference)))->toBeFalse()
        ->and(ledgerTextContainsReference(ledgerCheckedText('scripts/other.mjs', $reference)))->toBeTrue();
});

it('recognises a ledger reference in text', function (string $text, bool $expected): void {
    expect(ledgerTextContainsReference($text))->toBe($expected);
})->with([
    'comment' => ['// CAP-' . '1234: reason', true],
    'fixture title' => ["'title' => 'CAP-" . "0001 Golden Path'", true],
    'lower case' => ['cap-' . '1234', true],
    'placeholder' => ['CAP-XXXX', false],
    'ordinary word' => ['Handicap-1234', false],
    'function name' => ['function cap' . '0532CorePolicyActor()', true],
    'worktree path' => ['.capell-wt/cap' . '5105/vendor', true],
    'camel case name' => ['PrepareCap' . '1234Evidence', true],
    'longer word' => ['recap' . '1234', false],
]);

it('recognises a ledger reference in a filename', function (string $filename, bool $expected): void {
    expect(ledgerFilenameContainsReference($filename))->toBe($expected);
})->with([
    'class filename' => ['PrepareCap' . '1234EvidenceCommand.php', true],
    'document filename' => ['DECISION-cap-' . '1234-scope.md', true],
    'ordinary word' => ['Capabilities.php', false],
]);
