<?php

declare(strict_types=1);

use Capell\Core\Actions\Backup\CreateBackupAction;
use Capell\Core\Actions\Backup\RestoreBackupAction;
use Capell\Core\Actions\Backup\SignBackupManifestAction;
use Capell\Core\Contracts\Backup\DatabaseBackupDriver;
use Capell\Core\Data\Backup\BackupRestoreResultData;
use Capell\Core\Exceptions\Backup\ScratchRestoreFailedException;
use Capell\Core\Support\Backup\BackupArtifactStore;
use Capell\Core\Support\Backup\BackupTemporaryFiles;
use Capell\Core\Support\Backup\DatabaseBackupDriverRegistry;
use Capell\Core\Support\Diagnostics\Checks\MigrationsCheck;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Tests\Support\BackupSigningTestKeys;
use Capell\Core\Tests\Support\Stubs\RecordingBackupFilesystem;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToCreateDirectory;

use function Orchestra\Testbench\package_path;

use Symfony\Component\Process\Process;

beforeEach(function (): void {
    BackupSigningTestKeys::configure();
    Storage::fake('backups');
    Storage::fake('media');
    Storage::fake('scratch-media');
    $this->temporaryFilesDirectory = sys_get_temp_dir() . '/capell-restore-temp-' . bin2hex(random_bytes(8));
    app()->instance(BackupTemporaryFiles::class, new BackupTemporaryFiles($this->temporaryFilesDirectory));
    $this->databasePath = sys_get_temp_dir() . '/capell-restore-live-' . bin2hex(random_bytes(6)) . '.sqlite';
    $this->scratchDirectory = sys_get_temp_dir() . '/capell-restore-scratch-' . bin2hex(random_bytes(6));
    $database = new PDO('sqlite:' . $this->databasePath);
    $database->exec('CREATE TABLE examples (value TEXT NOT NULL)');
    $database->exec("INSERT INTO examples (value) VALUES ('original')");
    config([
        'capell-backup.enabled' => true,
        'capell-backup.disk' => 'backups',
        'capell-backup.prefix' => 'capell-backups',
        'capell-backup.connection' => 'backup_test',
        'capell-backup.media_disks' => ['media'],
        'capell-backup.scratch.database_prefix' => 'capell_restore_',
        'capell-backup.scratch.sqlite_directory' => $this->scratchDirectory,
        'database.connections.backup_test' => ['driver' => 'sqlite', 'database' => $this->databasePath],
    ]);
    $this->doctorProcesses = new class implements ProcessFactoryInterface
    {
        /** @var list<list<string>|string> */
        public array $commands = [];

        /** @var list<array<string, string|false>> */
        public array $environments = [];

        /** @var list<string> */
        public array $process = ['/usr/bin/printf', '{"status":"passed","checks":[]}'];

        #[Override]
        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
        {
            $this->commands[] = $command;
            $this->environments[] = $environment ?? [];

            return new Process($this->process);
        }
    };
    app()->instance(ProcessFactoryInterface::class, $this->doctorProcesses);
});

afterEach(function (): void {
    new Filesystem()->deleteDirectory($this->temporaryFilesDirectory);
    if (is_file($this->databasePath)) {
        unlink($this->databasePath);
    }

    foreach (glob($this->scratchDirectory . '/*') ?: [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    if (is_dir($this->scratchDirectory)) {
        rmdir($this->scratchDirectory);
    }
});

it('refuses unsigned snapshots before creating scratch data', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $path = 'capell-backups/' . $manifest->snapshotId . '/manifest.json';
    $payload = Storage::disk('backups')->json($path);
    unset($payload['signature']);
    Storage::disk('backups')->put($path, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test'))
        ->toThrow(RuntimeException::class)
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and($this->doctorProcesses->commands)->toBeEmpty();
});

it('refuses a replaced dump even when its manifest checksum and size are updated', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $path = 'capell-backups/' . $manifest->snapshotId . '/manifest.json';
    $payload = Storage::disk('backups')->json($path);
    new PDO('sqlite:' . $this->databasePath)->exec("UPDATE examples SET value = 'forged'");
    $dump = gzencode(file_get_contents($this->databasePath));
    Storage::disk('backups')->put($manifest->database->path, $dump);
    $payload['database']['bytes'] = strlen($dump);
    $payload['database']['sha256'] = hash('sha256', $dump);
    Storage::disk('backups')->put($path, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test'))
        ->toThrow(RuntimeException::class)
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and($this->doctorProcesses->commands)->toBeEmpty();
});

it('rejects untrusted signature metadata and altered signed fields before restore', function (string $change): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $path = 'capell-backups/' . $manifest->snapshotId . '/manifest.json';
    $payload = Storage::disk('backups')->json($path);

    match ($change) {
        'algorithm' => $payload['signature']['algorithm'] = 'none',
        'key' => $payload['signature']['keyId'] = 'unknown',
        'signature' => $payload['signature']['value'] = base64_encode(str_repeat('x', 64)),
        'encoding' => $payload['signature']['value'] = 'not base64!',
        'connection' => $payload['connection_name'] = 'another_connection',
        'driver' => $payload['database_driver'] = 'mysql',
        'timestamp' => $payload['created_at'] = '2020-01-01T00:00:00+00:00',
        'public key' => config(['capell-backup.signing.public_keys.test-key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))]),
        default => throw new LogicException('Unknown restore alteration case.'),
    };
    Storage::disk('backups')->put($path, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test'))
        ->toThrow(RuntimeException::class, __('capell-core::backup.untrusted_signature'))
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and($this->doctorProcesses->commands)->toBeEmpty();
})->with(['algorithm', 'key', 'signature', 'encoding', 'connection', 'driver', 'timestamp', 'public key']);

it('restores with a retained verification key after rotating and removing the signing secret', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    config(['capell-backup.signing.key_id' => 'next-key', 'capell-backup.signing.secret_key' => null]);

    $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test');

    expect(backupRestoredValue($result->database))->toBe('original');
});

it('restores a verified snapshot only into scratch database and media targets', function (): void {
    Storage::disk('media')->put('images/example.txt', 'original-media');
    $manifest = CreateBackupAction::run();
    new PDO('sqlite:' . $this->databasePath)->exec("UPDATE examples SET value = 'changed-live'");

    $result = RestoreBackupAction::run(
        snapshotId: $manifest->snapshotId,
        scratchDatabase: 'capell_restore_test',
        mediaDisk: 'scratch-media',
        mediaPrefix: 'restore-test',
    );

    expect(backupRestoredValue($result->database))->toBe('original')
        ->and(backupRestoredValue($this->databasePath))->toBe('changed-live')
        ->and(Storage::disk('scratch-media')->get('restore-test/images/example.txt'))->toBe('original-media')
        ->and($result->mediaFiles)->toBe(1)
        ->and($result->doctorStatus)->toBe('passed')
        ->and($this->doctorProcesses->commands[0])->toContain(
            '--connection=backup_test',
            '--database=' . $result->database,
        )
        ->and($this->doctorProcesses->environments[0])->toBe([
            'APP_CONFIG_CACHE' => false,
            'APP_PACKAGES_CACHE' => false,
            'APP_SERVICES_CACHE' => false,
            'APP_ROUTES_CACHE' => false,
            'APP_EVENTS_CACHE' => false,
            'TESTBENCH_WORKING_PATH' => package_path(),
        ]);
});

it('rejects unsafe or live restore targets and non-empty media prefixes', function (): void {
    Storage::disk('media')->put('images/example.txt', 'original-media');
    $manifest = CreateBackupAction::run();

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, '../live', 'scratch-media', 'restore-test'))
        ->toThrow(InvalidArgumentException::class, 'safe scratch database')
        ->and(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'media', 'restore-test'))
        ->toThrow(InvalidArgumentException::class, 'different from every live media disk');

    Storage::disk('scratch-media')->put('restore-test/existing.txt', 'occupied');

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restore-test'))
        ->toThrow(InvalidArgumentException::class, 'must be empty');
});

it('rejects a currently configured live media disk absent from an older snapshot', function (): void {
    Storage::fake('current-media');
    Storage::disk('media')->put('archived.txt', 'snapshot-media');
    $manifest = CreateBackupAction::run();
    Storage::disk('current-media')->put('live.txt', 'keep');
    config(['capell-backup.media_disks' => ['current-media']]);

    expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'current-media', 'restored'))
        ->toThrow(InvalidArgumentException::class, 'different from every live media disk')
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and(Storage::disk('current-media')->allFiles())->toBe(['live.txt'])
        ->and(Storage::disk('current-media')->get('live.txt'))->toBe('keep');
});

it('rejects checksum failures before creating a scratch database', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    Storage::disk('backups')->put($manifest->database->path, 'corrupt');

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test'))
        ->toThrow(RuntimeException::class, 'failed integrity verification')
        ->and(is_dir($this->scratchDirectory))->toBeFalse();
});

it('preserves the source disk for same-path files in multi-disk snapshots', function (): void {
    Storage::fake('second-media');
    config(['capell-backup.media_disks' => ['media', 'second-media']]);
    Storage::disk('media')->put('same.txt', 'first-file');
    Storage::disk('second-media')->put('same.txt', 'second-file');
    $manifest = CreateBackupAction::run();

    $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored');

    expect($result->mediaFiles)->toBe(2)
        ->and(Storage::disk('scratch-media')->allFiles('restored'))->toHaveCount(2);

    foreach ($manifest->media as $artifact) {
        $contents = Storage::disk('scratch-media')->get('restored/' . $artifact->sourceDisk . '/' . $artifact->sourcePath);
        expect($contents)->toBeString();
        throw_unless(is_string($contents), RuntimeException::class, 'Restored media is missing.');
        expect(hash('sha256', $contents))->toBe($artifact->sha256);
    }
});

it('rejects colliding or unsafe media mappings before creating scratch data', function (string $sourcePath): void {
    Storage::disk('media')->put('same.txt', 'original');
    $manifest = CreateBackupAction::run();
    $duplicate = clone $manifest->media[0];
    $duplicate->sourcePath = $sourcePath;
    $manifest->media[] = $duplicate;
    resolve(BackupArtifactStore::class)->putManifest($manifest->snapshotId, SignBackupManifestAction::run($manifest->toArray()));

    expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored'))
        ->toThrow(RuntimeException::class)
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and(Storage::disk('scratch-media')->allFiles())->toBeEmpty();
})->with(['same.txt', 'same.txt/child.txt', '../unsafe.txt', 'same.txt\\child.txt']);

it('rejects unicode-equivalent media destinations before creating scratch data', function (string $sourcePath): void {
    Storage::disk('media')->put('café.txt', 'original');
    $manifest = CreateBackupAction::run();
    $duplicate = clone $manifest->media[0];
    $duplicate->sourcePath = $sourcePath;
    $manifest->media[] = $duplicate;
    resolve(BackupArtifactStore::class)->putManifest($manifest->snapshotId, SignBackupManifestAction::run($manifest->toArray()));

    expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored'))
        ->toThrow(RuntimeException::class, __('capell-core::backup.destinations_collide'))
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and(Storage::disk('scratch-media')->allFiles())->toBeEmpty();
})->with(['CAFÉ.txt', "cafe\u{0301}.txt", 'CAFÉ.txt/child.txt']);

it('rejects media prefixes beneath an existing file before creating scratch data', function (): void {
    Storage::disk('media')->put('original.txt', 'original');
    Storage::disk('scratch-media')->put('occupied', 'keep');
    $manifest = CreateBackupAction::run();

    expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'occupied/nested/restored'))
        ->toThrow(InvalidArgumentException::class)
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and(Storage::disk('scratch-media')->allFiles())->toBe(['occupied'])
        ->and(Storage::disk('scratch-media')->get('occupied'))->toBe('keep');
});

it('rejects media prefixes through a symlink outside the scratch disk before creating scratch data', function (): void {
    Storage::disk('media')->put('original.txt', 'original');
    $manifest = CreateBackupAction::run();
    $outsideDirectory = sys_get_temp_dir() . '/capell-restore-outside-' . bin2hex(random_bytes(8));
    mkdir($outsideDirectory, 0755, true);
    file_put_contents($outsideDirectory . '/live.txt', 'keep');
    $link = Storage::disk('scratch-media')->path('linked');
    symlink($outsideDirectory, $link);

    try {
        expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'linked/restored'))
            ->toThrow(InvalidArgumentException::class, __('capell-core::backup.destinations_collide'))
            ->and(is_dir($this->scratchDirectory))->toBeFalse()
            ->and(file_exists($outsideDirectory . '/restored/original.txt'))->toBeFalse()
            ->and(file_get_contents($outsideDirectory . '/live.txt'))->toBe('keep');
    } finally {
        DIRECTORY_SEPARATOR === '\\' ? rmdir($link) : unlink($link);
        new Filesystem()->deleteDirectory($outsideDirectory);
    }
});

it('rejects a restore target symlink introduced after preflight when links are skipped', function (): void {
    Storage::fake('scratch-media', ['links' => 'skip']);
    Storage::disk('media')->put('original.txt', 'snapshot media');
    $manifest = CreateBackupAction::run();
    $outsideDirectory = sys_get_temp_dir() . '/capell-restore-outside-' . bin2hex(random_bytes(8));
    $outsideFile = $outsideDirectory . '/live.txt';
    $link = Storage::disk('scratch-media')->path('restored/original.txt');
    mkdir($outsideDirectory, 0755, true);
    file_put_contents($outsideFile, 'keep');
    $driver = resolve(DatabaseBackupDriverRegistry::class)->for('sqlite');
    app()->instance(DatabaseBackupDriverRegistry::class, new DatabaseBackupDriverRegistry([
        new readonly class($driver, $link, $outsideFile) implements DatabaseBackupDriver
        {
            public function __construct(
                private DatabaseBackupDriver $driver,
                private string $link,
                private string $outsideFile,
            ) {}

            public function supportedDrivers(): array
            {
                return $this->driver->supportedDrivers();
            }

            public function create(string $connectionName, string $destinationPath): void
            {
                $this->driver->create($connectionName, $destinationPath);
            }

            public function restore(string $connectionName, string $sourcePath, string $scratchDatabase): string
            {
                $database = $this->driver->restore($connectionName, $sourcePath, $scratchDatabase);

                throw_unless(mkdir(dirname($this->link), 0755, true), RuntimeException::class, 'Unable to create the injected restore prefix.');
                throw_unless(symlink($this->outsideFile, $this->link), RuntimeException::class, 'Unable to create the injected restore symlink.');

                return $database;
            }
        },
    ]));

    try {
        $previous = scratchRestorePrevious(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored'));

        expect($previous)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($previous?->getMessage())->toBe(__('capell-core::backup.destinations_collide'))
            ->and(file_get_contents($outsideFile))->toBe('keep');
    } finally {
        if (is_link($link)) {
            unlink($link);
        }

        if (is_dir(dirname($link))) {
            rmdir(dirname($link));
        }

        new Filesystem()->deleteDirectory($outsideDirectory);
    }
});

it('restores ordinary colons while rejecting drive stream and traversal source paths', function (string $sourcePath, bool $safe): void {
    Storage::disk('media')->put($safe ? $sourcePath : 'original.txt', 'preserved report');
    $manifest = CreateBackupAction::run();
    $manifest->media[0]->sourcePath = $sourcePath;
    resolve(BackupArtifactStore::class)->putManifest($manifest->snapshotId, SignBackupManifestAction::run($manifest->toArray()));

    if ($safe) {
        $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored');

        expect($result->mediaFiles)->toBe(1)
            ->and(Storage::disk('scratch-media')->get('restored/' . $sourcePath))->toBe('preserved report');

        return;
    }

    expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored'))
        ->toThrow(RuntimeException::class)
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and(Storage::disk('scratch-media')->allFiles())->toBeEmpty();
})->with([
    ['report 10:30.pdf', true],
    ['2026-09-23T10:30:00Z/report.pdf', true],
    ['C:/x', false],
    ['C:\\x', false],
    ['C:x', false],
    ['../x', false],
    ['/absolute.txt', false],
    ['report.pdf::$DATA', false],
    ['report.pdf:stream:$DATA', false],
]);

it('bounds restore media scratch usage and cleans completed transfers on failures', function (?string $failure): void {
    foreach (range(1, 12) as $index) {
        Storage::disk('media')->put(sprintf('%02d.txt', $index), str_repeat('x', 128));
    }

    $manifest = CreateBackupAction::run();
    $source = new RecordingBackupFilesystem(Storage::disk('backups'));
    $destination = new RecordingBackupFilesystem(Storage::disk('scratch-media'));
    Storage::set('backups', $source);
    Storage::set('scratch-media', $destination);
    // Integrity preflight reads database + 12 media, then the database download.
    $source->failReadAt = $failure === 'read' ? 17 : null;
    $source->corruptReadAt = $failure === 'checksum' ? 17 : null;

    $destination->failWriteAt = $failure === 'write' ? 3 : null;

    if ($failure === null) {
        $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored');
        expect($result->mediaFiles)->toBe(12);
    } else {
        expect(fn (): BackupRestoreResultData => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', 'scratch-media', 'restored'))
            ->toThrow(RuntimeException::class);
    }

    expect($destination->peakMediaBytes)->toBe(128)
        ->and(glob($this->temporaryFilesDirectory . '/*'))->toBe([])
        ->and(array_filter($destination->temporaryPaths, is_file(...)))->toBeEmpty();
})->with([null, 'read', 'write', 'checksum']);

it('cleans real local scratch files after a restore write failure and succeeds on retry', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Root ignores the directory permissions used to induce the real filesystem failure.');
    }

    $root = sys_get_temp_dir() . '/capell-restore-local-' . bin2hex(random_bytes(8));
    $scratchMediaRoot = $root . '/scratch-media';
    mkdir($scratchMediaRoot, 0700, true);
    config(['filesystems.disks.scratch-media' => ['driver' => 'local', 'root' => $scratchMediaRoot]]);
    Storage::forgetDisk('scratch-media');
    Storage::disk('media')->put('images/example.txt', 'real-media');
    $manifest = CreateBackupAction::run();

    try {
        chmod($scratchMediaRoot, 0500);

        expect(scratchRestorePrevious(fn (): BackupRestoreResultData => RestoreBackupAction::run(
            $manifest->snapshotId,
            'capell_restore_failed',
            'scratch-media',
            'restored',
        )))->toBeInstanceOf(UnableToCreateDirectory::class)
            ->and(glob($this->temporaryFilesDirectory . '/*'))->toBe([]);

        chmod($scratchMediaRoot, 0700);
        $result = RestoreBackupAction::run(
            $manifest->snapshotId,
            'capell_restore_retry',
            'scratch-media',
            'restored',
        );

        expect($result->mediaFiles)->toBe(1)
            ->and(Storage::disk('scratch-media')->get('restored/images/example.txt'))->toBe('real-media')
            ->and(glob($this->temporaryFilesDirectory . '/*'))->toBe([]);
    } finally {
        chmod($scratchMediaRoot, 0700);
        new Filesystem()->deleteDirectory($root);
    }
});

function backupRestoredValue(string $databasePath): string
{
    $statement = new PDO('sqlite:' . $databasePath)->query('SELECT value FROM examples');

    throw_if($statement === false, RuntimeException::class, 'Unable to read the restored backup fixture.');

    $value = $statement->fetchColumn();

    return is_string($value) ? $value : throw new RuntimeException('Restored backup fixture value is missing.');
}

it('rejects NTFS stream and trailing-dot names only when restoring on Windows', function (string $path, bool $safeOnPosix, bool $safeOnWindows): void {
    expect(RestoreBackupAction::isSafeRelativePath($path, 'Linux'))->toBe($safeOnPosix)
        ->and(RestoreBackupAction::isSafeRelativePath($path, 'Darwin'))->toBe($safeOnPosix)
        ->and(RestoreBackupAction::isSafeRelativePath($path, 'Windows'))->toBe($safeOnWindows);
})->with([
    'untyped stream' => ['images/logo.png:payload', true, false],
    'typed stream' => ['images/logo.png::$DATA', false, false],
    'colon in name' => ['report 10:30.pdf', true, false],
    'trailing dot' => ['images/logo.', true, false],
    'trailing space' => ['images/logo ', true, false],
    'drive path' => ['C:/Windows/x', false, false],
    'traversal' => ['../x', false, false],
    'plain file' => ['images/logo.png', true, true],
]);

function failedDoctorReport(): string
{
    return json_encode([
        'status' => 'failed',
        'checks' => [
            ['id' => 'database.migrations', 'severity' => 'critical', 'label' => 'Migrations', 'passed' => false, 'message' => 'Two migrations are pending.', 'remediation' => 'Run php artisan migrate against the scratch database.', 'evidence' => []],
            ['id' => 'cache.store', 'severity' => 'critical', 'label' => 'Cache', 'passed' => true, 'message' => 'Cache works.', 'remediation' => null, 'evidence' => []],
        ],
    ], JSON_THROW_ON_ERROR);
}

it('reports the failed doctor checks with their remedy and keeps the scratch database', function (): void {
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', failedDoctorReport()];

    try {
        RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_checks');
        $this->fail('Expected the doctor failure to be reported.');
    } catch (ScratchRestoreFailedException $scratchRestoreFailedException) {
        expect($scratchRestoreFailedException->failure->doctorFailure)->toBe('checks')
            ->and($scratchRestoreFailedException->failure->failedChecks)->toHaveCount(1)
            ->and($scratchRestoreFailedException->failure->failedChecks[0]['id'])->toBe('database.migrations')
            ->and($scratchRestoreFailedException->failure->failedChecks[0]['remediation'])->toContain('migrate')
            ->and($scratchRestoreFailedException->failure->database)->toEndWith('capell_restore_checks.sqlite')
            ->and($scratchRestoreFailedException->failure->database)->toBeFile();
    }
});

it('distinguishes a doctor process failure from invalid doctor output and redacts secrets', function (): void {
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/bin/sh', '-c', 'echo "SQLSTATE connection refused password=hunter2 mysql://admin:hunter2@db/x" >&2; exit 3'];

    try {
        RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_process');
        $this->fail('Expected the process failure to be reported.');
    } catch (ScratchRestoreFailedException $scratchRestoreFailedException) {
        expect($scratchRestoreFailedException->failure->doctorFailure)->toBe('process')
            ->and($scratchRestoreFailedException->failure->exitCode)->toBe(3)
            ->and($scratchRestoreFailedException->failure->reason)->toContain('connection refused')
            ->and($scratchRestoreFailedException->failure->reason)->not->toContain('hunter2')
            ->and($scratchRestoreFailedException->getMessage())->not->toContain('hunter2');
    }

    $this->doctorProcesses->process = ['/usr/bin/printf', 'PHP Fatal error: not json'];

    try {
        RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_json');
        $this->fail('Expected the invalid output to be reported.');
    } catch (ScratchRestoreFailedException $scratchRestoreFailedException) {
        expect($scratchRestoreFailedException->failure->doctorFailure)->toBe('invalid_json')
            ->and($scratchRestoreFailedException->failure->reason)->toContain('not json');
    }
});

it('names the partially populated scratch targets when media restore fails part way', function (): void {
    foreach (range(1, 5) as $index) {
        Storage::disk('media')->put(sprintf('%02d.txt', $index), str_repeat('x', 64));
    }

    $manifest = CreateBackupAction::run();
    $destination = new RecordingBackupFilesystem(Storage::disk('scratch-media'));
    Storage::set('scratch-media', $destination);
    $destination->failWriteAt = 3;

    try {
        RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_partial', 'scratch-media', 'restored');
        $this->fail('Expected the media failure to be reported.');
    } catch (ScratchRestoreFailedException $scratchRestoreFailedException) {
        expect($scratchRestoreFailedException->failure->stage->value)->toBe('media')
            ->and($scratchRestoreFailedException->failure->database)->toEndWith('capell_restore_partial.sqlite')
            ->and($scratchRestoreFailedException->failure->database)->toBeFile()
            ->and($scratchRestoreFailedException->failure->mediaDisk)->toBe('scratch-media')
            ->and($scratchRestoreFailedException->failure->mediaPrefix)->toBe('restored')
            ->and($scratchRestoreFailedException->failure->mediaFilesRestored)->toBe(2)
            ->and($scratchRestoreFailedException->failure->mediaFilesExpected)->toBe(5)
            ->and($scratchRestoreFailedException->getPrevious())->not->toBeNull();
    }

    expect($this->doctorProcesses->commands)->toBeEmpty()
        ->and(backupRestoredValue($this->databasePath))->toBe('original');
});

/** What the doctor really reports when the installed code has a migration that the restored database has not run. */
function doctorReportWithPendingMigration(bool $withAnotherFailure = false): string
{
    $directory = storage_path('framework/testing/newer-code-' . uniqid());
    File::ensureDirectoryExists($directory . '/migrations');
    File::put($directory . '/migrations/2099_01_01_000000_create_newer_table.php', '<?php');
    $original = database_path();
    app()->useDatabasePath($directory);

    try {
        $check = resolve(MigrationsCheck::class)->check()->toArray();
    } finally {
        app()->useDatabasePath($original);
        File::deleteDirectory($directory);
    }

    return json_encode(['status' => 'failed', 'checks' => [
        $check,
        ...($withAnotherFailure ? [['id' => 'core.theme', 'label' => 'Theme', 'passed' => false, 'message' => 'A column is missing.', 'remediation' => null, 'evidence' => []]] : []),
    ]], JSON_THROW_ON_ERROR);
}

function recordMigrationInBackupSource(): void
{
    DB::connection('backup_test')->statement('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
    DB::connection('backup_test')->table('migrations')->insert(['migration' => '2026_01_01_000000_first', 'batch' => 1]);
}

it('says that the data is back and what comes next when the installed code is newer than the backup', function (bool $withAnotherFailure): void {
    recordMigrationInBackupSource();
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/bin/sh', '-c', 'printf %s "$1"; exit 1', 'sh', doctorReportWithPendingMigration($withAnotherFailure)];

    $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_older']);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('The data is back', 'capell_restore_older', 'newer than this backup', 'php artisan capell:upgrade', 'composer install')
        ->and($output)->toContain('php artisan down', 'php artisan config:clear', 'it stops there again', 'php artisan up')
        ->and($output)->toContain('DB_DATABASE=' . $this->scratchDirectory . '/capell_restore_older.sqlite')
        ->and($output)->not->toContain('ERROR')
        ->and($output)->not->toContain('failed')
        ->and($output)->not->toContain('Retry')
        ->and(str_contains($output, 'A column is missing'))->toBe($withAnotherFailure)
        ->and(backupRestoredValue($this->scratchDirectory . '/capell_restore_older.sqlite'))->toBe('original');
})->with([
    'only the migrations' => false,
    'and a check that needs them' => true,
]);

it('fails when the backup itself is not whole although migrations are waiting', function (bool $recordsMigrations, array $missingTables, string $expected): void {
    if ($recordsMigrations) {
        recordMigrationInBackupSource();
    }

    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', json_encode(['status' => 'failed', 'checks' => [
        ['id' => 'core.migrations', 'label' => 'Migrations', 'passed' => false, 'message' => 'One has not run', 'remediation' => null, 'evidence' => [
            'pending_migrations' => ['2099_01_01_000000_create_newer_table'],
            'missing_tables' => $missingTables,
        ]],
    ]], JSON_THROW_ON_ERROR)];

    $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_not_whole']);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exitCode)->toBe(1)
        ->and($output)->toContain($expected)
        ->and($output)->not->toContain('The data is back');
})->with([
    'a table is missing that the waiting migration does not create' => [true, ['newer', 'pages'], 'lacks tables that Capell needs: pages.'],
    'no migration is recorded' => [false, [], 'One has not run'],
]);

/** @param array<string, list<string>> $evidence */
function doctorReportWithMigrationsEvidence(array $evidence): string
{
    return json_encode(['status' => 'failed', 'checks' => [
        ['id' => 'core.migrations', 'label' => 'Migrations', 'passed' => false, 'message' => 'One has not run', 'remediation' => 'Run php artisan migrate.', 'evidence' => $evidence],
    ]], JSON_THROW_ON_ERROR);
}

it('fails and names the tables when the copy is empty, also when the backup does not say which migrations it had', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $path = 'capell-backups/' . $manifest->snapshotId . '/manifest.json';
    $payload = Storage::disk('backups')->json($path);
    unset($payload['application'], $payload['signature']);
    $payload['format_version'] = 1;
    Storage::disk('backups')->put($path, json_encode(SignBackupManifestAction::run($payload), JSON_THROW_ON_ERROR));
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', doctorReportWithMigrationsEvidence([
        'pending_migrations' => ['2026_05_10_190832_05_create_sites_table', '2026_05_10_190832_12_create_pages_table'],
        'missing_tables' => ['sites', 'pages'],
        'required_tables' => ['sites', 'pages'],
    ])];

    $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_empty']);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('lacks tables that Capell needs: sites, pages.')
        ->and($output)->not->toContain('The data is back')
        ->and($output)->not->toContain('php artisan migrate');
});

it('is not misled by a waiting migration for a table with a similar name', function (): void {
    recordMigrationInBackupSource();
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', doctorReportWithMigrationsEvidence([
        'pending_migrations' => ['2026_06_26_000002_create_snapshots_table'],
        'missing_tables' => ['layout_content_snapshots', 'snapshots'],
        'required_tables' => ['sites', 'layout_content_snapshots', 'snapshots'],
    ])];

    $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_similar']);
    $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('lacks tables that Capell needs: layout_content_snapshots.');
});

it('accepts a whole older copy when the site gives the waiting tables names of its own', function (): void {
    recordMigrationInBackupSource();
    config([
        'capell.database.table_prefix' => 'cms_',
        'capell.database.table_aliases' => ['page_revisions' => 'history'],
        'capell.database.external_tables.stored_events' => 'recorded',
    ]);
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', doctorReportWithMigrationsEvidence([
        'pending_migrations' => ['2026_06_26_000001_create_stored_events_table', '2026_06_26_000003_create_page_workflow_states_table', '2026_06_26_000004_create_page_revisions_table'],
        'missing_tables' => ['cms_page_workflow_states', 'history', 'recorded'],
        'required_tables' => ['cms_sites', 'cms_page_workflow_states', 'history', 'recorded'],
    ])];

    expect(Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_named']))->toBe(0)
        ->and(Artisan::output())->toContain('The data is back');
});

it('warns against the upgrade when the versions are those of the backup and newer migration files are left', function (): void {
    recordMigrationInBackupSource();
    $lock = base_path('composer.lock');
    $originalLock = is_file($lock) ? file_get_contents($lock) : null;

    try {
        file_put_contents($lock, '{"packages": []}');
        $manifest = CreateBackupAction::run();
        $this->doctorProcesses->process = ['/bin/sh', '-c', 'printf %s "$1"; exit 1', 'sh', doctorReportWithPendingMigration()];

        $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_same']);
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());
    } finally {
        $originalLock === null ? @unlink($lock) : file_put_contents($lock, $originalLock);
    }

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('The data is back', 'do not run capell:upgrade', 'core.migrations', 'DB_DATABASE=')
        ->and($output)->not->toContain('newer than this backup');
});

it('still fails when tables are missing that no waiting migration explains', function (): void {
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', json_encode(['status' => 'failed', 'checks' => [
        ['id' => 'core.migrations', 'label' => 'Migrations', 'passed' => false, 'message' => 'Missing: sites.', 'remediation' => null, 'evidence' => ['pending_migrations' => [], 'missing_tables' => ['sites']]],
    ]], JSON_THROW_ON_ERROR)];

    expect(Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_missing']))->toBe(1)
        ->and(Artisan::output())->toContain('Missing: sites');
});

it('prints the failed check, the retained scratch targets and a safe retry on the restore command', function (): void {
    $manifest = CreateBackupAction::run();
    $this->doctorProcesses->process = ['/usr/bin/printf', '%s', failedDoctorReport()];

    $exitCode = Artisan::call('capell:backup:restore', ['snapshot' => $manifest->snapshotId, 'scratch-database' => 'capell_restore_cmd']);
    $output = preg_replace('/\s+/', ' ', Artisan::output());

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Migrations', 'database.migrations', 'Run php artisan migrate against the scratch database', 'capell_restore_cmd');

    expect(glob($this->scratchDirectory . '/capell_restore_cmd.sqlite'))->toHaveCount(1);
});

it('records the application state in a version 2 manifest without the key itself', function (): void {
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
    DB::connection('backup_test')->statement('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
    DB::connection('backup_test')->table('migrations')->insert([['migration' => '2026_01_01_000000_first', 'batch' => 1], ['migration' => '2026_02_01_000000_second', 'batch' => 2]]);

    $manifest = CreateBackupAction::run(databaseOnly: true);
    $stored = Storage::disk('backups')->get('capell-backups/' . $manifest->snapshotId . '/manifest.json');
    $application = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR)['application'];

    expect($manifest->formatVersion)->toBe(2)
        ->and($application['migration_head'])->toBe(['name' => '2026_02_01_000000_second', 'batch' => 2])
        ->and($application['app_key_fingerprint'])->toBe(substr(hash('sha256', (string) config('app.key')), 0, 16))
        ->and($application)->toHaveKeys(['composer_lock_sha256', 'capell_packages', 'extensions'])
        ->and($stored)->not->toContain(base64_encode(str_repeat('k', 32)));
});

it('lists how the running application differs from the snapshot and still restores', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $lock = base_path('composer.lock');
    $originalLock = is_file($lock) ? file_get_contents($lock) : null;
    DB::connection('backup_test')->statement('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT, batch INTEGER)');
    DB::connection('backup_test')->table('migrations')->insert(['migration' => '2099_01_01_000000_later', 'batch' => 9]);

    try {
        file_put_contents($lock, '{"packages": []}');

        $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test');
    } finally {
        $originalLock === null ? @unlink($lock) : file_put_contents($lock, $originalLock);
    }

    expect($result->doctorStatus)->toBe('passed')
        ->and(implode("\n", $result->applicationDifferences))
        ->toContain('composer.lock')
        ->toContain('2099_01_01_000000_later');
});

it('refuses a snapshot taken with a different app key unless told to accept it', function (): void {
    config(['app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
    $manifest = CreateBackupAction::run(databaseOnly: true);
    config(['app.key' => 'base64:' . base64_encode(str_repeat('b', 32))]);

    expect(fn () => RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test'))
        ->toThrow(RuntimeException::class, __('capell-core::backup.state_key_differs'))
        ->and(is_dir($this->scratchDirectory))->toBeFalse()
        ->and($this->doctorProcesses->commands)->toBeEmpty();

    $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test', acceptKeyMismatch: true);

    expect($result->doctorStatus)->toBe('passed');
});

it('accepts a snapshot taken with a key that is now listed as a previous key', function (): void {
    $oldKey = 'base64:' . base64_encode(str_repeat('a', 32));
    config(['app.key' => $oldKey]);
    $manifest = CreateBackupAction::run(databaseOnly: true);
    config(['app.key' => 'base64:' . base64_encode(str_repeat('b', 32)), 'app.previous_keys' => [$oldKey]]);

    $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test');

    expect($result->doctorStatus)->toBe('passed');
});

it('restores a version 1 snapshot that records no application state as before', function (): void {
    $manifest = CreateBackupAction::run(databaseOnly: true);
    $path = 'capell-backups/' . $manifest->snapshotId . '/manifest.json';
    $payload = Storage::disk('backups')->json($path);
    unset($payload['application'], $payload['signature']);
    $payload['format_version'] = 1;
    Storage::disk('backups')->put($path, json_encode(SignBackupManifestAction::run($payload), JSON_THROW_ON_ERROR));
    config(['app.key' => 'base64:' . base64_encode(str_repeat('z', 32))]);

    $result = RestoreBackupAction::run($manifest->snapshotId, 'capell_restore_test');

    expect($result->doctorStatus)->toBe('passed')
        ->and($result->applicationDifferences)->toBe([]);
});

/** The underlying error of a scratch restore that failed after the database was restored. */
function scratchRestorePrevious(Closure $restore): ?Throwable
{
    try {
        $restore();
    } catch (ScratchRestoreFailedException $scratchRestoreFailedException) {
        return $scratchRestoreFailedException->getPrevious();
    }

    return null;
}
