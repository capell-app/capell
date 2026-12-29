<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PublishCapellMigrationsAction;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeMigrationFilesystem;
use Capell\Core\Tests\Support\HostMigrationIsolation;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(HostMigrationIsolation::setUp(app()));
});

it('publishes the core schema and settings migrations into the application', function (): void {
    PublishCapellMigrationsAction::run(new NullProgressReporter);

    expect(File::exists(database_path('migrations/2026_05_10_190832_12_create_pages_table.php')))->toBeTrue()
        ->and(File::exists(database_path('settings/2026_05_10_190833_01_add_locale_settings.php')))->toBeTrue();
});

it('fails loudly when publishing core migrations fails', function (): void {
    $fakeFilesystem = new class extends FakeMigrationFilesystem
    {
        public function isWritable(string $path): bool
        {
            $this->calls[] = ['isWritable', $path];

            return false;
        }
    };

    app()->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    PublishCapellMigrationsAction::run(new NullProgressReporter);
})->throws(
    RuntimeException::class,
    'Failed publishing Capell migrations.',
);
