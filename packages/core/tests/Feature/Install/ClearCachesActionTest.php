<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Install\Cli\InstallCacheOptionCatalog;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Process\PhpMemoryLimit;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Tests\Support\Fakes\FakeConsoleKernel;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Symfony\Component\Console\Exception\CommandNotFoundException;

beforeEach(function (): void {
    $this->processes = FakeProcessFactory::bind();
    $this->reporter = new class implements ProgressReporter
    {
        /** @var list<string> */
        public array $steps = [];

        /** @var list<string> */
        public array $reports = [];

        /** @var list<string> */
        public array $errors = [];

        #[Override]
        public function step(string $label): void
        {
            $this->steps[] = $label;
        }

        #[Override]
        public function report(string $line): void
        {
            $this->reports[] = $line;
        }

        #[Override]
        public function error(string $line): void
        {
            $this->errors[] = $line;
        }
    };
});

/** optimize:clear runs unless the test harness opted out through capell.install.skip_optimize_clear. */
function withOptimizeClearEnabled(Closure $callback): void
{
    $original = config('capell.install.skip_optimize_clear');
    config(['capell.install.skip_optimize_clear' => false]);

    try {
        $callback();
    } finally {
        config(['capell.install.skip_optimize_clear' => $original]);
    }
}

/** Registers the HTML cache package, answers its installed check and leaves the rest of the registry real. */
function htmlCachePackageInstalled(bool $installed): void
{
    $mock = CapellCore::partialMock();
    $mock->shouldReceive('getPackages')
        ->andReturn(collect(['capell-app/html-cache' => new PackageData(name: 'capell-app/html-cache', type: PackageTypeEnum::Plugin)]));
    $mock->shouldReceive('isPackageInstalled')
        ->with('capell-app/html-cache')
        ->andReturn($installed);
}

function expectFreshOptimizeClearProcess(FakeProcessFactory $processes): void
{
    expect($processes->commands())->toBe([[...new RuntimeBinaryResolver()->php(), ...PhpMemoryLimit::arguments(), 'artisan', 'optimize:clear', '--no-interaction']])
        ->and($processes->processes[0]->getWorkingDirectory())->toBe(base_path())
        ->and($processes->processes[0]->getTimeout())->toBeGreaterThan(0);
}

function expectFreshPackageCacheProcess(FakeProcessFactory $processes): void
{
    expect($processes->commands())->toBe([
        [...new RuntimeBinaryResolver()->php(), ...PhpMemoryLimit::arguments(), 'artisan', 'capell:package-cache', '--no-interaction'],
    ]);
}

it('skips optimize:clear when the harness opts out through configuration', function (): void {
    config(['capell.install.skip_optimize_clear' => true]);
    $kernel = FakeConsoleKernel::bind();

    ClearCachesAction::run(['all'], $this->reporter);

    expect($kernel->calls)->toBe([])
        ->and($this->reporter->reports)
        ->toContain('Skipped optimize:clear; capell.install.skip_optimize_clear is enabled')
        ->toContain('Skipped capell:html-cache:clear; command is not available')
        ->toContain('✓ Capell package cache rebuilt');
    expectFreshPackageCacheProcess($this->processes);
});

it('leaves the package list to another process when asked to', function (): void {
    config(['capell.install.skip_optimize_clear' => true]);
    FakeConsoleKernel::bind();

    ClearCachesAction::run(['all'], $this->reporter, false);

    $this->processes->assertNothingRan();
});

it('runs the command behind each selected cache key', function (array $cacheKeys, array $available, array $expectedCalls): void {
    htmlCachePackageInstalled(true);
    $kernel = FakeConsoleKernel::bind($available);

    ClearCachesAction::run($cacheKeys, new NullProgressReporter);

    expect($kernel->calls)->toEqualCanonicalizing($expectedCalls);
    $this->processes->assertNothingRan();
})->with([
    'config' => [['config'], [], ['config:clear']],
    'views' => [['views'], [], ['view:clear']],
    'page when available' => [['page'], ['capell:html-cache:clear' => true], ['capell:html-cache:clear']],
    'package cache when registered' => [['packages'], ['capell:package-cache' => true], ['capell:package-cache']],
    'optional capell and filament commands when available' => [
        ['admin', 'components', 'widgets', 'configurators', 'filament-components'],
        [
            'capell:admin-clear-cache' => true,
            'capell:clear-components-cache' => true,
            'capell:admin-clear-widgets-cache' => true,
            'capell:admin-clear-configurators-cache' => true,
            'filament:clear-cached-components' => true,
        ],
        [
            'capell:admin-clear-cache',
            'capell:clear-components-cache',
            'capell:admin-clear-widgets-cache',
            'capell:admin-clear-configurators-cache',
            'filament:clear-cached-components',
        ],
    ],
    'nothing selected' => [[], [], []],
]);

it('rebuilds required package manifests through a fresh console when installing from HTTP', function (): void {
    $kernel = FakeConsoleKernel::bind();
    $this->processes->push(output: 'Capell package manifest cache created successfully.');

    ClearCachesAction::run(['packages'], $this->reporter);

    expect($kernel->calls)->toBe([])
        ->and($this->reporter->reports)->toContain('✓ Capell package cache rebuilt');
    expectFreshPackageCacheProcess($this->processes);
});

it('stops installation when the required package manifest rebuild fails', function (): void {
    FakeConsoleKernel::bind();
    $this->processes->push(exitCode: 1, errorOutput: 'Cannot write role manifests.');

    expect(fn (): mixed => ClearCachesAction::run(['packages'], $this->reporter))
        ->toThrow(RuntimeException::class, 'Unable to clear capell:package-cache; Cannot write role manifests.')
        ->and($this->reporter->reports)->not->toContain('✓ Capell package cache rebuilt');
    expectFreshPackageCacheProcess($this->processes);
});

it('skips the HTML cache clear while the HTML cache package is present but not installed', function (array $cacheKeys): void {
    // A package another extension requires through Composer registers its commands before
    // its migrations run, so clearing its cache would fail on the missing table.
    htmlCachePackageInstalled(false);
    $kernel = FakeConsoleKernel::bind(['capell:html-cache:clear' => true])
        ->returns('capell:html-cache:clear', new RuntimeException('SQLSTATE[HY000]: General error: 1 no such table: cached_model_urls'));

    withOptimizeClearEnabled(function () use ($cacheKeys): void {
        ClearCachesAction::run($cacheKeys, $this->reporter);
    });

    expect($kernel->calls)->not->toContain('capell:html-cache:clear')
        ->and($this->reporter->reports)->toContain('Skipped capell:html-cache:clear; capell-app/html-cache is not installed');
})->with([
    'the page cache alone' => [['page']],
    'every cache' => [['all']],
]);

it('sees an extension that was installed while the caches were being cleared', function (): void {
    CapellCore::registerPackage('vendor/installed-meanwhile');
    FakeConsoleKernel::bind();
    $reporter = new class implements ProgressReporter
    {
        #[Override]
        public function step(string $label): void {}

        #[Override]
        public function report(string $line): void
        {
            // Another process installs the extension after this one has already remembered the list.
            expect(CapellCore::getInstalledExtensionNames())->not->toContain('vendor/installed-meanwhile');
            CapellExtension::withoutEvents(fn (): CapellExtension => CapellExtension::query()->create([
                'composer_name' => 'vendor/installed-meanwhile',
                'status' => ExtensionStatusEnum::Enabled,
                'enabled_at' => now(),
                'installed_at' => now(),
            ]));
        }

        #[Override]
        public function error(string $line): void {}
    };

    ClearCachesAction::run(['config'], $reporter);

    expect(CapellCore::getInstalledExtensionNames())->toContain('vendor/installed-meanwhile');
});

it('reports each cache it clears', function (): void {
    $kernel = FakeConsoleKernel::bind();

    ClearCachesAction::run(['config'], $this->reporter);

    expect($kernel->calls)->toBe(['config:clear'])
        ->and($this->reporter->steps)->toHaveCount(1)
        ->and($this->reporter->reports)->toBe(['✓ Config cache cleared']);
});

it('executes a cache command for every individually advertised cache key', function (): void {
    $availableCommands = array_fill_keys(
        array_column(InstallCacheOptionCatalog::optionalOptions(), 'command'),
        true,
    );
    $availableCommands['capell:html-cache:clear'] = true;
    htmlCachePackageInstalled(true);
    $kernel = FakeConsoleKernel::bind($availableCommands);

    $advertisedCacheKeys = array_values(array_filter(
        array_keys([
            ...InstallCacheOptionCatalog::baseOptions(),
            ...InstallCacheOptionCatalog::optionalOptions(),
        ]),
        static fn (string $cacheKey): bool => $cacheKey !== 'all',
    ));

    ClearCachesAction::run($advertisedCacheKeys, new NullProgressReporter);

    expect($kernel->calls)->toEqualCanonicalizing([
        'capell:html-cache:clear',
        'config:clear',
        'view:clear',
        'capell:admin-clear-cache',
        'capell:clear-components-cache',
        'capell:admin-clear-widgets-cache',
        'capell:admin-clear-configurators-cache',
        'filament:clear-cached-components',
    ]);
});

it('runs optimize:clear outside testbench and reports success', function (): void {
    $kernel = FakeConsoleKernel::bind();

    withOptimizeClearEnabled(function (): void {
        ClearCachesAction::run(['all'], $this->reporter);
    });

    expect($kernel->calls)->toBe(['optimize:clear'])
        ->and($this->reporter->reports)->toContain('✓ All caches cleared');
    expectFreshPackageCacheProcess($this->processes);
});

it('retries optimize:clear in a fresh process when a hook command is undefined', function (): void {
    $kernel = FakeConsoleKernel::bind()
        ->returns('optimize:clear', new CommandNotFoundException('Command "filament:clear-cached-components" is not defined.'));
    $this->processes->push(output: 'All caches cleared.');

    withOptimizeClearEnabled(function (): void {
        ClearCachesAction::run(['all'], $this->reporter);
    });

    expect($this->processes->commands())->toBe([
        [...new RuntimeBinaryResolver()->php(), ...PhpMemoryLimit::arguments(), 'artisan', 'optimize:clear', '--no-interaction'],
        [...new RuntimeBinaryResolver()->php(), ...PhpMemoryLimit::arguments(), 'artisan', 'capell:package-cache', '--no-interaction'],
    ]);
    expect($kernel->calls)->toBe(['optimize:clear'])
        ->and($this->reporter->reports)
        ->toContain('→ optimize:clear ran in a fresh process')
        ->toContain('✓ All caches cleared');
});

it('reports a failed fresh optimize:clear retry without claiming success', function (int $exitCode, string $output, string $errorOutput, ?Throwable $throws, string $message): void {
    $kernel = FakeConsoleKernel::bind()->returns('optimize:clear', new CommandNotFoundException('Missing hook command'));
    $this->processes->push(exitCode: $exitCode, output: $output, errorOutput: $errorOutput, throws: $throws);

    withOptimizeClearEnabled(function () use ($message): void {
        expect(fn (): mixed => ClearCachesAction::run(['all'], $this->reporter))
            ->toThrow(RuntimeException::class, $message);
    });

    expectFreshOptimizeClearProcess($this->processes);
    expect($kernel->calls)->toBe(['optimize:clear'])
        ->and($this->reporter->reports)->not->toContain('✓ All caches cleared');
})->with([
    'output and error output' => [1, 'Clearing compiled views.', 'Fresh process cache store is offline.', null, "Unable to clear optimize:clear; Clearing compiled views.\nFresh process cache store is offline."],
    'blank output' => [12, " \n\t", '', null, 'Unable to clear optimize:clear; command exited with status 12'],
    'process exception' => [1, 'Clearing compiled views.', '', new RuntimeException('Process timed out'), "Unable to clear optimize:clear; Clearing compiled views.\nProcess timed out"],
]);

it('reports a failing optimize:clear outside testbench without a fresh-process retry', function (int|Throwable $result, string $output, string $message): void {
    $kernel = FakeConsoleKernel::bind()->returns('optimize:clear', $result, $output);

    withOptimizeClearEnabled(function () use ($message): void {
        expect(fn (): mixed => ClearCachesAction::run(['all'], $this->reporter))
            ->toThrow(RuntimeException::class, $message);
    });

    expect($kernel->calls)->toBe(['optimize:clear'])
        ->and($this->reporter->reports)->toContain($message)->not->toContain('✓ All caches cleared');
    $this->processes->assertNothingRan();
})->with([
    'exit code with output' => [1, 'Unable to delete bootstrap/cache/config.php', 'Unable to clear optimize:clear; Unable to delete bootstrap/cache/config.php'],
    'exit code with blank output' => [12, '', 'Unable to clear optimize:clear; command exited with status 12'],
    'exception' => [new RuntimeException('manifest cache is locked'), '', 'Unable to clear optimize:clear; manifest cache is locked'],
]);

it('reports and propagates a failing cache command', function (int|Throwable $result, string $output, string $message): void {
    $kernel = FakeConsoleKernel::bind()->returns('config:clear', $result, $output);

    expect(fn (): mixed => ClearCachesAction::run(['config'], $this->reporter))
        ->toThrow(RuntimeException::class, $message);

    expect($kernel->calls)->toBe(['config:clear'])
        ->and($this->reporter->reports)->toContain($message);
    $this->processes->assertNothingRan();
})->with([
    'exit code with output' => [1, 'Unable to delete bootstrap/cache/config.php', 'Unable to clear config:clear; Unable to delete bootstrap/cache/config.php'],
    'exit code with blank output' => [12, "  \n\t", 'Unable to clear config:clear; command exited with status 12'],
    'exception' => [new RuntimeException('cache store is offline'), '', 'Unable to clear config:clear; cache store is offline'],
    'undefined command is not retried in a fresh process' => [new CommandNotFoundException('Command "config:clear" is not defined.'), '', 'Unable to clear config:clear; Command "config:clear" is not defined.'],
]);

it('skips optional cache commands that are unavailable', function (): void {
    $kernel = FakeConsoleKernel::bind();

    ClearCachesAction::run(['page', 'filament-components'], $this->reporter);

    expect($kernel->calls)->toBe([])
        ->and($this->reporter->reports)
        ->toContain('Skipped capell:html-cache:clear; command is not available')
        ->toContain('Skipped filament:clear-cached-components; command is not available');
});
