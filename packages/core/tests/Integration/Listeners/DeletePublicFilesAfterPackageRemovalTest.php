<?php

declare(strict_types=1);

use Capell\Core\Actions\DeletePublicFilesOfRemovedPackagesAction;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->originalStoragePath = storage_path();
    $this->folder = storage_path('framework/testing/public-files-' . bin2hex(random_bytes(6)));
    app()->useStoragePath($this->folder . '/storage');
    $this->root = $this->folder . '/public/page-cache';

    foreach (['https.example.com/news', 'error', 'mine'] as $directory) {
        File::ensureDirectoryExists($this->root . '/' . $directory);
        File::put($this->root . '/' . $directory . '/page.html', 'stored');
    }
});

afterEach(function (): void {
    File::chmod($this->root, 0o755);
    app()->useStoragePath($this->originalStoragePath);
    File::deleteDirectory($this->folder);
});

function publicFilesNote(string $package, string $root, mixed $directories): string
{
    $note = storage_path(DeletePublicFilesOfRemovedPackagesAction::NOTES_DIRECTORY . '/pages.json');
    File::ensureDirectoryExists(dirname($note));
    File::put($note, json_encode(['package' => $package, 'root' => $root, 'directories' => $directories], JSON_THROW_ON_ERROR));

    return $note;
}

function consoleCommandFinished(string $command, int $exitCode = 0): string
{
    $output = new BufferedOutput;
    event(new CommandFinished($command, new ArrayInput([]), $output, $exitCode));

    return $output->fetch();
}

it('deletes the noted directories of a package Composer removed, and nothing beside them', function (string $command): void {
    $note = publicFilesNote('vendor/removed', $this->root, ['https.*', 'error']);

    consoleCommandFinished($command);

    expect($this->root . '/https.example.com')->not->toBeDirectory()
        ->and($this->root . '/error')->not->toBeDirectory()
        ->and($this->root . '/mine/page.html')->toBeFile()
        ->and($note)->not->toBeFile();
})->with(['package:discover', 'capell:package-cache']);

it('keeps the files of a package that is still on disk', function (): void {
    $note = publicFilesNote('laravel/framework', $this->root, ['https.*', 'error']);

    consoleCommandFinished('package:discover');

    expect($this->root . '/https.example.com/news/page.html')->toBeFile()
        ->and($note)->toBeFile();
});

it('waits for a discovery that succeeded', function (string $command, int $exitCode): void {
    publicFilesNote('vendor/removed', $this->root, ['https.*']);

    consoleCommandFinished($command, $exitCode);

    expect($this->root . '/https.example.com')->toBeDirectory();
})->with([['package:discover', 1], ['cache:clear', 0]]);

it('never reaches further than directories inside the noted root', function (mixed $directories): void {
    publicFilesNote('vendor/removed', $this->root, $directories);

    consoleCommandFinished('package:discover');

    expect($this->root . '/https.example.com/news/page.html')->toBeFile()
        ->and($this->root . '/error/page.html')->toBeFile()
        ->and($this->root . '/mine/page.html')->toBeFile();
})->with([
    'everything' => [['*', '?*', '.*']],
    'a path' => [['../page-cache/error', 'https.example.com/news', '..']],
    'no list' => ['error'],
    'not names' => [[1, null]],
]);

it('unlinks a linked directory without following it', function (): void {
    $target = $this->folder . '/elsewhere';
    File::ensureDirectoryExists($target);
    File::put($target . '/keep.html', 'keep');
    symlink($target, $this->root . '/https.linked.example');
    publicFilesNote('vendor/removed', $this->root, ['https.*']);

    consoleCommandFinished('package:discover');

    expect(is_link($this->root . '/https.linked.example'))->toBeFalse()
        ->and($target . '/keep.html')->toBeFile();
});

it('leaves an unreadable note alone', function (): void {
    $note = publicFilesNote('vendor/removed', $this->root, ['https.*']);
    File::put($note, '{');

    expect(consoleCommandFinished('package:discover'))->toBe('')
        ->and($this->root . '/https.example.com')->toBeDirectory();
});

it('says which files it could not delete, and tries again the next time', function (): void {
    Exceptions::fake();
    $note = publicFilesNote('vendor/removed', $this->root, ['error']);
    File::chmod($this->root, 0o555);

    $said = consoleCommandFinished('package:discover');

    expect($said)->toContain($this->root . '/error')->toContain('your web server may still show them')
        ->and($note)->toBeFile();
    Exceptions::assertReported(RuntimeException::class);

    File::chmod($this->root, 0o755);
    consoleCommandFinished('package:discover');

    expect($this->root . '/error')->not->toBeDirectory()
        ->and($note)->not->toBeFile();
})->skip(fn (): bool => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes everywhere');
