<?php

declare(strict_types=1);

use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Actions\Runtime\BuildRuntimeRoleProviderManifestsAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Process\SymfonyProcessFactory;
use Capell\Core\Tests\Support\BundleComposerFilesystem;
use Capell\Core\Tests\Support\RemovalRuntimeFixtureProvider;
use Capell\Tests\Support\Fakes\FakeProcess;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    // An earlier test in this process may have left a package list behind, and a removal would build it again.
    new Filesystem()->delete(app()->bootstrapPath('cache/capell-package-manifests.php'));
    $this->processes = FakeProcessFactory::bind()->byDefault(output: 'Package vendor/package removed');
});

/** @return list<string> */
function composerRemovalArgv(string $package): array
{
    return [...capellComposerArgv(), 'remove', $package, '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'];
}

/** @return list<string> */
function composerRecoveryArgv(): array
{
    return [...capellComposerArgv(), 'install', '--no-interaction', '--no-scripts', '--no-plugins'];
}

/** @return list<string> */
function composerMemberUpdateArgv(string $member): array
{
    return [...capellComposerArgv(), 'update', $member, '--with-dependencies', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'];
}

function expectComposerRemovalProcess(FakeProcess $process, string $package, int $timeout = 600): void
{
    expect($process->command)->toBe(composerRemovalArgv($package))
        ->and($process->getWorkingDirectory())->toBeString()
        ->and($process->getTimeout())->toEqual($timeout)
        ->and($process->getEnv())->toMatchArray(['GIT_CONFIG_KEY_0' => 'safe.directory', 'GIT_CONFIG_VALUE_0' => '*'])
        ->and($process->hasRun())->toBeTrue();
}

it('removes a package', function (): void {
    $filesystem = new class extends Filesystem
    {
        /** @var list<list<string>> */
        public array $deletedPaths = [];

        public function delete($paths): bool
        {
            $this->deletedPaths[] = array_values((array) $paths);

            return true;
        }
    };

    app()->instance(Filesystem::class, $filesystem);

    $result = RemovePackageAction::run('vendor/package');
    $deletedPaths = collect($filesystem->deletedPaths)->flatten()->all();

    expect($this->processes->processes)->toHaveCount(1);
    expectComposerRemovalProcess($this->processes->processes[0], 'vendor/package');

    expect($result)
        ->toBeArray()
        ->and($result['status'])->toBe('removed')
        ->and($result['cache_cleared'])->toBeTrue()
        // A production request cannot do without Capell's own cache, so it is replaced and never deleted.
        ->and($deletedPaths)->not->toContain(base_path('bootstrap/cache/capell-package-manifests.php'))
        ->not->toContain(base_path('bootstrap/cache/capell-theme-chain.php'))
        ->not->toContain(base_path('bootstrap/cache/packages.php'))
        ->not->toContain(base_path('bootstrap/cache/services.php'));
});

it('keeps the current Laravel provider manifests until Composer has removed the package', function (): void {
    $filesystem = new class extends Filesystem
    {
        /** @var list<list<string>> */
        public array $deletedPaths = [];

        /** @var array<string, string> */
        public array $replacedContents = [];

        public function delete($paths): bool
        {
            $this->deletedPaths[] = array_values((array) $paths);

            return true;
        }

        public function replace($path, $content, $mode = null): void
        {
            $this->replacedContents[(string) $path] = (string) $content;
        }

        public function getRequire($path, array $data = []): mixed
        {
            $contents = $this->replacedContents[(string) $path] ?? null;

            if (is_string($contents)) {
                return eval(substr($contents, 5));
            }

            return parent::getRequire($path, $data);
        }
    };

    app()->instance(Filesystem::class, $filesystem);
    app()->instance(PackageManifest::class, new class($filesystem, base_path(), base_path('bootstrap/cache/packages.php')) extends PackageManifest
    {
        public function build(): void
        {
            $this->files->replace($this->manifestPath, '<?php return ' . var_export([
                'vendor/package' => ['providers' => ['Vendor\\PackageServiceProvider']],
                'vendor/other' => ['providers' => ['Vendor\\OtherServiceProvider']],
            ], return: true) . ';');
        }
    });
    app()->detectEnvironment(fn (): string => 'production');

    $this->processes->push(output: 'Package vendor/package removed', onRun: function () use ($filesystem): void {
        $deletedBeforeComposerCompleted = collect($filesystem->deletedPaths)->flatten()->all();
        $preparedManifest = $filesystem->replacedContents[base_path('bootstrap/cache/packages.php')] ?? '';

        expect($preparedManifest)
            ->not->toContain('vendor/package')
            ->toContain('vendor/other')
            ->and($deletedBeforeComposerCompleted)->not->toContain(base_path('bootstrap/cache/packages.php'))
            ->and($deletedBeforeComposerCompleted)->toContain(base_path('bootstrap/cache/services.php'));
    });

    try {
        RemovePackageAction::run('vendor/package');
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    // Composer, then the package cache a production site needs.
    expect($this->processes->processes)->toHaveCount(2)
        ->and($this->processes->processes[0]->hasRun())->toBeTrue()
        ->and($this->processes->processes[0]->getTimeout())->toEqual(600)
        ->and(collect($filesystem->deletedPaths)->flatten()->all())->toContain(
            base_path('bootstrap/cache/packages.php'),
            base_path('bootstrap/cache/services.php'),
        );
});

it('removes a package from the command line while server side tooling is disabled', function (): void {
    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', false);

    // CAPELL_SERVER_SIDE_TOOLING gates unattended, web-triggered Composer runs.
    // An operator running capell:install or the uninstall command is attended,
    // so requiring the flag there would force every operator to set it.
    $result = RemovePackageAction::run('vendor/package');

    expect($result['status'])->toBe('removed');
});

it('builds a symfony process from the factory', function (): void {
    $factory = new SymfonyProcessFactory;

    $process = $factory->make([...capellComposerArgv(), 'remove', 'vendor/package', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'], base_path());
    $commandLine = $process->getCommandLine();

    expect($process)
        ->toBeInstanceOf(Process::class)
        ->and($commandLine)->toContain('composer')
        ->and($commandLine)->toContain('remove')
        ->and($commandLine)->toContain('vendor/package')
        ->and($commandLine)->toContain('--no-scripts')
        ->and($process->getWorkingDirectory())->toBe(base_path());
});

it('promotes bundle members while preserving direct constraints', function (): void {
    $bundlePath = '/virtual/widget-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $filesystem = new BundleComposerFilesystem([
        $composerPath => json_encode(['require' => ['capell-app/widget-showcase' => '^1.1', 'capell-app/widget-slideshow' => '^9.0']], JSON_THROW_ON_ERROR),
        $lockPath => '{"lock":"before"}',
        $bundlePath . '/composer.json' => json_encode(['require' => ['capell-app/widget-slideshow' => '^1.1', 'capell-app/widget-youtube' => '^1.1']], JSON_THROW_ON_ERROR),
    ]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('capell-app/widget-slideshow', version: '^1.1');
    CapellCore::registerPackage('capell-app/widget-youtube', version: '^1.1');
    CapellCore::registerPackage('capell-app/widget-showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('capell-app/widget-showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['capell-app/widget-slideshow', 'capell-app/widget-youtube'];

    $this->processes->push(output: 'Bundle removed', onRun: function () use ($filesystem, $composerPath, $lockPath): void {
        $composer = json_decode($filesystem->contents[$composerPath], true, flags: JSON_THROW_ON_ERROR);
        unset($composer['require']['capell-app/widget-showcase']);
        $filesystem->contents[$composerPath] = json_encode($composer, JSON_THROW_ON_ERROR);
        $filesystem->contents[$lockPath] = '{"lock":"after"}';
    });

    RemovePackageAction::run('capell-app/widget-showcase');

    expect($this->processes->processes)->toHaveCount(1);
    expectComposerRemovalProcess($this->processes->processes[0], 'capell-app/widget-showcase');

    $composer = json_decode($filesystem->contents[$composerPath], true, flags: JSON_THROW_ON_ERROR);
    expect($composer['require'])->not->toHaveKey('capell-app/widget-showcase')
        ->and($composer['require']['capell-app/widget-slideshow'])->toBe('^9.0')
        ->and($composer['require']['capell-app/widget-youtube'])->toBe('^1.1')
        ->and($filesystem->contents[$lockPath])->toBe('{"lock":"after"}');
});

it('restores composer files when bundle deletion fails', function (): void {
    $bundlePath = '/virtual/failing-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $originalComposer = json_encode(['require' => ['vendor/showcase' => '^1.1']], JSON_THROW_ON_ERROR);
    $originalLock = '{"lock":"original"}';
    $filesystem = new BundleComposerFilesystem([$composerPath => $originalComposer, $lockPath => $originalLock, $bundlePath . '/composer.json' => json_encode(['require' => ['vendor/member' => '^1.1']], JSON_THROW_ON_ERROR)]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('vendor/member', version: '^1.1');
    CapellCore::registerPackage('vendor/showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('vendor/showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/member'];

    $this->processes->byDefault(exitCode: 1, errorOutput: 'Resolution failed');

    expect(fn () => RemovePackageAction::run('vendor/showcase'))->toThrow(
        RuntimeException::class,
        'Composer could not complete the package removal.',
    );
    expect($filesystem->contents[$composerPath])->toBe($originalComposer)
        ->and($filesystem->contents[$lockPath])->toBe($originalLock);
});

it('uses allow-listed diagnostics when composer removal fails', function (string $composerOutput, array $secrets): void {
    $this->processes->push(exitCode: 1, errorOutput: $composerOutput);

    $caught = null;

    try {
        RemovePackageAction::run('vendor/unsafe-package');
    } catch (RuntimeException $runtimeException) {
        $caught = $runtimeException;
    }

    expect($caught?->getMessage())->toBe(
        'Composer could not complete the package removal. Composer output was withheld because it may contain credentials. '
        . 'Run the removal from the application root in a trusted terminal, resolve the reported Composer error, then retry.',
    )->and(mb_strlen((string) $caught?->getMessage()))->toBeLessThanOrEqual(300)
        ->and($this->processes->processes)->toHaveCount(1);
    expectComposerRemovalProcess($this->processes->processes[0], 'vendor/unsafe-package');

    foreach ($secrets as $secret) {
        expect($caught?->getMessage())->not->toContain($secret);
    }
})->with([
    'basic auth credentialed URL' => [
        'Download failed from https://composer-user:basic-auth-secret@example.test/archive.zip',
        ['basic-auth-secret'],
    ],
    'multiline composer auth' => [
        implode(PHP_EOL, [
            'COMPOSER_AUTH={',
            '  "github-oauth": {',
            '    "github.com": "multiline-composer-secret"',
            '  }',
            '}',
        ]),
        ['multiline-composer-secret'],
    ],
    'environment dump' => [
        implode(PHP_EOL, [
            'AWS_SECRET_ACCESS_KEY=aws-environment-secret',
            'INTERNAL_BUILD_CONTEXT=arbitrary-environment-secret',
            'PATH=/private/operator/environment/path',
        ]),
        ['aws-environment-secret', 'arbitrary-environment-secret', '/private/operator/environment/path'],
    ],
    'bearer password and provider token' => [
        implode(PHP_EOL, [
            'Authorization: Bearer bearer-secret-value',
            'password=database-secret',
            'GitHub rejected github_pat_naked-secret-value.',
        ]),
        ['bearer-secret-value', 'database-secret', 'naked-secret-value'],
    ],
]);

it('restores composer files when post-composer bundle finalization fails', function (): void {
    $bundlePath = '/virtual/finalization-failing-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $originalComposer = json_encode(['require' => ['vendor/finalization-showcase' => '^1.1']], JSON_THROW_ON_ERROR);
    $originalLock = '{"lock":"original"}';
    $filesystem = new BundleComposerFilesystem([
        $composerPath => $originalComposer,
        $lockPath => $originalLock,
        $bundlePath . '/composer.json' => json_encode(['require' => ['vendor/finalization-member' => '^1.1']], JSON_THROW_ON_ERROR),
    ]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('vendor/finalization-member', version: '^1.1');
    CapellCore::registerPackage('vendor/finalization-showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('vendor/finalization-showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/finalization-member'];

    $this->processes
        ->push(output: 'Bundle removed', onRun: function () use ($filesystem, $composerPath, $lockPath): void {
            $composer = json_decode($filesystem->contents[$composerPath], true, flags: JSON_THROW_ON_ERROR);
            unset($composer['require']['vendor/finalization-showcase']);
            $filesystem->contents[$composerPath] = json_encode($composer, JSON_THROW_ON_ERROR);
            $filesystem->contents[$lockPath] = '{"lock":"changed"}';
        })
        ->push();

    expect(fn () => RemovePackageAction::run(
        'vendor/finalization-showcase',
        static fn (): never => throw new RuntimeException('State finalization failed'),
    ))->toThrow(RuntimeException::class, 'State finalization failed');
    expect($filesystem->contents[$composerPath])->toBe($originalComposer)
        ->and($filesystem->contents[$lockPath])->toBe($originalLock)
        ->and($this->processes->commands())->toBe([composerRemovalArgv('vendor/finalization-showcase'), composerRecoveryArgv()])
        ->and($this->processes->processes[1]->hasRun())->toBeTrue();
});

it('updates already-direct bundle members and verifies the bundle leaves the lock file', function (): void {
    $bundlePath = '/virtual/transitive-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $filesystem = new BundleComposerFilesystem([
        $composerPath => json_encode(['require' => ['vendor/member' => '^1.1']], JSON_THROW_ON_ERROR),
        $lockPath => json_encode(['packages' => [['name' => 'vendor/showcase'], ['name' => 'vendor/member']]], JSON_THROW_ON_ERROR),
        $bundlePath . '/composer.json' => json_encode(['require' => ['vendor/member' => '^1.1']], JSON_THROW_ON_ERROR),
    ]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('vendor/member', version: '^1.1');
    CapellCore::registerPackage('vendor/showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('vendor/showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/member'];

    $this->processes->push(output: 'Unused bundle removed', onRun: function () use ($filesystem, $lockPath): void {
        $filesystem->contents[$lockPath] = json_encode(['packages' => [['name' => 'vendor/member']]], JSON_THROW_ON_ERROR);
    });

    RemovePackageAction::run('vendor/showcase');

    expect($filesystem->contents[$lockPath])->not->toContain('vendor/showcase')
        ->and($this->processes->commands())->toBe([composerMemberUpdateArgv('vendor/member')])
        ->and($this->processes->processes[0]->hasRun())->toBeTrue();
});

it('restores composer files when a transitive bundle remains locked', function (): void {
    $bundlePath = '/virtual/retained-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $originalComposer = json_encode(['require' => ['vendor/member' => '^1.1']], JSON_THROW_ON_ERROR);
    $originalLock = json_encode(['packages' => [['name' => 'vendor/showcase'], ['name' => 'vendor/member']]], JSON_THROW_ON_ERROR);
    $filesystem = new BundleComposerFilesystem([
        $composerPath => $originalComposer,
        $lockPath => $originalLock,
        $bundlePath . '/composer.json' => json_encode(['require' => ['vendor/member' => '^1.1']], JSON_THROW_ON_ERROR),
    ]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('vendor/member', version: '^1.1');
    CapellCore::registerPackage('vendor/showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('vendor/showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/member'];

    $this->processes->push(output: 'Nothing changed')->push();

    expect(fn () => RemovePackageAction::run('vendor/showcase'))
        ->toThrow(RuntimeException::class, 'remains installed in composer.lock');
    expect($filesystem->contents[$composerPath])->toBe($originalComposer)
        ->and($filesystem->contents[$lockPath])->toBe($originalLock)
        ->and($this->processes->commands())->toBe([composerMemberUpdateArgv('vendor/member'), composerRecoveryArgv()])
        ->and($this->processes->processes[1]->hasRun())->toBeTrue();
});

it('restores composer files and reports safe operator diagnostics when recovery fails', function (): void {
    $bundlePath = '/virtual/recovery-failing-showcase';
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $originalComposer = json_encode(['require' => ['vendor/recovery-showcase' => '^1.1']], JSON_THROW_ON_ERROR);
    $originalLock = json_encode(['packages' => [['name' => 'vendor/recovery-showcase'], ['name' => 'vendor/recovery-member']]], JSON_THROW_ON_ERROR);
    $filesystem = new BundleComposerFilesystem([
        $composerPath => $originalComposer,
        $lockPath => $originalLock,
        $bundlePath . '/composer.json' => json_encode(['require' => ['vendor/recovery-member' => '^1.1']], JSON_THROW_ON_ERROR),
    ]);
    app()->instance(Filesystem::class, $filesystem);
    CapellCore::registerPackage('vendor/recovery-member', version: '^1.1');
    CapellCore::registerPackage('vendor/recovery-showcase', path: $bundlePath, version: '^1.1');
    $bundle = CapellCore::getPackage('vendor/recovery-showcase');
    $bundle->kind = 'bundle';
    $bundle->requirements = ['vendor/recovery-member'];

    $this->processes->push(output: 'Bundle removed', onRun: function () use ($filesystem, $composerPath, $lockPath): void {
        $composer = json_decode($filesystem->contents[$composerPath], true, flags: JSON_THROW_ON_ERROR);
        unset($composer['require']['vendor/recovery-showcase']);
        $filesystem->contents[$composerPath] = json_encode($composer, JSON_THROW_ON_ERROR);
        $filesystem->contents[$lockPath] = json_encode(['packages' => [['name' => 'vendor/recovery-member']]], JSON_THROW_ON_ERROR);
    });

    $recoveryOutput = implode(PHP_EOL, [
        'Repository unavailable during automatic recovery.',
        'COMPOSER_AUTH={',
        '  "github-oauth": {',
        '    "github.com": "composer-auth-secret"',
        '  }',
        '}',
        'Authorization: Bearer bearer-secret-value',
        'password=database-secret',
        'AWS_SECRET_ACCESS_KEY=aws-environment-secret',
        'INTERNAL_BUILD_CONTEXT=arbitrary-environment-secret',
        'Download failed from https://composer-user:url-secret@example.test/archive.zip',
        'GitHub rejected github_pat_naked-secret-value.',
        str_repeat('FULL_ENVIRONMENT_VALUE=visible ', 300),
    ]);
    $this->processes->push(exitCode: 1, errorOutput: $recoveryOutput, onRun: function () use ($filesystem, $composerPath, $lockPath): void {
        $filesystem->contents[$composerPath] = '{"corrupted":true}';
        $filesystem->contents[$lockPath] = '{"corrupted":true}';
    });

    $originalFailure = new RuntimeException('Package lifecycle finalization failed.');
    $caught = null;

    try {
        RemovePackageAction::run(
            'vendor/recovery-showcase',
            static fn (): never => throw $originalFailure,
        );
    } catch (RuntimeException $runtimeException) {
        $caught = $runtimeException;
    }

    expect($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toBe(
            'Composer files were restored after package removal failed, but the installed package graph could not be recovered. '
            . 'Composer output was withheld because it may contain credentials. Installed dependencies may not match composer.lock. '
            . 'Run "composer install --no-interaction --no-scripts" from the application root in a trusted terminal.',
        )
        ->not->toContain('Repository unavailable during automatic recovery.')
        ->not->toContain('composer-auth-secret')
        ->not->toContain('bearer-secret-value')
        ->not->toContain('database-secret')
        ->not->toContain('aws-environment-secret')
        ->not->toContain('arbitrary-environment-secret')
        ->not->toContain('url-secret')
        ->not->toContain('naked-secret-value')
        ->and(mb_strlen((string) $caught?->getMessage()))->toBeLessThanOrEqual(400)
        ->and($caught?->getPrevious())->toBe($originalFailure)
        ->and($filesystem->contents[$composerPath])->toBe($originalComposer)
        ->and($filesystem->contents[$lockPath])->toBe($originalLock)
        ->and($this->processes->commands())->toBe([composerRemovalArgv('vendor/recovery-showcase'), composerRecoveryArgv()]);
});

it('wraps recovery process creation setup and timeout failures safely', function (string $failurePoint): void {
    $composerPath = base_path('composer.json');
    $lockPath = base_path('composer.lock');
    $originalComposer = json_encode(['require' => ['vendor/throwing-package' => '^1.1']], JSON_THROW_ON_ERROR);
    $originalLock = json_encode(['packages' => [['name' => 'vendor/throwing-package']]], JSON_THROW_ON_ERROR);
    $filesystem = new BundleComposerFilesystem([
        $composerPath => $originalComposer,
        $lockPath => $originalLock,
    ]);
    app()->instance(Filesystem::class, $filesystem);

    $this->processes->push(output: 'Package removed', onRun: function () use ($filesystem, $composerPath, $lockPath): void {
        $filesystem->contents[$composerPath] = '{"require":[]}';
        $filesystem->contents[$lockPath] = '{"packages":[]}';
    });

    $corrupt = function (string $marker) use ($filesystem, $composerPath, $lockPath): void {
        $filesystem->contents[$composerPath] = '{"corrupted":"' . $marker . '"}';
        $filesystem->contents[$lockPath] = '{"corrupted":"' . $marker . '"}';
    };

    match ($failurePoint) {
        'creation' => $this->processes->push(onMake: function () use ($corrupt): never {
            $corrupt('creation');

            throw new RuntimeException('Recovery factory exposed recovery-factory-secret.');
        }),
        'setup' => $this->processes->push(onSetEnv: function () use ($corrupt): never {
            $corrupt('setup');

            throw new RuntimeException('Recovery setup exposed recovery-setup-secret.');
        }),
        'timeout' => $this->processes->push(onRun: function () use ($corrupt): never {
            $corrupt('timeout');
            $timedProcess = new Process([...capellComposerArgv(), 'install', 'timeout-secret']);
            $timedProcess->setTimeout(300);

            throw new ProcessTimedOutException($timedProcess, ProcessTimedOutException::TYPE_GENERAL);
        }),
        default => throw new InvalidArgumentException('Unknown recovery failure point [' . $failurePoint . '].'),
    };
    $originalFailure = new RuntimeException('Package lifecycle finalization failed.');
    $caught = null;

    try {
        RemovePackageAction::run(
            'vendor/throwing-package',
            static fn (): never => throw $originalFailure,
        );
    } catch (RuntimeException $runtimeException) {
        $caught = $runtimeException;
    }

    expect($caught?->getMessage())->toBe(
        'Composer files were restored after package removal failed, but the installed package graph could not be recovered. '
        . 'Composer output was withheld because it may contain credentials. Installed dependencies may not match composer.lock. '
        . 'Run "composer install --no-interaction --no-scripts" from the application root in a trusted terminal.',
    )
        ->not->toContain('recovery-factory-secret')
        ->not->toContain('recovery-setup-secret')
        ->not->toContain('timeout-secret')
        ->and($caught?->getPrevious())->toBe($originalFailure)
        ->and($filesystem->contents[$composerPath])->toBe($originalComposer)
        ->and($filesystem->contents[$lockPath])->toBe($originalLock)
        ->and($this->processes->commands())->toBe([composerRemovalArgv('vendor/throwing-package'), composerRecoveryArgv()]);

    if ($failurePoint === 'timeout') {
        expect($this->processes->processes[1]->getTimeout())->toEqual(300);
    }
})->with(['creation', 'setup', 'timeout']);

it('gives the removal the configured Composer timeout rather than a literal of its own', function (int $configured, int $expected): void {
    config()->set('capell.process.composer.timeout_seconds', $configured);

    RemovePackageAction::run('vendor/timed-package');

    expect($this->processes->processes)->toHaveCount(1);
    expectComposerRemovalProcess($this->processes->processes[0], 'vendor/timed-package', $expected);
})->with([
    'configured value is honoured' => [900, 900],
    'zero falls back to the default' => [0, 600],
]);

it('honours a caller budget and refuses to start when none remains', function (): void {
    RemovePackageAction::run('vendor/package', timeoutSeconds: 17);

    expect($this->processes->processes)->toHaveCount(1);
    expectComposerRemovalProcess($this->processes->processes[0], 'vendor/package', 17);

    $exhausted = FakeProcessFactory::bind();

    expect(fn (): array => RemovePackageAction::run('vendor/package', timeoutSeconds: 0))
        ->toThrow(RuntimeException::class, 'No job time remains');
    $exhausted->assertNothingRan();
});

it('refuses a removal that declares itself an unattended web-triggered Composer write while server-side tooling is off', function (): void {
    config()->set('capell.server_side_tooling', false);

    expect(fn (): array => RemovePackageAction::run('vendor/package', requiresServerSideTooling: true))
        ->toThrow(RuntimeException::class, 'CAPELL_SERVER_SIDE_TOOLING is disabled');
    $this->processes->assertNothingRan();
});

it('removes package providers from every runtime role before Composer removes the package', function (bool $composerFails): void {
    $filesystem = new class extends Filesystem
    {
        /** @var array<string, array<string, mixed>> */
        public array $manifests = [];

        /** @var list<string> */
        public array $deleted = [];

        #[Override]
        public function exists($path): bool
        {
            return array_key_exists((string) $path, $this->manifests) || parent::exists($path);
        }

        #[Override]
        public function getRequire($path, array $data = []): mixed
        {
            return $this->manifests[(string) $path] ?? parent::getRequire($path, $data);
        }

        #[Override]
        public function replace($path, $content, $mode = null): void
        {
            if (str_starts_with($content, '<?php')) {
                $this->manifests[(string) $path] = eval(substr($content, 5));
            }
        }

        #[Override]
        public function delete($paths): bool
        {
            array_push($this->deleted, ...array_values((array) $paths));

            return true;
        }
    };
    $packageManifestPath = base_path('bootstrap/cache/packages.php');
    $packages = [
        'vendor/package' => ['providers' => ['Vendor\\PackageServiceProvider']],
        'vendor/other' => ['providers' => ['Vendor\\OtherServiceProvider']],
    ];
    foreach (['combined', 'authoring', 'public'] as $role) {
        $filesystem->manifests[base_path(sprintf('bootstrap/cache/capell-runtime/%s/packages.php', $role))] = $packages;
    }

    app()->instance(Filesystem::class, $filesystem);
    app()->instance(PackageManifest::class, new class($filesystem, base_path(), $packageManifestPath, $packages) extends PackageManifest
    {
        public function __construct(Filesystem $files, string $basePath, string $manifestPath, private readonly array $packages)
        {
            parent::__construct($files, $basePath, $manifestPath);
        }

        #[Override]
        public function build(): void
        {
            $this->files->replace($this->manifestPath, '<?php return ' . var_export($this->packages, true) . ';');
        }
    });
    app()->detectEnvironment(fn (): string => 'production');

    $this->processes->push(exitCode: $composerFails ? 1 : 0, output: 'Package vendor/package removed', onRun: function () use ($filesystem): void {
        foreach (['combined', 'authoring', 'public'] as $role) {
            $rolePackages = $filesystem->manifests[base_path(sprintf('bootstrap/cache/capell-runtime/%s/packages.php', $role))];
            expect($rolePackages)->not->toHaveKey('vendor/package')
                ->toHaveKey('vendor/other')
                ->and($filesystem->deleted)->toContain(base_path(sprintf('bootstrap/cache/capell-runtime/%s/services.php', $role)));
        }
    });

    try {
        if ($composerFails) {
            expect(fn () => RemovePackageAction::run('vendor/package'))->toThrow(RuntimeException::class);
        } else {
            RemovePackageAction::run('vendor/package');
        }

        foreach (['combined', 'authoring', 'public'] as $role) {
            expect($filesystem->deleted)->toContain(base_path(sprintf('bootstrap/cache/capell-runtime/%s/packages.php', $role)));
        }
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
})->with([false, true]);

it('rebuilds usable runtime manifests after removal or Composer failure', function (bool $composerFails): void {
    $paths = new OwnedApplicationPaths(app());
    $originalProviders = config('app.providers');
    app()->useBootstrapPath($paths->root . '/bootstrap');
    $files = new Filesystem;
    $files->ensureDirectoryExists($paths->root . '/bootstrap/cache');
    $files->ensureDirectoryExists($paths->root . '/vendor/composer');

    $installedPath = $paths->root . '/vendor/composer/installed.json';
    $package = ['name' => 'vendor/package', 'extra' => ['laravel' => ['providers' => [RemovalRuntimeFixtureProvider::class]]]];
    file_put_contents($installedPath, json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
    config(['app.providers' => []]);
    app()->instance(Filesystem::class, $files);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        BuildRuntimeRoleProviderManifestsAction::run();
        $this->processes->push(exitCode: $composerFails ? 1 : 0, output: 'Package removed', onRun: function () use ($paths, $installedPath, $composerFails): void {
            $prepared = require $paths->root . '/bootstrap/cache/capell-runtime/combined/packages.php';
            expect($prepared)->not->toHaveKey('vendor/package');
            if (! $composerFails) {
                file_put_contents($installedPath, '{"packages":[]}');
            }
        });

        if ($composerFails) {
            expect(fn (): array => RemovePackageAction::run('vendor/package'))->toThrow(RuntimeException::class);
        } else {
            RemovePackageAction::run('vendor/package');
        }

        foreach (['combined', 'authoring', 'public'] as $role) {
            $roleDir = $paths->root . '/bootstrap/cache/capell-runtime/' . $role;
            $packages = require $roleDir . '/packages.php';
            $services = require $roleDir . '/services.php';
            expect(array_key_exists('vendor/package', $packages))->toBe($composerFails)
                ->and(in_array(RemovalRuntimeFixtureProvider::class, $services['providers'], true))->toBe($composerFails);
        }

        expect(is_file($paths->root . '/bootstrap/cache/capell-runtime/manifest.php'))->toBeTrue();
    } finally {
        config(['app.providers' => $originalProviders]);
        app()->detectEnvironment(fn (): string => 'testing');
        $paths->restore();
    }
})->with([false, true]);

it('restores runtime manifests when preparing package removal fails', function (): void {
    $paths = new OwnedApplicationPaths(app());
    $originalProviders = config('app.providers');
    app()->useBootstrapPath($paths->root . '/bootstrap');
    $files = new Filesystem;
    $files->ensureDirectoryExists($paths->root . '/bootstrap/cache');
    $files->ensureDirectoryExists($paths->root . '/vendor/composer');

    $package = ['name' => 'vendor/package', 'extra' => ['laravel' => ['providers' => [RemovalRuntimeFixtureProvider::class]]]];
    file_put_contents($paths->root . '/vendor/composer/installed.json', json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
    config(['app.providers' => []]);
    app()->instance(Filesystem::class, $files);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        BuildRuntimeRoleProviderManifestsAction::run();
        file_put_contents($paths->root . '/bootstrap/cache/capell-runtime/authoring/packages.php', "<?php return 'invalid';");
        expect(fn (): array => RemovePackageAction::run('vendor/package'))->toThrow(RuntimeException::class);
        expect($this->processes->processes)->toBeEmpty();
        foreach (['combined', 'authoring', 'public'] as $role) {
            $packages = require $paths->root . '/bootstrap/cache/capell-runtime/' . $role . '/packages.php';
            expect($packages)->toHaveKey('vendor/package');
        }
    } finally {
        config(['app.providers' => $originalProviders]);
        app()->detectEnvironment(fn (): string => 'testing');
        $paths->restore();
    }
});

it('does not run Composer when a role service manifest cannot be cleared', function (): void {
    $paths = new OwnedApplicationPaths(app());
    $originalProviders = config('app.providers');
    app()->useBootstrapPath($paths->root . '/bootstrap');
    $files = new class extends Filesystem
    {
        #[Override]
        public function delete($paths): bool
        {
            if (is_string($paths) && str_ends_with($paths, '/authoring/services.php')) {
                return false;
            }

            return parent::delete($paths);
        }
    };
    $files->ensureDirectoryExists($paths->root . '/bootstrap/cache');
    $files->ensureDirectoryExists($paths->root . '/vendor/composer');

    $package = ['name' => 'vendor/package', 'extra' => ['laravel' => ['providers' => [RemovalRuntimeFixtureProvider::class]]]];
    file_put_contents($paths->root . '/vendor/composer/installed.json', json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
    config(['app.providers' => []]);
    app()->instance(Filesystem::class, $files);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        BuildRuntimeRoleProviderManifestsAction::run();
        expect(fn (): array => RemovePackageAction::run('vendor/package'))
            ->toThrow(RuntimeException::class, 'Unable to clear a runtime role service manifest');
        expect($this->processes->processes)->toBeEmpty();
        $packages = require $paths->root . '/bootstrap/cache/capell-runtime/combined/packages.php';
        expect($packages)->toHaveKey('vendor/package');
    } finally {
        config(['app.providers' => $originalProviders]);
        app()->detectEnvironment(fn (): string => 'testing');
        $paths->restore();
    }
});
