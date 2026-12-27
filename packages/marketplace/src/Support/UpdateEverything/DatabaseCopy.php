<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Core\Actions\Backup\CreateBackupAction;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Support\Backup\BackupArtifactStore;
use Capell\Core\Support\Backup\DatabaseBackupDriverRegistry;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Filesystem\DirectoryCreator;
use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** The copy of the database that is made before an update. */
final readonly class DatabaseCopy
{
    private const int KEPT = 3;

    public function __construct(
        private UpdateEverythingStore $store,
        private BackupArtifactStore $backups,
        private DatabaseBackupDriverRegistry $drivers,
        private DatabasePlatformRegistry $platforms,
        private Filesystem $files,
    ) {}

    public function kind(): UpdateEverythingCopy
    {
        if ($this->sqliteFile() !== null) {
            return UpdateEverythingCopy::Automatic;
        }

        try {
            $this->backups->assertAvailable();

            return UpdateEverythingCopy::Backup;
        } catch (Throwable) {
            return UpdateEverythingCopy::Person;
        }
    }

    public function bytes(): int
    {
        $file = $this->sqliteFile();

        return $file === null ? 0 : (int) filesize($file);
    }

    /** Makes the copy and says where it is. */
    public function make(UpdateEverythingCopy $kind): ?string
    {
        return match ($kind) {
            UpdateEverythingCopy::Automatic => $this->copySqlite(),
            UpdateEverythingCopy::Backup => sprintf('%s: %s', $this->backups->diskName(), CreateBackupAction::run(databaseOnly: true)->snapshotId),
            UpdateEverythingCopy::Person => null,
        };
    }

    private function copySqlite(): string
    {
        $directory = $this->store->directory('copies');
        DirectoryCreator::ensure($directory, 0700, 'The folder for copies of the database could not be created.');

        $path = sprintf('%s/%s-%s.sqlite', $directory, now()->format('Y-m-d-His'), bin2hex(random_bytes(3)));
        $this->drivers->for('sqlite')->create(DB::getDefaultConnection(), $path);

        throw_if(! is_file($path) || filesize($path) === 0, RuntimeException::class, 'The copy of the database is empty.');

        $copies = $this->files->glob($directory . '/*.sqlite');
        sort($copies);
        $this->files->delete(array_slice($copies, 0, -self::KEPT));

        return $path;
    }

    private function sqliteFile(): ?string
    {
        $connection = DB::connection();
        $file = $connection->getConfig('database');

        return $this->platforms->for($connection)->family() === DatabaseFamily::Sqlite && is_string($file) && is_file($file) ? $file : null;
    }
}
