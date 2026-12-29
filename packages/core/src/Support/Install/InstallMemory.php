<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

/** What PHP allows an installation, and what to tell a person when that was not enough. */
final class InstallMemory
{
    private const int SUGGESTED_MEGABYTES = 256;

    public static function ranOut(string $output): bool
    {
        return preg_match('/Allowed memory size of \d+ bytes exhausted|Out of memory \(allocated/', $output) === 1;
    }

    public static function limit(): string
    {
        return ini_get('memory_limit');
    }

    /** The command that repeats an installation with more memory than it had. */
    public static function command(string $resumeCommand): string
    {
        $allowed = intdiv(ini_parse_quantity(self::limit()), 1024 * 1024);
        $suggested = max(self::SUGGESTED_MEGABYTES, $allowed * 2);

        return (string) preg_replace('/^php artisan/', sprintf('php -d memory_limit=%dM artisan', $suggested), $resumeCommand);
    }

    public static function advice(string $resumeCommand): string
    {
        return (string) __('capell-core::install.memory.advice', ['command' => self::command($resumeCommand)]);
    }
}
