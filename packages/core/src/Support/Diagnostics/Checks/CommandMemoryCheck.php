<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;

/**
 * Commands run without OPcache unless PHP is told otherwise, and then need more memory than a web request.
 * The doctor lists this check only when it has something to say.
 */
final class CommandMemoryCheck extends AbstractDoctorCheck
{
    public const string ID = 'core.php.command-memory';

    private const int BYTES_WITH_OPCACHE = 128 * 1024 * 1024;

    private const int BYTES_WITHOUT_OPCACHE = 256 * 1024 * 1024;

    /** Each value is PHP's own, unless a test gives another. */
    public function __construct(
        private readonly ?string $memoryLimit = null,
        private readonly ?bool $opcache = null,
        private readonly ?bool $commandLine = null,
    ) {}

    protected function id(): string
    {
        return self::ID;
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $setting = $this->memoryLimit ?? ini_get('memory_limit');
        // PHP runs with 1G when the setting says 1.5G, and warns each time it reads that. The warning must not stop the doctor.
        $limit = @ini_parse_quantity($setting);
        $opcache = $this->opcache ?? $this->commandsUseOpcache();
        $needed = $opcache ? self::BYTES_WITH_OPCACHE : self::BYTES_WITHOUT_OPCACHE;
        // The website can have a php.ini of its own, so a web request cannot tell what commands may use.
        $passed = $installSummary
            || ! ($this->commandLine ?? PHP_SAPI === 'cli')
            || $limit < 0
            || $limit >= $needed;
        $shown = ['limit' => (string) (floor($limit / 1048576 * 10) / 10)];

        return new DoctorCheckResultData(
            label: (string) __('capell-core::health.command_memory.label'),
            passed: $passed,
            message: match (true) {
                $passed => (string) __('capell-core::health.command_memory.enough'),
                $opcache => (string) __('capell-core::health.command_memory.with_opcache', $shown),
                default => (string) __('capell-core::health.command_memory.without_opcache', $shown),
            },
            remediation: match (true) {
                $passed => null,
                $opcache => (string) __('capell-core::health.command_memory.with_opcache_remediation'),
                default => (string) __('capell-core::health.command_memory.without_opcache_remediation'),
            },
            severity: $this->severity(),
            evidence: ['memory_limit' => $setting, 'opcache' => $opcache, 'needed_bytes' => $needed],
        );
    }

    private function commandsUseOpcache(): bool
    {
        $on = static fn (string $setting): bool => filter_var(ini_get($setting), FILTER_VALIDATE_BOOLEAN);

        // With only the file cache, each command still holds all its code in its own memory.
        return extension_loaded('Zend OPcache')
            && $on('opcache.enable')
            && $on('opcache.enable_cli')
            && ! $on('opcache.file_cache_only');
    }
}
