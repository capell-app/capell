<?php

declare(strict_types=1);

use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config()->set('capell.process.php_binary');
    config()->set('capell.process.composer_binary');
    config()->set('capell-installer.php_binary');
    config()->set('capell-installer.composer_binary');
    putenv(RuntimeBinaryResolver::PHP_ENVIRONMENT_KEY);
    putenv(RuntimeBinaryResolver::COMPOSER_ENVIRONMENT_KEY);
});

afterEach(function (): void {
    putenv(RuntimeBinaryResolver::PHP_ENVIRONMENT_KEY);
    putenv(RuntimeBinaryResolver::COMPOSER_ENVIRONMENT_KEY);

    foreach (runtimeBinaryResolverFixturePaths() as $path) {
        @unlink($path);
    }
});

/**
 * A real, executable stand-in. Resolution only ever inspects the filesystem, so
 * an executable shell script is indistinguishable from a hand-installed binary.
 */
function runtimeBinaryResolverFixture(string $filename, bool $executable = true): string
{
    $path = sys_get_temp_dir() . '/capell-runtime-binary-' . bin2hex(random_bytes(6)) . '-' . $filename;
    file_put_contents($path, $executable ? "#!/bin/sh\nexit 0\n" : '<?php');

    if ($executable) {
        chmod($path, 0755);
    }

    runtimeBinaryResolverFixturePaths($path);

    return $path;
}

/**
 * @return list<string>
 */
function runtimeBinaryResolverFixturePaths(?string $register = null): array
{
    static $paths = [];

    if ($register !== null) {
        $paths[] = $register;
    }

    return $paths;
}

function runtimeBinaryResolverFinderReturningNothing(): ExecutableFinder
{
    return new class extends ExecutableFinder
    {
        public function find(string $name, ?string $default = null, array $extraDirs = []): ?string
        {
            return null;
        }
    };
}

it('prefers the capell process config over every other tier', function (): void {
    $configuredPhp = runtimeBinaryResolverFixture('php');
    $legacyPhp = runtimeBinaryResolverFixture('php');

    config()->set('capell.process.php_binary', $configuredPhp);
    config()->set('capell-installer.php_binary', $legacyPhp);
    putenv(RuntimeBinaryResolver::PHP_ENVIRONMENT_KEY . '=' . $legacyPhp);

    expect(new RuntimeBinaryResolver()->php())->toBe([$configuredPhp]);
});

it('falls back to the environment variable when no capell process config is set', function (): void {
    $environmentPhp = runtimeBinaryResolverFixture('php');
    $legacyPhp = runtimeBinaryResolverFixture('php');

    putenv(RuntimeBinaryResolver::PHP_ENVIRONMENT_KEY . '=' . $environmentPhp);
    config()->set('capell-installer.php_binary', $legacyPhp);

    expect(new RuntimeBinaryResolver()->php())->toBe([$environmentPhp]);
});

it('still honours the legacy installer php binary key', function (): void {
    $legacyPhp = runtimeBinaryResolverFixture('php');

    config()->set('capell-installer.php_binary', $legacyPhp);

    expect(new RuntimeBinaryResolver()->php())->toBe([$legacyPhp]);
});

it('still honours the legacy installer composer binary key', function (): void {
    $legacyComposer = runtimeBinaryResolverFixture('composer');

    config()->set('capell-installer.composer_binary', $legacyComposer);

    expect(new RuntimeBinaryResolver()->composer())->toBe([$legacyComposer]);
});

it('falls back to PHP_BINARY when nothing is configured and no php is on PATH', function (): void {
    // The single most valuable fallback: a host whose web user has no PATH still
    // knows the interpreter it is currently running under.
    $resolver = new RuntimeBinaryResolver(runtimeBinaryResolverFinderReturningNothing());

    expect($resolver->php())->toBe([PHP_BINARY]);
});

it('never resolves php-fpm as the cli php binary', function (): void {
    $phpFpm = runtimeBinaryResolverFixture('php-fpm');

    config()->set('capell.process.php_binary', $phpFpm);

    // php-fpm cannot run a script, so the resolver must keep looking rather than
    // hand a caller a binary that fails at the first subprocess. With nothing
    // else configured, the next tier that answers is PHP_BINARY — the process
    // running this test, which is a CLI binary by definition.
    $resolver = new RuntimeBinaryResolver;

    expect($resolver->php())->toBe([PHP_BINARY])
        ->and($resolver->misconfiguredPhpBinary())->toBe([
            'binary' => $phpFpm,
            'reason' => RuntimeBinaryResolver::REASON_NOT_CLI,
        ]);
});

it('invokes a composer phar through the resolved php binary', function (): void {
    $php = runtimeBinaryResolverFixture('php');
    $phar = runtimeBinaryResolverFixture('composer.phar', executable: false);

    config()->set('capell.process.php_binary', $php);
    config()->set('capell.process.composer_binary', $phar);

    expect(new RuntimeBinaryResolver()->composer())->toBe([$php, $phar]);
});

it('leaves a wrapper script alone rather than prefixing php', function (): void {
    // A shell wrapper or a Windows .bat already knows how to start Composer.
    // Prefixing php would hand PHP a file it cannot parse.
    $wrapper = runtimeBinaryResolverFixture('composer.bat');

    config()->set('capell.process.composer_binary', $wrapper);

    expect(new RuntimeBinaryResolver()->composer())->toBe([$wrapper]);
});

it('reports an unresolvable composer instead of throwing when asked for a nullable answer', function (): void {
    $resolver = new RuntimeBinaryResolver(runtimeBinaryResolverFinderReturningNothing());

    expect($resolver->composerOrNull())->toBeNull();
});

it('throws a directed message when composer cannot be resolved', function (): void {
    $resolver = new RuntimeBinaryResolver(runtimeBinaryResolverFinderReturningNothing());

    expect(fn (): array => $resolver->composer())
        ->toThrow(RuntimeException::class, RuntimeBinaryResolver::COMPOSER_CONFIG_KEY);
});

it('names a configured php binary that cannot be resolved while still resolving one', function (): void {
    config()->set('capell.process.php_binary', '/nonexistent/capell/php');

    $resolver = new RuntimeBinaryResolver;

    expect($resolver->misconfiguredPhpBinary())
        ->toBe(['binary' => '/nonexistent/capell/php', 'reason' => RuntimeBinaryResolver::REASON_UNRESOLVABLE])
        ->and($resolver->phpOrNull())->not->toBeNull();
});

it('names a configured php binary that points at php-fpm', function (): void {
    $phpFpm = runtimeBinaryResolverFixture('php-fpm');

    config()->set('capell.process.php_binary', $phpFpm);

    expect(new RuntimeBinaryResolver()->misconfiguredPhpBinary())
        ->toBe(['binary' => $phpFpm, 'reason' => RuntimeBinaryResolver::REASON_NOT_CLI]);
});

it('reports no misconfiguration when the legacy installer keys resolve', function (): void {
    config()->set('capell-installer.php_binary', runtimeBinaryResolverFixture('php'));
    config()->set('capell-installer.composer_binary', runtimeBinaryResolverFixture('composer'));

    $resolver = new RuntimeBinaryResolver;

    expect($resolver->misconfiguredPhpBinary())->toBeNull()
        ->and($resolver->misconfiguredComposerBinary())->toBeNull();
});

it('falls back past a configured path that does not exist, and says so', function (): void {
    $pathDirectory = sys_get_temp_dir() . '/capell-runtime-binary-path-' . bin2hex(random_bytes(6));
    mkdir($pathDirectory, 0755, true);
    $onPath = $pathDirectory . DIRECTORY_SEPARATOR . 'composer';
    file_put_contents($onPath, "#!/bin/sh\nexit 0\n");
    chmod($onPath, 0755);

    $previousPath = getenv('PATH');
    putenv('PATH=' . $pathDirectory);

    config()->set('capell.process.composer_binary', '/nonexistent/capell/composer');

    try {
        $resolver = new RuntimeBinaryResolver;

        // Falling back is deliberate — an install that can complete should
        // complete — but the operator still has to learn their path is wrong.
        expect($resolver->composerOrNull())->toBe([$onPath])
            ->and($resolver->misconfiguredComposerBinary())->toBe([
                'binary' => '/nonexistent/capell/composer',
                'reason' => RuntimeBinaryResolver::REASON_UNRESOLVABLE,
            ]);
    } finally {
        putenv($previousPath === false ? 'PATH' : 'PATH=' . $previousPath);
        @unlink($onPath);
        @rmdir($pathDirectory);
    }
});

it('treats a candidate outside open_basedir as missing instead of failing the request', function (): void {
    // Under PHP-FPM, PHP_BINARY is the FPM binary (for example /usr/sbin/php-fpm8.4). On a host whose open_basedir
    // excludes it, probing it raises a warning that Laravel turns into an exception, which took down the
    // Marketplace browser. The child process runs with open_basedir limited to this checkout and the temp directory,
    // so its own PHP_BINARY is outside, exactly like the FPM binary on such a host.
    $root = (string) realpath(__DIR__ . '/../../../../../..');
    $temp = (string) realpath(sys_get_temp_dir());
    $script = runtimeBinaryResolverFixture('open-basedir-probe.php', executable: false);
    file_put_contents($script, <<<'PHP'
        <?php

        declare(strict_types=1);

        require $argv[1] . '/vendor/autoload.php';

        use Capell\Core\Support\Process\RuntimeBinaryResolver;
        use Illuminate\Config\Repository;
        use Illuminate\Container\Container;
        use Symfony\Component\Process\ExecutableFinder;

        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository([]));

        // As Laravel's HandleExceptions does: every warning becomes an exception, and a deprecation is only logged,
        // so a vendor deprecation on a newer runtime does not fail the probe.
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
                return true;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });

        $finder = new class extends ExecutableFinder
        {
            public function find(string $name, ?string $default = null, array $extraDirs = []): ?string
            {
                return null;
            }
        };

        echo json_encode(new RuntimeBinaryResolver($finder)->phpOrNull());
        PHP);

    // Hermetic child: every inherited variable is cleared (false unsets it in Symfony Process) except PATH, so the
    // result cannot depend on the caller's environment. The release lane runs with no AI-agent variables, and then
    // laravel/pao's autoload-time agent detection (a dev dependency, not shipped to production) probes /opt/.devin,
    // outside this open_basedir, and warns before the error handler below is installed; agent sessions skipped
    // that probe, so the test passed on every PR and failed release-20261206-3. display_errors and log_errors are
    // off so such an autoload-time vendor warning cannot reach the output; a warning from the resolver itself still
    // becomes an exception through the handler, exits non-zero and leaves no 'null', so the assertion still holds.
    $environment = array_map(static fn (): bool => false, getenv());
    $environment['PATH'] = (string) getenv('PATH');
    // Windows cannot start a process without SystemRoot (the manually run Windows Marketplace workflow runs this file).
    if (getenv('SystemRoot') !== false) {
        $environment['SystemRoot'] = (string) getenv('SystemRoot');
    }

    $process = new Process(
        [PHP_BINARY, '-d', 'open_basedir=' . $root . PATH_SEPARATOR . $temp, '-d', 'display_errors=0', '-d', 'log_errors=0', $script, $root],
        env: $environment,
    );
    $process->run();

    expect(str_starts_with((string) realpath(PHP_BINARY), $root . DIRECTORY_SEPARATOR))->toBeFalse()
        ->and($process->getErrorOutput() . $process->getOutput())->toBe('null')
        ->and($process->getExitCode())->toBe(0);
});
