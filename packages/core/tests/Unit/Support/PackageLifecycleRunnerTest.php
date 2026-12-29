<?php

declare(strict_types=1);

use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Support\Packages\PackageLifecycleRunner;
use Capell\Core\Tests\Support\Fixtures\Autoload\InvalidLifecycleAction;
use Capell\Core\Tests\Support\Fixtures\Autoload\LifecycleRecorderAction;
use Capell\Tests\Support\Fakes\FakeProcess;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;

use function Orchestra\Testbench\package_path;

beforeEach(function (): void {
    LifecycleRecorderAction::reset();
});

/**
 * @return array<string, string|false>
 */
function expectedFreshProcessEnvironment(): array
{
    $basePath = str_replace('\\', '/', base_path());
    $isTestbenchApplication = str_contains($basePath, 'testbench-skeletons')
        || str_contains($basePath, '/vendor/orchestra/testbench-core/laravel');

    $environment = [
        'APP_CONFIG_CACHE' => false,
        'APP_PACKAGES_CACHE' => false,
        'APP_SERVICES_CACHE' => false,
        'APP_ROUTES_CACHE' => false,
        'APP_EVENTS_CACHE' => false,
    ];

    return $isTestbenchApplication
        ? array_merge($environment, ['TESTBENCH_WORKING_PATH' => package_path()])
        : $environment;
}

it('runs lifecycle actions without requiring artisan command registration', function (): void {
    $package = new PackageData(
        name: 'vendor/action-package',
        type: PackageTypeEnum::Plugin,
    );

    resolve(PackageLifecycleRunner::class)->run(
        package: $package,
        phase: 'install',
        command: 'vendor:missing-install-command',
        actionClass: LifecycleRecorderAction::class,
        arguments: ['--force' => true],
        allowLegacyCommand: false,
    );

    expect(LifecycleRecorderAction::$calls)->toBe([
        [
            'package' => 'vendor/action-package',
            'arguments' => ['--force' => true],
        ],
    ]);
});

it('prefers lifecycle actions over legacy commands when fallback is allowed', function (): void {
    $legacyCommandRan = false;

    Artisan::command('vendor:legacy-install', function () use (&$legacyCommandRan): int {
        $legacyCommandRan = true;

        return 0;
    });

    $package = new PackageData(
        name: 'vendor/action-first-package',
        type: PackageTypeEnum::Plugin,
    );

    resolve(PackageLifecycleRunner::class)->run(
        package: $package,
        phase: 'install',
        command: 'vendor:legacy-install',
        actionClass: LifecycleRecorderAction::class,
        allowLegacyCommand: true,
    );

    expect($legacyCommandRan)->toBeFalse()
        ->and(LifecycleRecorderAction::$calls)->toHaveCount(1);
});

it('blocks legacy command only packages when fallback is not allowed', function (): void {
    $package = new PackageData(
        name: 'vendor/legacy-only-package',
        type: PackageTypeEnum::Plugin,
    );

    resolve(PackageLifecycleRunner::class)->run(
        package: $package,
        phase: 'install',
        command: 'vendor:legacy-install',
        actionClass: null,
        allowLegacyCommand: false,
    );
})->throws(RuntimeException::class, 'web-triggered package lifecycle work must use a lifecycle Action');

it('falls back to legacy commands when fallback is allowed', function (): void {
    $legacyCommandRan = false;

    Artisan::command('vendor:legacy-fallback-install', function () use (&$legacyCommandRan): int {
        $legacyCommandRan = true;

        return 0;
    });

    $package = new PackageData(
        name: 'vendor/legacy-package',
        type: PackageTypeEnum::Plugin,
    );

    resolve(PackageLifecycleRunner::class)->run(
        package: $package,
        phase: 'install',
        command: 'vendor:legacy-fallback-install',
        actionClass: null,
        allowLegacyCommand: true,
    );

    expect($legacyCommandRan)->toBeTrue();
});

it('runs a package command in a fresh process', function (bool $visible, bool $freshProcess): void {
    $ranHere = false;

    if ($visible) {
        Artisan::command('vendor:package-install', function () use (&$ranHere): int {
            $ranHere = true;

            return 0;
        });
    }

    $processes = FakeProcessFactory::bind()
        ->push(output: '{"commands":[{"name":"vendor:package-install"}]}')
        ->push();
    config(['capell.process.php_binary' => PHP_BINARY]);

    resolve(PackageLifecycleRunner::class)->run(
        package: new PackageData(name: 'vendor/dynamic-package', type: PackageTypeEnum::Plugin),
        phase: 'install',
        command: 'vendor:package-install',
        actionClass: null,
        arguments: ['--force' => true],
        allowLegacyCommand: true,
        freshProcess: $freshProcess,
    );

    $install = Arr::last($processes->processes);
    assert($install instanceof FakeProcess);

    expect($ranHere)->toBeFalse()
        ->and($install->command)->toBe([PHP_BINARY, base_path('artisan'), 'vendor:package-install', '--no-interaction', '--force'])
        ->and($install->hasRun())->toBeTrue()
        ->and($install->getTimeout())->toBeNull()
        ->and($install->getWorkingDirectory())->toBe(base_path())
        ->and($install->getEnv())->toEqual(expectedFreshProcessEnvironment());
})->with([
    'when the current artisan application cannot see it' => [false, false],
    'when the caller requires a clean application boot' => [true, true],
]);

it('throws does-not-exist and never runs the real command when the probe output omits the command', function (): void {
    $processes = FakeProcessFactory::bind()->byDefault(output: '{"commands":[{"name":"vendor:other-install"}]}');

    expect(fn () => resolve(PackageLifecycleRunner::class)->run(
        package: new PackageData(name: 'vendor/missing-command-package', type: PackageTypeEnum::Plugin),
        phase: 'install',
        command: 'vendor:missing-install',
        actionClass: null,
        allowLegacyCommand: true,
        freshProcess: true,
    ))->toThrow(RuntimeException::class, "'vendor:missing-install' does not exist");

    expect(collect($processes->commands())->flatten())->not->toContain('vendor:missing-install');
});

it('runs the real command and surfaces its own failure when the probe itself fails to boot', function (): void {
    FakeProcessFactory::bind()
        ->push(exitCode: 1)
        ->push(exitCode: 3, errorOutput: 'boot failure');

    expect(fn () => resolve(PackageLifecycleRunner::class)->run(
        package: new PackageData(name: 'vendor/probe-failure-package', type: PackageTypeEnum::Plugin),
        phase: 'install',
        command: 'vendor:boot-failure-install',
        actionClass: null,
        allowLegacyCommand: true,
        freshProcess: true,
    ))->toThrow(function (RuntimeException $exception): void {
        expect($exception->getMessage())->toContain('vendor:boot-failure-install', 'exit code 3', 'boot failure');
    });
});

it('rejects lifecycle classes that do not implement the package lifecycle contract', function (): void {
    $package = new PackageData(
        name: 'vendor/invalid-action-package',
        type: PackageTypeEnum::Plugin,
    );

    resolve(PackageLifecycleRunner::class)->run(
        package: $package,
        phase: 'install',
        command: null,
        actionClass: InvalidLifecycleAction::class,
    );
})->throws(RuntimeException::class, 'must implement');
