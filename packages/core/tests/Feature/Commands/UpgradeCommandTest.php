<?php

declare(strict_types=1);

use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\Upgrade\UpgradeRunEventLevel;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Models\UpgradeRunEvent;
use Capell\Core\Tests\Feature\Commands\Fixtures\TestUpgradeCommand;
use Capell\Core\Tests\Support\HostMigrationIsolation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(HostMigrationIsolation::setUp(app()));

    Artisan::registerCommand(new TestUpgradeCommand);

    $fakeSettingsMigrate = new class extends Command
    {
        protected $signature = 'settings:migrate {--force}';

        public function handle(): int
        {
            return 0;
        }
    };

    Artisan::registerCommand($fakeSettingsMigrate);
});

it('runs upgrade command successfully', function (): void {
    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../../tests/fixtures/upgrade-package'),
    );

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])->assertExitCode(0);

    $run = expectPresent(UpgradeRun::query()->latest('id')->first());

    expect($run)->toBeInstanceOf(UpgradeRun::class)
        ->and($run->status)->toBe(UpgradeRunStatus::Succeeded)
        ->and($run->options['no_clear_cache'] ?? null)->toBeTrue()
        ->and($run->events()->where('message', 'Capell upgrade completed successfully.')->exists())->toBeTrue();
});

it('keeps the cli command compatible before durable run tables exist', function (): void {
    Schema::dropIfExists('capell_upgrade_run_events');
    Schema::dropIfExists('capell_upgrade_runs');

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../../tests/fixtures/upgrade-package'),
    );

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])->assertExitCode(0);
});

it('skips packages without upgrade command', function (): void {
    CapellCore::registerPackage(
        name: 'test-no-upgrade',
    );

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])
        ->assertExitCode(0)
        ->doesntExpectOutputToContain('Package test-no-upgrade')
        ->expectsOutput('Upgrade complete!');
});

it('handles empty upgrade command strings', function (): void {
    CapellCore::registerPackage(
        name: 'test-empty',
    );
    CapellCore::getPackage('test-empty')->upgradeCommand = '';

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])
        ->doesntExpectOutputToContain('Package test-empty')
        ->assertExitCode(0);
});

it('runs the upgrade command of every package that has one', function (): void {
    foreach (['package-one', 'package-two'] as $name) {
        CapellCore::registerPackage(name: $name);
        CapellCore::getPackage($name)->upgradeCommand = 'test:upgrade';
    }

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])
        ->assertExitCode(0)
        ->expectsOutputToContain('Running package-one (test:upgrade)')
        ->expectsOutputToContain('Running package-two (test:upgrade)')
        ->expectsOutput('Upgrade complete!');
});

it('outputs package upgrade progress', function (): void {
    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../../tests/fixtures/upgrade-package'),
    );

    artisanCommand('capell:upgrade', [
        '--no-clear-cache' => true,
    ])
        ->expectsOutput('  Running test (test:upgrade)')
        ->assertExitCode(0);

    expect(UpgradeRunEvent::query()
        ->where('level', UpgradeRunEventLevel::Warning)
        ->where('message', 'like', '%legacy manifest upgrade command%')
        ->exists())->toBeTrue();
});

it('bypasses cache clearing with no-clear-cache option', function (): void {
    $clearConfig = new class extends Command
    {
        public bool $ran = false;

        protected $signature = 'config:clear';

        public function handle(): int
        {
            $this->ran = true;

            return 0;
        }
    };
    Artisan::registerCommand($clearConfig);

    artisanCommand('capell:upgrade', [
        '--skip-migrations' => true,
        '--skip-steps' => true,
        '--force' => true,
        '--caches' => 'config',
        '--no-clear-cache' => true,
    ])->assertExitCode(0)->run();

    expect($clearConfig->ran)->toBeFalse();
});

it('fails the upgrade when a selected cache clear command fails', function (): void {
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'config:clear';

        public function handle(): int
        {
            return 1;
        }
    });

    artisanCommand('capell:upgrade', [
        '--skip-migrations' => true,
        '--skip-steps' => true,
        '--force' => true,
        '--caches' => 'config',
    ])
        ->expectsOutputToContain('config:clear failed with exit code 1.')
        ->assertExitCode(1);
});

it('runs every tagged upgrade task on each complete upgrade', function (): void {
    $task = new class implements UpgradeTaskContract
    {
        public int $runs = 0;

        public function label(): string
        {
            return 'Refresh generated caches';
        }

        public function run(UpgradeContext $context): bool
        {
            $this->runs++;
            $context->addNote('Two caches were refreshed.');

            return true;
        }
    };
    app()->instance('test.upgrade-task', $task);
    app()->tag(['test.upgrade-task'], 'capell.upgrade-tasks');

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutput('  Running: Refresh generated caches')
        ->expectsOutput('    Two caches were refreshed.')
        ->assertExitCode(0);
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertExitCode(0);
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true, '--only-migrations' => true])->assertExitCode(0);

    expect($task->runs)->toBe(2);
});

it('fails the upgrade and keeps the version ledger when an upgrade task fails', function (): void {
    app()->instance('test.failing-upgrade-task', new class implements UpgradeTaskContract
    {
        public function label(): string
        {
            return 'Refresh generated caches';
        }

        public function run(UpgradeContext $context): bool
        {
            throw new RuntimeException('Permission refresh failed.');
        }
    });
    app()->tag(['test.failing-upgrade-task'], 'capell.upgrade-tasks');

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('Permission refresh failed.')
        ->expectsOutputToContain('One or more upgrade tasks failed.')
        ->assertExitCode(1);

    expect(UpgradeLogEntry::query()->where('type', 'version_snapshot')->exists())->toBeFalse()
        ->and(expectPresent(UpgradeRun::query()->latest('id')->first())->status)->toBe(UpgradeRunStatus::Failed);
});
