<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Backup;

use Capell\Core\Data\Backup\BackupApplicationStateData;
use Capell\Core\Data\Backup\BackupArtifactData;
use Capell\Core\Data\Backup\BackupManifestData;
use Capell\Core\Data\Backup\BackupRestoreResultData;
use Capell\Core\Data\Backup\ScratchRestoreFailureData;
use Capell\Core\Enums\Backup\ScratchRestoreStage;
use Capell\Core\Exceptions\Backup\ScratchRestoreFailedException;
use Capell\Core\Support\Backup\BackupArtifactStore;
use Capell\Core\Support\Backup\BackupTemporaryFiles;
use Capell\Core\Support\Backup\DatabaseBackupDriverRegistry;
use Capell\Core\Support\Install\InstallReportRedactor;
use Capell\Core\Support\Process\ArtisanProcessEnvironment;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\TableName;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use InvalidArgumentException;
use JsonException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Normalizer;
use RuntimeException;
use Throwable;

/**
 * @method static BackupRestoreResultData run(string $snapshotId, string $scratchDatabase, ?string $mediaDisk = null, ?string $mediaPrefix = null, bool $acceptKeyMismatch = false)
 */
final class RestoreBackupAction
{
    use AsFake;
    use AsObject;

    private const string MIGRATIONS_CHECK = 'core.migrations';

    public function __construct(
        private readonly Repository $config,
        private readonly FilesystemManager $filesystems,
        private readonly DatabaseBackupDriverRegistry $drivers,
        private readonly BackupArtifactStore $store,
        private readonly ProcessFactoryInterface $processes,
    ) {}

    /**
     * Colons are ordinary filename characters on POSIX filesystems, so backups
     * holding names like `report 10:30.pdf` must restore. On Windows any colon
     * in a segment addresses an NTFS alternate data stream (`file.txt:hidden`,
     * typed or not), and a trailing dot or space is silently stripped, so both
     * are rejected there.
     */
    public static function isSafeRelativePath(string $path, string $osFamily = PHP_OS_FAMILY): bool
    {
        $path = str_replace('\\', '/', $path);

        if ($path === '' || str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || preg_match('/^[A-Za-z]:/', $path) === 1 || preg_match('/:[^\/]*:\$/', $path) === 1) {
            return false;
        }

        $windows = $osFamily === 'Windows';

        return array_all(explode('/', $path), static fn (string $segment): bool => ! in_array($segment, ['', '.', '..'], true)
            && (! $windows || (! str_contains($segment, ':') && preg_match('/[. ]$/', $segment) !== 1)));
    }

    public function handle(
        string $snapshotId,
        string $scratchDatabase,
        ?string $mediaDisk = null,
        ?string $mediaPrefix = null,
        bool $acceptKeyMismatch = false,
    ): BackupRestoreResultData {
        $this->store->assertAvailable();
        $manifest = BackupManifestData::fromManifestArray($this->store->manifest($snapshotId));

        throw_if($manifest->snapshotId !== $snapshotId, RuntimeException::class, 'Backup manifest identity does not match the requested snapshot.');

        $applicationDifferences = $this->applicationDifferences($manifest, $acceptKeyMismatch);
        $this->assertScratchDatabase($manifest, $scratchDatabase);
        $this->assertMediaTarget($manifest, $mediaDisk, $mediaPrefix);
        $this->assertArtifacts($manifest);
        $temporaryFiles = resolve(BackupTemporaryFiles::class);

        try {
            $compressedDatabase = $temporaryFiles->create('capell-restore-gzip-');
            $databaseArtifact = $temporaryFiles->create('capell-restore-database-');
            $this->store->download($manifest->database->path, $compressedDatabase);
            $this->assertLocalArtifact($manifest->database, $compressedDatabase);
            $this->gunzip($compressedDatabase, $databaseArtifact);
            $temporaryFiles->release($compressedDatabase);
            $restoredDatabase = $this->drivers->for($manifest->databaseDriver)->restore(
                $manifest->connectionName,
                $databaseArtifact,
                $scratchDatabase,
            );
            $temporaryFiles->release($databaseArtifact);
            $mediaFiles = 0;

            try {
                $this->restoreMedia($manifest, $mediaDisk, $mediaPrefix, $temporaryFiles, $mediaFiles);
            } catch (Throwable $throwable) {
                $reason = $this->redact($throwable->getMessage(), $manifest->connectionName);

                throw new ScratchRestoreFailedException(
                    (string) __('capell-core::backup.restore_media_failed', ['restored' => $mediaFiles, 'expected' => count($manifest->media), 'reason' => $reason]),
                    new ScratchRestoreFailureData(ScratchRestoreStage::Media, $snapshotId, $restoredDatabase, $mediaDisk, $mediaPrefix, $mediaFiles, count($manifest->media), $reason),
                    $throwable,
                );
            }

            [$doctorStatus, $failedChecks] = $this->runDoctor($manifest, $snapshotId, $restoredDatabase, $mediaDisk, $mediaPrefix, $mediaFiles);

            return new BackupRestoreResultData($snapshotId, $restoredDatabase, $mediaFiles, $doctorStatus, $applicationDifferences, $failedChecks);
        } finally {
            $temporaryFiles->cleanup();
        }
    }

    /**
     * Compares the snapshot's recorded application state with the running one before anything is written.
     * A different APP_KEY is refused: the snapshot's encrypted columns would be unreadable. Other
     * differences are returned for the operator to read. A version 1 snapshot records none and restores as before.
     *
     * @return list<string>
     */
    private function applicationDifferences(BackupManifestData $manifest, bool $acceptKeyMismatch): array
    {
        if (! $manifest->application instanceof BackupApplicationStateData) {
            return [];
        }

        $running = CaptureBackupApplicationStateAction::run($manifest->connectionName);

        throw_if(! $acceptKeyMismatch && $manifest->application->appKeyFingerprint !== null
            && ! in_array($manifest->application->appKeyFingerprint, resolve(CaptureBackupApplicationStateAction::class)->decryptableKeyFingerprints(), true), RuntimeException::class, (string) __('capell-core::backup.state_key_differs'));

        return CompareBackupApplicationStateAction::run($manifest->application, $running);
    }

    private function assertScratchDatabase(BackupManifestData $manifest, string $scratchDatabase): void
    {
        $prefix = $this->config->get('capell-backup.scratch.database_prefix', 'capell_restore_');

        throw_if(! is_string($prefix) || $prefix === '' || ! str_starts_with($scratchDatabase, $prefix)
            || preg_match('/\A[A-Za-z]\w{2,62}\z/', $scratchDatabase) !== 1, InvalidArgumentException::class, 'Restore requires a safe scratch database name with the configured prefix.');

        $liveDatabase = $this->config->get(sprintf('database.connections.%s.database', $manifest->connectionName));

        throw_if(! is_string($liveDatabase) || $liveDatabase === '', RuntimeException::class, 'The live database target is not configured.');

        if ($manifest->databaseDriver === 'sqlite') {
            $scratchDirectory = (string) $this->config->get('capell-backup.scratch.sqlite_directory', '');
            $scratchPath = rtrim($scratchDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $scratchDatabase . '.sqlite';

            throw_if($scratchDirectory === '' || $this->samePath($liveDatabase, $scratchPath), InvalidArgumentException::class, 'Scratch restore database must differ from the live database.');

            return;
        }

        throw_if($liveDatabase === $scratchDatabase, InvalidArgumentException::class, 'Scratch restore database must differ from the live database.');
    }

    private function assertMediaTarget(BackupManifestData $manifest, ?string $mediaDisk, ?string $mediaPrefix): void
    {
        if ($manifest->media === []) {
            return;
        }

        throw_if($mediaDisk === null || $mediaDisk === '' || $mediaPrefix === null || $mediaPrefix === '', InvalidArgumentException::class, 'Media restore requires a scratch media disk and non-empty prefix.');

        $configuredMediaDisks = $this->config->get('capell-backup.media_disks', []);
        throw_unless(is_array($configuredMediaDisks), RuntimeException::class, 'Backup media disks must be an array.');
        $liveDisks = array_values(array_unique(array_filter([
            $this->store->diskName(),
            ...$configuredMediaDisks,
            ...array_map(static fn (BackupArtifactData $artifact): ?string => $artifact->sourceDisk, $manifest->media),
        ], static fn (mixed $disk): bool => is_string($disk) && $disk !== '')));

        throw_if(in_array($mediaDisk, $liveDisks, true), InvalidArgumentException::class, 'Scratch media disk must be different from every live media disk and the backup disk.');

        throw_unless($this->safeRelativePath($mediaPrefix), InvalidArgumentException::class, 'Scratch media prefix is unsafe.');

        $targetPaths = $this->mediaTargetPaths($manifest, $mediaPrefix);

        $targetDisk = $this->filesystems->disk($mediaDisk);

        $this->assertLocalMediaTargetPath($targetDisk, $mediaPrefix);
        foreach ($targetPaths as $targetPath) {
            $this->assertLocalMediaTargetPath($targetDisk, $targetPath);
        }

        throw_if($targetDisk->exists($mediaPrefix) || $targetDisk->allFiles($mediaPrefix) !== [], InvalidArgumentException::class, 'Scratch media prefix must be empty.');
    }

    private function assertLocalMediaTargetPath(Filesystem $targetDisk, string $targetPath): void
    {
        if (! $targetDisk instanceof LocalFilesystemAdapter) {
            return;
        }

        $diskPath = $targetDisk->path('');
        $resolvedDiskPath = realpath($diskPath);

        throw_unless(is_string($resolvedDiskPath), InvalidArgumentException::class, __('capell-core::backup.destinations_collide'));

        $candidate = rtrim($diskPath, '/\\');

        foreach (explode('/', str_replace('\\', '/', $targetPath)) as $segment) {
            $candidate .= DIRECTORY_SEPARATOR . $segment;

            if (! file_exists($candidate) && ! is_link($candidate)) {
                continue;
            }

            $resolvedCandidate = realpath($candidate);

            throw_if(! is_string($resolvedCandidate) || ! is_dir($resolvedCandidate)
                || ! $this->pathIsWithin($resolvedCandidate, $resolvedDiskPath), InvalidArgumentException::class, __('capell-core::backup.destinations_collide'));
        }
    }

    private function pathIsWithin(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');

        if (PHP_OS_FAMILY === 'Windows') {
            $path = mb_strtolower($path, 'UTF-8');
            $root = mb_strtolower($root, 'UTF-8');
        }

        return $path === $root || str_starts_with($path, $root . '/');
    }

    /** @return list<string> */
    private function mediaTargetPaths(BackupManifestData $manifest, string $mediaPrefix): array
    {
        $sourceDisks = array_unique(array_map(static fn (BackupArtifactData $artifact): ?string => $artifact->sourceDisk, $manifest->media));
        $multipleDisks = count($sourceDisks) > 1;
        $targets = [];
        $occupied = [];

        foreach ($manifest->media as $artifact) {
            throw_if($artifact->sourceDisk === null || ! $this->safeRelativePath($artifact->sourceDisk)
                || str_contains($artifact->sourceDisk, '/') || str_contains($artifact->sourceDisk, '\\')
                || $artifact->sourcePath === null || ! $this->safeRelativePath($artifact->sourcePath), RuntimeException::class, __('capell-core::backup.unsafe_source'));

            $target = str_replace('\\', '/', $mediaPrefix) . '/'
                . ($multipleDisks ? rawurlencode($artifact->sourceDisk) . '/' : '')
                . str_replace('\\', '/', $artifact->sourcePath);
            // Compare canonical Unicode spellings and case before any mutation;
            // scratch filesystems can treat those distinct manifest paths as one.
            $portableTarget = Normalizer::normalize(mb_strtolower($target, 'UTF-8'));
            throw_if($portableTarget === false, RuntimeException::class, __('capell-core::backup.unsafe_source'));

            throw_if(isset($occupied[$portableTarget]), RuntimeException::class, __('capell-core::backup.destinations_collide'));
            $occupied[$portableTarget] = true;
            $targets[] = $target;
        }

        foreach (array_keys($occupied) as $target) {
            for ($parent = dirname($target); $parent !== '.'; $parent = dirname($parent)) {
                throw_if(isset($occupied[$parent]), RuntimeException::class, __('capell-core::backup.destinations_collide'));
            }
        }

        return $targets;
    }

    private function assertArtifacts(BackupManifestData $manifest): void
    {
        foreach ([$manifest->database, ...$manifest->media] as $artifact) {
            $issue = $this->store->artifactIssue($manifest->snapshotId, $artifact->path, $artifact->bytes, $artifact->sha256);

            throw_if($issue !== null, RuntimeException::class, 'Backup snapshot failed integrity verification: ' . $issue . '.');
        }

        foreach ($manifest->media as $artifact) {
            throw_if($artifact->sourceDisk === null || $artifact->sourceDisk === ''
                || $artifact->sourcePath === null || ! $this->safeRelativePath($artifact->sourcePath), RuntimeException::class, 'Backup media artifact has an unsafe source target.');
        }
    }

    private function assertLocalArtifact(BackupArtifactData $artifact, string $localPath): void
    {
        $bytes = filesize($localPath);
        $checksum = hash_file('sha256', $localPath);

        throw_if($bytes !== $artifact->bytes || ! is_string($checksum) || ! hash_equals($artifact->sha256, $checksum), RuntimeException::class, 'Downloaded backup artifact failed integrity verification.');
    }

    private function gunzip(string $sourcePath, string $destinationPath): void
    {
        $source = gzopen($sourcePath, 'rb');
        $destination = fopen($destinationPath, 'wb');

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                gzclose($source);
            }

            if (is_resource($destination)) {
                fclose($destination);
            }

            throw new RuntimeException('Unable to decompress the database backup.');
        }

        try {
            throw_if(stream_copy_to_stream($source, $destination) === false, RuntimeException::class, 'Unable to decompress the database backup.');
        } finally {
            gzclose($source);
            fclose($destination);
        }
    }

    private function restoreMedia(
        BackupManifestData $manifest,
        ?string $mediaDisk,
        ?string $mediaPrefix,
        BackupTemporaryFiles $temporaryFiles,
        int &$restored,
    ): void {
        if ($manifest->media === []) {
            return;
        }

        throw_if($mediaDisk === null || $mediaPrefix === null, RuntimeException::class, 'Scratch media target was not validated.');

        $target = $this->filesystems->disk($mediaDisk);
        $targetPaths = $this->mediaTargetPaths($manifest, $mediaPrefix);

        foreach ($manifest->media as $index => $artifact) {
            throw_if($artifact->sourcePath === null || ! $this->safeRelativePath($artifact->sourcePath), RuntimeException::class, 'Backup media artifact has an unsafe source path.');

            $temporaryPath = $temporaryFiles->create('capell-restore-media-');
            $this->store->download($artifact->path, $temporaryPath);
            $this->assertLocalArtifact($artifact, $temporaryPath);
            $stream = fopen($temporaryPath, 'rb');

            throw_if($stream === false, RuntimeException::class, 'Unable to read a restored media artifact.');

            try {
                $this->assertLocalMediaTargetPath($target, $targetPaths[$index]);
                throw_unless($target->put($targetPaths[$index], $stream), RuntimeException::class, 'Unable to write a restored media artifact.');
            } finally {
                fclose($stream);
            }

            $temporaryFiles->release($temporaryPath);
            $restored = $index + 1;
        }
    }

    /** @return array{0: string, 1: list<array{id: string, label: string, message: string, remediation: string|null}>} The status, and the failed checks that wait for the upgrade. */
    private function runDoctor(
        BackupManifestData $manifest,
        string $snapshotId,
        string $restoredDatabase,
        ?string $mediaDisk,
        ?string $mediaPrefix,
        int $mediaFiles,
    ): array {
        $base = new ScratchRestoreFailureData(
            ScratchRestoreStage::Doctor,
            $snapshotId,
            $restoredDatabase,
            $mediaDisk,
            $mediaPrefix,
            $mediaFiles,
            count($manifest->media),
            '',
        );
        $connection = $manifest->connectionName;

        try {
            $process = $this->processes->make(
                [
                    PHP_BINARY,
                    base_path('artisan'),
                    'capell:doctor',
                    '--json',
                    '--connection=' . $connection,
                    '--database=' . $restoredDatabase,
                ],
                base_path(),
                ArtisanProcessEnvironment::prepare(),
            );
            $process->setTimeout(max(60, (int) $this->config->get('capell-backup.process_timeout_seconds', 3600)));
            $process->run();
        } catch (Throwable $throwable) {
            $reason = $this->redact($throwable->getMessage(), $connection);

            throw new ScratchRestoreFailedException(
                (string) __('capell-core::backup.restore_doctor_process_failed', ['exit' => 'n/a', 'reason' => $reason]),
                $base->withDoctorResult('process', $reason),
                $throwable,
            );
        }

        $exitCode = $process->getExitCode();

        try {
            $report = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $report = null;
        }

        if (! is_array($report) || ! isset($report['status'])) {
            $kind = $process->isSuccessful() ? 'invalid_json' : 'process';
            $reason = $this->redact(trim($process->getErrorOutput()) !== '' ? $process->getErrorOutput() : $process->getOutput(), $connection);

            throw new ScratchRestoreFailedException(
                $kind === 'process'
                    ? (string) __('capell-core::backup.restore_doctor_process_failed', ['exit' => (string) $exitCode, 'reason' => $reason])
                    : (string) __('capell-core::backup.restore_doctor_invalid_json', ['exit' => (string) $exitCode, 'reason' => $reason]),
                $base->withDoctorResult($kind, $reason, $exitCode),
            );
        }

        if ($report['status'] === 'passed' && $process->isSuccessful()) {
            return ['passed', []];
        }

        $failedChecks = $this->failedChecks($report, $connection);

        if ($failedChecks === []) {
            $reason = $this->redact($process->getErrorOutput(), $connection);

            throw new ScratchRestoreFailedException(
                (string) __('capell-core::backup.restore_doctor_process_failed', ['exit' => (string) $exitCode, 'reason' => $reason]),
                $base->withDoctorResult('process', $reason, $exitCode),
            );
        }

        $missingTables = $this->tablesTheBackupLacks($report, $manifest);

        // The database is as it was at the backup. What the newer code misses in it comes with the upgrade.
        if ($missingTables === [] && $this->hasWaitingMigrations($report, $manifest)) {
            // After going back, files of the newer version can be left. Running them would put old code on a new database.
            if ($this->hasVersionsOf($manifest)) {
                return [BackupRestoreResultData::FILES_ARE_WAITING, $failedChecks];
            }

            return [BackupRestoreResultData::CODE_IS_NEWER, array_values(array_filter($failedChecks, static fn (array $check): bool => $check['id'] !== self::MIGRATIONS_CHECK))];
        }

        if ($missingTables !== []) {
            // The doctor would advise a migration or an installation, and neither brings the content back.
            $withoutRemedies = array_map(static fn (array $check): array => [...$check, 'remediation' => null], $failedChecks);

            throw new ScratchRestoreFailedException(
                (string) __('capell-core::backup.restore_tables_missing', ['tables' => implode(', ', $missingTables)]),
                $base->withDoctorResult('checks', '', $exitCode, $withoutRemedies),
            );
        }

        throw new ScratchRestoreFailedException(
            trans_choice('capell-core::backup.restore_doctor_checks_failed', count($failedChecks), ['count' => count($failedChecks)]),
            $base->withDoctorResult('checks', '', $exitCode, $failedChecks),
        );
    }

    /**
     * Whether the application has migrations that the restored database has not run.
     *
     * @param  array<array-key, mixed>  $report
     */
    private function hasWaitingMigrations(array $report, BackupManifestData $manifest): bool
    {
        // A copy that records no migration at all is empty or damaged, not older, and the upgrade cannot build on it.
        if ($this->recordsNoMigration($manifest)) {
            return false;
        }

        $evidence = $this->migrationsEvidence($report);

        // Leftover files of the host's own permission tables have to be deleted, not run.
        return array_diff($this->names($evidence, 'pending_migrations'), $this->names($evidence, 'host_permission_migrations')) !== []
            || $this->names($evidence, 'waiting_for_upgrade') !== [];
    }

    /**
     * Required tables that no waiting migration creates. The upgrade does not bring them back, because their
     * migrations are recorded as run.
     *
     * @param  array<array-key, mixed>  $report
     * @return list<string>
     */
    private function tablesTheBackupLacks(array $report, BackupManifestData $manifest): array
    {
        $evidence = $this->migrationsEvidence($report);
        $missing = $this->names($evidence, 'missing_tables');
        $required = $this->names($evidence, 'required_tables');

        // A copy with none of the tables is empty, not older, although a migration waits for each of them.
        if ($this->recordsNoMigration($manifest) || ($required !== [] && array_diff($required, $missing) === [])) {
            return $missing;
        }

        $created = [];

        foreach ($this->names($evidence, 'pending_migrations') as $migration) {
            if (preg_match('/_create_(.+)_tables?$/', $migration, $matches) === 1) {
                $created[] = $matches[1];
            }
        }

        $externalTables = $this->config->get('capell.database.external_tables', []);
        $externalNames = array_flip(array_filter(is_array($externalTables) ? $externalTables : [], is_string(...)));

        // The report has the names this site uses, and a migration has the plain one.
        return array_values(array_filter(
            $missing,
            static fn (string $table): bool => ! in_array((string) ($externalNames[$table] ?? TableName::base($table)), $created, true),
        ));
    }

    /** Whether the backup says that its database had run no migration. An older manifest does not say. */
    private function recordsNoMigration(BackupManifestData $manifest): bool
    {
        return $manifest->application instanceof BackupApplicationStateData && $manifest->application->migrationHead === null;
    }

    /** Whether the application runs the very versions the backup was made with. An older manifest does not say. */
    private function hasVersionsOf(BackupManifestData $manifest): bool
    {
        if (! $manifest->application instanceof BackupApplicationStateData || $manifest->application->composerLockSha256 === null) {
            return false;
        }

        $running = CaptureBackupApplicationStateAction::run($manifest->connectionName);

        return $running->composerLockSha256 === $manifest->application->composerLockSha256
            && $running->capellPackages === $manifest->application->capellPackages;
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return array<array-key, mixed>
     */
    private function migrationsEvidence(array $report): array
    {
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];

        foreach ($checks as $check) {
            if (is_array($check) && ($check['id'] ?? null) === self::MIGRATIONS_CHECK) {
                return is_array($check['evidence'] ?? null) ? $check['evidence'] : [];
            }
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $evidence
     * @return list<string>
     */
    private function names(array $evidence, string $key): array
    {
        $names = $evidence[$key] ?? null;

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return list<array{id: string, label: string, message: string, remediation: string|null}>
     */
    private function failedChecks(array $report, string $connectionName): array
    {
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        $failed = [];

        foreach ($checks as $check) {
            if (! is_array($check)) {
                continue;
            }

            // A warning does not stop the restored site working, so only failed checks are reported.
            $outcome = $check['outcome'] ?? (($check['passed'] ?? true) === false ? 'failed' : 'passed');

            if ($outcome !== 'failed') {
                continue;
            }

            $remediation = $check['remediation'] ?? null;
            $failed[] = [
                'id' => $this->redact(is_string($check['id'] ?? null) ? $check['id'] : 'unknown', $connectionName),
                'label' => $this->redact(is_string($check['label'] ?? null) ? $check['label'] : 'Unnamed check', $connectionName),
                'message' => $this->redact(is_string($check['message'] ?? null) ? $check['message'] : '', $connectionName),
                'remediation' => is_string($remediation) ? $this->redact($remediation, $connectionName) : null,
            ];
        }

        return $failed;
    }

    /** Redact credentials and bound the length of text taken from a failed child process. */
    private function redact(string $text, string $connectionName): string
    {
        $password = $this->config->get(sprintf('database.connections.%s.password', $connectionName));
        $secrets = is_string($password) && $password !== '' ? [$password] : [];
        $redacted = InstallReportRedactor::redact(trim($text), $secrets);

        return mb_strimwidth(is_string($redacted) ? $redacted : '', 0, 600, '...');
    }

    private function safeRelativePath(string $path): bool
    {
        return self::isSafeRelativePath($path);
    }

    private function samePath(string $left, string $right): bool
    {
        $realLeft = realpath($left);
        $realRight = realpath($right);

        if ($realLeft !== false && $realRight !== false) {
            return $realLeft === $realRight;
        }

        return rtrim(str_replace('\\', '/', $left), '/') === rtrim(str_replace('\\', '/', $right), '/');
    }
}
