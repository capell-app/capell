<?php

declare(strict_types=1);

use Capell\Core\Support\Filesystem\HostPathProbe;

/*
 * Code that checks binaries, system directories or the directories above the site runs on hosts whose PHP
 * open_basedir covers only the site. PHP raises a warning for a check outside it, and Laravel turns that into an
 * exception that fails the request; that is how the Marketplace browser broke on such a host. These places must
 * check paths through HostPathProbe, which treats "not allowed" as "not found".
 */

/** @return list<string> */
function hostPathProbeGuardedPaths(): array
{
    return [
        'packages/core/src/Support/Process',
        'packages/core/src/Support/Deployment/ReleaseRootWriteGuard.php',
        'packages/core/src/Support/Diagnostics/Checks/DatabaseBackupBinariesCheck.php',
        'packages/core/src/Support/Backup/DatabaseBackupProcessError.php',
        'packages/core/src/Actions/GenerateThemeImageAction.php',
        'packages/installer/src/Support/Preflight',
        'packages/marketplace/src/Support/NativeWorkspacePathInspector.php',
    ];
}

/** @return list<string> */
function hostPathProbeRawFunctions(): array
{
    return [
        'is_file', 'is_dir', 'file_exists', 'is_executable', 'is_readable', 'is_writable', 'is_writeable', 'is_link',
        'realpath', 'stat', 'lstat', 'filemtime', 'fileperms', 'fileowner', 'filegroup', 'fileinode', 'filesize',
        'readlink', 'disk_free_space', 'disk_total_space',
    ];
}

/**
 * Direct calls to the raw functions in one file, as "path:line function". Method and static calls such as
 * `$inspector->stat()` or `File::isDirectory()` are not raw calls.
 *
 * @return list<string>
 */
function hostPathProbeRawCalls(string $file, string $relative): array
{
    $tokens = PhpToken::tokenize((string) file_get_contents($file));
    $significant = array_values(array_filter($tokens, static fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $raw = array_flip(hostPathProbeRawFunctions());
    $calls = [];

    foreach ($significant as $index => $token) {
        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            continue;
        }

        $name = strtolower(ltrim($token->text, '\\'));
        if (! isset($raw[$name])) {
            continue;
        }

        if (($significant[$index + 1] ?? null)?->text !== '(') {
            continue;
        }

        $previous = $significant[$index - 1] ?? null;

        if ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]) === true) {
            continue;
        }

        $calls[] = sprintf('%s:%d %s()', $relative, $token->line, $name);
    }

    return $calls;
}

it('checks host paths only through HostPathProbe where code looks outside the site', function (): void {
    $root = dirname(__DIR__, 4);
    $allowed = realpath((string) new ReflectionClass(HostPathProbe::class)->getFileName());
    $violations = [];

    foreach (hostPathProbeGuardedPaths() as $guarded) {
        $path = $root . '/' . $guarded;
        expect(file_exists($path))->toBeTrue(sprintf('Guarded path %s no longer exists; update this test.', $guarded));

        $files = is_dir($path)
            ? array_map(static fn (SplFileInfo $file): string => $file->getPathname(), iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)), false))
            : [$path];

        foreach ($files as $file) {
            if (! str_ends_with($file, '.php')) {
                continue;
            }

            if (realpath($file) === $allowed) {
                continue;
            }

            $violations = [...$violations, ...hostPathProbeRawCalls($file, substr($file, strlen($root) + 1))];
        }
    }

    expect($violations)->toBe([], "Use HostPathProbe for these checks:\n" . implode("\n", $violations));
});

it('recognises raw, suppressed and fully qualified calls but not methods', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'host-path-probe');
    file_put_contents($file, <<<'PHP'
        <?php
        is_file($a);
        @lstat($b);
        \is_executable($c);
        $inspector->stat($d);
        File::isDirectory($e);
        HostPathProbe::isFile($f);
        function realpath_of(): void {}
        PHP);

    try {
        expect(hostPathProbeRawCalls($file, 'fixture.php'))
            ->toBe(['fixture.php:2 is_file()', 'fixture.php:3 lstat()', 'fixture.php:4 is_executable()']);
    } finally {
        unlink($file);
    }
});
