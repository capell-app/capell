<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Backup;

use Capell\Core\Data\Backup\BackupApplicationStateData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The application state a snapshot of `$connectionName` belongs to. A table the database does not have
 * (an install without extensions, a test database) reads as empty rather than failing the backup.
 *
 * @method static BackupApplicationStateData run(string $connectionName)
 */
final class CaptureBackupApplicationStateAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly Repository $config,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    public static function fingerprint(string $key): string
    {
        return substr(hash('sha256', $key), 0, 16);
    }

    public function handle(string $connectionName): BackupApplicationStateData
    {
        return new BackupApplicationStateData(
            composerLockSha256: $this->composerLockHash(),
            capellPackages: $this->capellPackages(),
            extensions: $this->enabledExtensions($connectionName),
            migrationHead: $this->migrationHead($connectionName),
            appKeyFingerprint: $this->keyFingerprint(),
        );
    }

    /**
     * The fingerprints of every key this application can decrypt with: the current key and any in
     * APP_PREVIOUS_KEYS, so a snapshot taken before a normal key rotation is not refused.
     *
     * @return list<string>
     */
    public function decryptableKeyFingerprints(): array
    {
        $keys = [$this->config->get('app.key'), ...(array) $this->config->get('app.previous_keys', [])];

        return array_values(array_map(self::fingerprint(...), array_filter($keys, static fn (mixed $key): bool => is_string($key) && $key !== '')));
    }

    private function composerLockHash(): ?string
    {
        $hash = is_file(base_path('composer.lock')) ? hash_file('sha256', base_path('composer.lock')) : false;

        return is_string($hash) ? $hash : null;
    }

    /** @return array<string, string> */
    private function capellPackages(): array
    {
        $packages = [];

        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if (str_starts_with($name, 'capell-app/')) {
                $packages[$name] = (string) (InstalledVersions::getPrettyVersion($name) ?? 'unknown');
            }
        }

        ksort($packages);

        return $packages;
    }

    /** @return array<string, string> */
    private function enabledExtensions(string $connectionName): array
    {
        try {
            $rows = $this->connections->connection($connectionName)->table(new CapellExtension()->getTable())
                ->where('status', ExtensionStatusEnum::Enabled->value)
                ->get(['composer_name', 'version']);
        } catch (Throwable) {
            return [];
        }

        $extensions = [];

        foreach ($rows as $row) {
            $extensions[(string) $row->composer_name] = (string) ($row->version ?? 'unknown');
        }

        ksort($extensions);

        return $extensions;
    }

    /** @return array{name: string, batch: int}|null */
    private function migrationHead(string $connectionName): ?array
    {
        try {
            $row = $this->connections->connection($connectionName)->table($this->migrationsTable())->orderByDesc('id')->first(['migration', 'batch']);
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : ['name' => (string) $row->migration, 'batch' => (int) $row->batch];
    }

    private function migrationsTable(): string
    {
        $migrations = $this->config->get('database.migrations');
        $table = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : ($migrations ?? 'migrations');

        return is_string($table) && $table !== '' ? $table : 'migrations';
    }

    /** Enough of a hash to tell two keys apart, and too little to help anyone recover one. */
    private function keyFingerprint(): ?string
    {
        $key = $this->config->get('app.key');

        return is_string($key) && $key !== '' ? self::fingerprint($key) : null;
    }
}
