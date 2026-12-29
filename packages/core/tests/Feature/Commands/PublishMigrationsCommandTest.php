<?php

declare(strict_types=1);

use Capell\Core\Actions\PublishMigrationsAction;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->temporaryBasePath = sys_get_temp_dir() . '/capell-publish-migrations-test-' . uniqid();
    $this->sourceDirectory = $this->temporaryBasePath . '/package';

    File::ensureDirectoryExists($this->temporaryBasePath . '/database/migrations');
    File::ensureDirectoryExists($this->sourceDirectory);
    $this->app->setBasePath($this->temporaryBasePath);
});

afterEach(function (): void {
    if (is_dir($this->temporaryBasePath)) {
        File::deleteDirectory($this->temporaryBasePath);
    }
});

/** @return array<string, string> The published files by name, with their contents. */
function publishedMigrationFiles(): array
{
    return collect(File::files(database_path('migrations')))
        ->mapWithKeys(fn (SplFileInfo $file): array => [$file->getFilename() => File::get($file->getPathname())])
        ->all();
}

it('copies timestamped migration files without renaming them', function (): void {
    $itemName = '2026_05_10_190832_01_create_test_table';
    File::put($this->sourceDirectory . '/' . $itemName . '.php', '<?php // first');

    artisanCommand('capell:publish-migrations', [
        '--items' => [$itemName],
        '--path' => $this->sourceDirectory,
    ])->assertExitCode(0)
        ->expectsOutputToContain('Publish report: 1 applied, 0 blocked.')
        ->run();

    expect(publishedMigrationFiles())->toBe([$itemName . '.php' => '<?php // first']);
});

it('copies full migration paths without renaming them', function (): void {
    $sourceFile = $this->sourceDirectory . '/2026_05_10_190832_02_create_second_table.php';
    File::put($sourceFile, '<?php // second');

    artisanCommand('capell:publish-migrations', [
        '--items' => [$sourceFile],
    ])->assertExitCode(0)->run();

    expect(publishedMigrationFiles())->toBe([basename($sourceFile) => '<?php // second']);
});

it('publishes php stubs to php files with the same timestamped base name', function (): void {
    $itemName = '2026_05_10_190832_03_create_stub_table';
    File::put($this->sourceDirectory . '/' . $itemName . '.php.stub', '<?php // stub');

    artisanCommand('capell:publish-migrations', [
        '--items' => [$itemName],
        '--path' => $this->sourceDirectory,
    ])->assertExitCode(0)->run();

    expect(publishedMigrationFiles())->toBe([$itemName . '.php' => '<?php // stub']);
});

it('creates migrations directory if missing', function (): void {
    $itemName = '2026_05_10_190832_04_create_directory_table';
    File::put($this->sourceDirectory . '/' . $itemName . '.php', '<?php // directory');
    File::deleteDirectory(database_path('migrations'));

    artisanCommand('capell:publish-migrations', [
        '--items' => [$itemName],
        '--path' => $this->sourceDirectory,
    ])->assertExitCode(0)->run();

    expect(publishedMigrationFiles())->toBe([$itemName . '.php' => '<?php // directory']);
});

it('fails clearly when the destination directory is not writable', function (): void {
    $itemName = '2026_05_10_190832_06_create_unwritable_table';
    $sourceFile = $this->sourceDirectory . '/' . $itemName . '.php';
    $migrationsDirectory = database_path('migrations');

    // A fake disk: a process run as root can write to any real folder.
    $filesystem = new FakeMigrationFilesystem([
        'fileExists' => [$sourceFile => true],
        'isWritable' => [$migrationsDirectory => false],
    ]);
    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    artisanCommand('capell:publish-migrations', [
        '--items' => [$itemName],
        '--path' => $this->sourceDirectory,
    ])->assertFailed()
        ->expectsOutputToContain(sprintf("Cannot publish migrations because '%s' is not writable", $migrationsDirectory))
        ->run();

    expect(array_column($filesystem->calls, 0))->not->toContain('copy');
});

it('warns and skips if source file does not exist', function (): void {
    artisanCommand('capell:publish-migrations', [
        '--items' => ['2026_05_10_190832_05_missing_source'],
        '--path' => $this->sourceDirectory,
    ])->assertExitCode(0)
        ->expectsOutputToContain('does not exist. Skipping.')
        ->expectsOutputToContain('Publish report: 0 applied, 1 blocked.')
        ->run();

    expect(publishedMigrationFiles())->toBe([]);
});

it('fails if items are missing', function (): void {
    artisanCommand('capell:publish-migrations', [
        '--path' => $this->sourceDirectory,
    ])->assertExitCode(1)
        ->expectsOutputToContain('--items')
        ->run();

    expect(publishedMigrationFiles())->toBe([]);
});

it('fails if path is not a directory', function (): void {
    artisanCommand('capell:publish-migrations', [
        '--items' => ['2026_05_10_190832_01_create_test_table'],
        '--path' => $this->temporaryBasePath . '/not-a-directory',
    ])->assertExitCode(1)
        ->expectsOutputToContain('--path');
});

it('fails if type is invalid', function (): void {
    $itemName = '2026_05_10_190832_01_create_test_table';
    File::put($this->sourceDirectory . '/' . $itemName . '.php', '<?php');

    artisanCommand('capell:publish-migrations', [
        '--items' => [$itemName],
        '--path' => $this->sourceDirectory,
        '--type' => 'invalid',
    ])->assertExitCode(1)
        ->expectsOutputToContain('--type')
        ->run();

    expect(File::allFiles(database_path()))->toBe([]);
});

it('publishes direct stub paths and stops immediately on direct missing files', function (): void {
    $stubPath = $this->sourceDirectory . '/2026_05_10_190832_08_create_direct_stub.php.stub';
    $basePath = $this->sourceDirectory . '/2026_05_10_190832_09_create_extensionless';
    $missingPath = $this->sourceDirectory . '/missing.php';
    File::put($stubPath, '<?php // direct stub');
    File::put($basePath, '');
    File::put($basePath . '.php', '<?php // extensionless');

    $result = PublishMigrationsAction::run('migrations', [$stubPath, $basePath]);

    expect($result->successful())->toBeTrue()
        ->and($result->applied)->toBe(2)
        ->and(publishedMigrationFiles())->toEqualCanonicalizing([
            '2026_05_10_190832_08_create_direct_stub.php' => '<?php // direct stub',
            '2026_05_10_190832_09_create_extensionless.php' => '<?php // extensionless',
        ]);

    File::cleanDirectory(database_path('migrations'));
    $missing = PublishMigrationsAction::run('migrations', [$missingPath, $stubPath]);

    expect($missing->successful())->toBeFalse()
        ->and($missing->errors[0] ?? '')->toContain($missingPath)
        ->and(publishedMigrationFiles())->toBe([]);
});

it('leaves the migrations that change host permissions out of an embedded host, whoever publishes them', function (InstallMode $mode, string $expected): void {
    config(['capell.install.mode' => $mode->value]);
    $source = $this->temporaryBasePath . '/package';
    $name = InstallMode::HOST_PERMISSION_MIGRATIONS[2];
    File::ensureDirectoryExists($source);
    File::put($source . '/' . $name . '.php', '<?php');

    artisanCommand('capell:publish-migrations', ['--items' => [$name], '--path' => $source])
        ->assertExitCode(0)
        ->expectsOutputToContain($expected);

    expect(File::exists(database_path('migrations/' . $name . '.php')))->toBe($mode === InstallMode::Standalone);
})->with([
    'embedded' => [InstallMode::Embedded, 'Left out'],
    'standalone' => [InstallMode::Standalone, 'Publish report: 1 applied, 0 blocked.'],
]);
