<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Backup;

use Capell\Core\Data\Backup\BackupApplicationStateData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says in words how the running application differs from the one a snapshot was taken on.
 *
 * @method static list<string> run(BackupApplicationStateData $snapshot, BackupApplicationStateData $running)
 */
final class CompareBackupApplicationStateAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> */
    public function handle(BackupApplicationStateData $snapshot, BackupApplicationStateData $running): array
    {
        $differences = [];

        if ($snapshot->composerLockSha256 !== $running->composerLockSha256) {
            $differences[] = (string) __('capell-core::backup.state_lock_differs');
        }

        foreach ($this->mapDifferences($snapshot->capellPackages, $running->capellPackages) as $line) {
            $differences[] = (string) __('capell-core::backup.state_package_differs', ['change' => $line]);
        }

        foreach ($this->mapDifferences($snapshot->extensions, $running->extensions) as $line) {
            $differences[] = (string) __('capell-core::backup.state_extension_differs', ['change' => $line]);
        }

        if ($snapshot->migrationHead !== $running->migrationHead) {
            $differences[] = (string) __('capell-core::backup.state_migration_differs', [
                'snapshot' => $this->describeHead($snapshot->migrationHead),
                'running' => $this->describeHead($running->migrationHead),
            ]);
        }

        return $differences;
    }

    /** @param  array{name: string, batch: int}|null  $head */
    private function describeHead(?array $head): string
    {
        return $head === null ? '-' : sprintf('%s (batch %d)', $head['name'], $head['batch']);
    }

    /**
     * @param  array<string, string>  $snapshot
     * @param  array<string, string>  $running
     * @return list<string>
     */
    private function mapDifferences(array $snapshot, array $running): array
    {
        $lines = [];

        foreach (array_unique([...array_keys($snapshot), ...array_keys($running)]) as $name) {
            if (($snapshot[$name] ?? null) !== ($running[$name] ?? null)) {
                $lines[] = sprintf('%s %s -> %s', $name, $snapshot[$name] ?? 'absent', $running[$name] ?? 'absent');
            }
        }

        return $lines;
    }
}
