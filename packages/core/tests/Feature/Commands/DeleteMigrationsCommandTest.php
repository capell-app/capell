<?php

declare(strict_types=1);

use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->temporaryBasePath = sys_get_temp_dir() . '/capell-delete-migrations-test-' . uniqid();
    $this->app->setBasePath($this->temporaryBasePath);
    $this->ownMigration = database_path('migrations/2026_01_01_000000_create_own_table.php');

    File::ensureDirectoryExists(database_path('migrations'));
    File::put($this->ownMigration, '<?php');
});

afterEach(function (): void {
    if (is_dir($this->temporaryBasePath)) {
        File::deleteDirectory($this->temporaryBasePath);
    }
});

/**
 * Registers a package with these migration files and publishes each of them.
 *
 * @param  list<string>  $sourceFiles
 * @return list<string> The published paths.
 */
function packageWithPublishedMigrations(string $packagePath, string $name, array $sourceFiles): array
{
    File::ensureDirectoryExists($packagePath . '/database/migrations');
    CapellCore::registerPackage($name, PackageTypeEnum::Plugin, path: $packagePath, version: '1.0.0');

    return array_map(function (string $sourceFile) use ($packagePath): string {
        File::put($packagePath . '/database/migrations/' . $sourceFile, '<?php');
        $published = database_path('migrations/' . basename($sourceFile, '.stub'));
        File::put($published, '<?php');

        return $published;
    }, $sourceFiles);
}

it('deletes published migration files for an extension', function (): void {
    $packagePath = $this->temporaryBasePath . '/packages/example-extension';
    $published = packageWithPublishedMigrations($packagePath, 'vendor/example-extension', [
        '2026_05_10_190832_01_create_example_table.php',
        '2026_05_10_190832_02_create_second_table.php.stub',
    ]);
    [$ofAnotherPackage] = packageWithPublishedMigrations($this->temporaryBasePath . '/packages/other-extension', 'vendor/other-extension', [
        '2026_05_10_190832_03_create_other_table.php',
    ]);

    artisanCommand('capell:delete-migrations', [
        'extension' => 'vendor/example-extension',
    ])->assertExitCode(0)
        ->expectsOutputToContain('Delete report: 2 deleted, 0 blocked, 0 skipped.')
        ->run();

    expect(array_filter($published, is_file(...)))->toBe([])
        ->and($ofAnotherPackage)->toBeFile()
        ->and($this->ownMigration)->toBeFile()
        ->and(File::files($packagePath . '/database/migrations'))->toHaveCount(2);
});

it('deletes published migration files for all registered packages', function (): void {
    $published = [
        ...packageWithPublishedMigrations($this->temporaryBasePath . '/packages/first-extension', 'vendor/first-extension', [
            '2026_05_10_190832_01_create_first_table.php',
        ]),
        ...packageWithPublishedMigrations($this->temporaryBasePath . '/packages/second-extension', 'vendor/second-extension', [
            '2026_05_10_190832_02_create_second_table.php',
        ]),
    ];

    artisanCommand('capell:delete-migrations', [
        '--all' => true,
    ])->assertExitCode(0)->run();

    expect(array_filter($published, is_file(...)))->toBe([])
        ->and($this->ownMigration)->toBeFile();
});

it('requires an extension name or all option', function (): void {
    artisanCommand('capell:delete-migrations')
        ->assertExitCode(1)
        ->expectsOutputToContain('--all');
});

it('fails when the extension is unknown', function (): void {
    artisanCommand('capell:delete-migrations', [
        'extension' => 'vendor/missing-extension',
    ])->assertExitCode(1)
        ->expectsOutputToContain('vendor/missing-extension');
});
