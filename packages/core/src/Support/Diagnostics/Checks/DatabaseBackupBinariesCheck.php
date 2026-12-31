<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Filesystem\HostPathProbe;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Confirms the backup binaries exist for the ACTIVE database connection.
 *
 * Backups fail at the moment you need them most, so this checks up front rather
 * than leaving the operator to discover it during an incident. SQLite needs no
 * external binary, so only MySQL/MariaDB and PostgreSQL are checked.
 */
final class DatabaseBackupBinariesCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.backup.database-binaries';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = (string) __('capell-core::doctor.backup_binaries.label');

        if (config('capell-backup.enabled', false) !== true) {
            return new DoctorCheckResultData($label, true, (string) __('capell-core::doctor.backup_binaries.disabled'), severity: $this->severity());
        }

        $connectionName = (string) config('capell-backup.connection') ?: (string) config('database.default');
        $driver = (string) config(sprintf('database.connections.%s.driver', $connectionName));

        $required = match ($driver) {
            'mysql', 'mariadb' => ['capell-backup.binaries.mysqldump' => 'mysqldump', 'capell-backup.binaries.mysql' => 'mysql'],
            'pgsql' => ['capell-backup.binaries.pg_dump' => 'pg_dump', 'capell-backup.binaries.psql' => 'psql'],
            default => [],
        };

        if ($required === []) {
            return new DoctorCheckResultData(
                $label,
                true,
                (string) __('capell-core::doctor.backup_binaries.not_needed', ['connection' => $connectionName, 'driver' => $driver !== '' ? $driver : 'unknown']),
                severity: $this->severity(),
            );
        }

        $finder = new ExecutableFinder;
        $missing = [];
        $evidence = ['connection' => $connectionName, 'driver' => $driver];

        foreach ($required as $configKey => $default) {
            $binary = (string) config($configKey, $default);
            $resolved = str_contains($binary, DIRECTORY_SEPARATOR)
                ? (HostPathProbe::isExecutable($binary) ? $binary : null)
                : $finder->find($binary);

            $evidence[$configKey] = $resolved ?? false;

            if ($resolved === null) {
                $missing[] = (string) __('capell-core::doctor.backup_binaries.setting', ['binary' => $binary, 'key' => $configKey]);
            }
        }

        return $missing === []
            ? new DoctorCheckResultData($label, true, (string) __('capell-core::doctor.backup_binaries.found', ['driver' => $driver]), severity: $this->severity(), evidence: $evidence)
            : new DoctorCheckResultData(
                $label,
                false,
                (string) __('capell-core::doctor.backup_binaries.missing', ['binaries' => implode('; ', $missing)]),
                (string) __('capell-core::doctor.backup_binaries.remediation'),
                severity: $this->severity(),
                evidence: $evidence,
            );
    }
}
