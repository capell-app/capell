<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

/** What the server has left. A figure the server does not tell is null. */
class UpdateEverythingHost
{
    public function freeDiskBytes(): ?int
    {
        $free = @disk_free_space(base_path());

        return $free === false ? null : (int) $free;
    }

    public function availableMemoryBytes(): ?int
    {
        $figures = array_filter(
            [$this->machineMemory(), $this->containerMemory()],
            static fn (?int $bytes): bool => $bytes !== null,
        );

        return $figures === [] ? null : min($figures);
    }

    /**
     * Whether web requests go on with the old code after its files have changed. Only a web request can tell: the
     * command line has settings of its own.
     */
    public function keepsOldCode(): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        return isset($_SERVER['LARAVEL_OCTANE'])
            || (filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)
                && ! filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOL));
    }

    private function machineMemory(): ?int
    {
        $contents = @file_get_contents('/proc/meminfo');

        return is_string($contents) && preg_match('/^MemAvailable:\s+(\d+) kB/m', $contents, $match) === 1
            ? (int) $match[1] * 1024
            : null;
    }

    private function containerMemory(): ?int
    {
        $limit = @file_get_contents('/sys/fs/cgroup/memory.max');
        $used = @file_get_contents('/sys/fs/cgroup/memory.current');

        return is_string($limit) && is_string($used) && is_numeric(trim($limit)) && is_numeric(trim($used))
            ? max(0, (int) trim($limit) - (int) trim($used))
            : null;
    }
}
