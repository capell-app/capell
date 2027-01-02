<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\ClearStoppedUpgradeAction;
use Capell\Core\Actions\Upgrade\CreateUpgradeRunAction;
use Capell\Core\Console\Commands\UpgradeCommand;
use Capell\Core\Data\Upgrade\UpgradeReadinessReportData;
use Capell\Core\Data\UpgradeRunOptions;
use Capell\Core\Enums\Upgrade\UpgradeReadinessResult;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Tests\Support\HostMigrationIsolation;
use Capell\Core\Tests\Support\StoppedUpgrade;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(HostMigrationIsolation::setUp(app()));

    Artisan::command('settings:migrate {--force}', fn (): int => Command::SUCCESS)->describe('stub');
    Artisan::command('optimize:clear', fn (): int => Command::SUCCESS)->describe('stub');
});

afterEach(function (): void {
    app()->maintenanceMode()->deactivate();
    StoppedUpgrade::tidyUp();
});

function upgradeThatNeverEnded(): UpgradeRun
{
    return CreateUpgradeRunAction::run(
        options: new UpgradeRunOptions(force: true),
        readiness: new UpgradeReadinessReportData(result: UpgradeReadinessResult::Ready, checks: [], warnings: [], errors: []),
        status: UpgradeRunStatus::Running,
        manualCommands: [],
        userId: null,
    );
}

it('does the upgrade that a killed one left undone, says so, and closes the killed one in the history', function (): void {
    // A script can start the next one within the same second.
    $this->freezeSecond();
    $killed = upgradeThatNeverEnded();
    StoppedUpgrade::onThisServer();

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('was stopped before it ended')
        ->assertSuccessful();

    expect($killed->refresh()->status)->toBe(UpgradeRunStatus::Failed)
        ->and(UpgradeRun::query()->latest('id')->value('status'))->toBe(UpgradeRunStatus::Succeeded)
        ->and(new DatabaseUpgradeLock()->isHeld('capell:upgrade'))->toBeFalse();
});

it('closes an upgrade in the history whose lock went away earlier, and leaves one that has just started', function (): void {
    $longGone = upgradeThatNeverEnded();
    $longGone->forceFill(['started_at' => now()->subHour()])->save();
    $justStarted = upgradeThatNeverEnded();

    ClearStoppedUpgradeAction::run();

    expect($longGone->refresh()->status)->toBe(UpgradeRunStatus::Failed)
        ->and($justStarted->refresh()->status)->toBe(UpgradeRunStatus::Running);
});

it('refuses beside an upgrade on another server until a person frees exactly that lock', function (): void {
    $elsewhere = upgradeThatNeverEnded();
    $id = StoppedUpgrade::onAnotherServer('web-2');

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('--free-lock=' . $id)
        ->assertFailed();
    artisanCommand('capell:upgrade', ['--free-lock' => 'deadbeef'])->assertFailed();

    expect($elsewhere->refresh()->status)->toBe(UpgradeRunStatus::Running)
        ->and(DB::table(DatabaseUpgradeLock::TABLE)->count())->toBe(1);

    artisanCommand('capell:upgrade', ['--free-lock' => $id])->assertSuccessful();

    expect($elsewhere->refresh()->status)->toBe(UpgradeRunStatus::Failed);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();
});

it('does not free the lock of an upgrade that still works', function (): void {
    $lock = new DatabaseUpgradeLock;
    $token = (string) $lock->acquire('capell:upgrade', 60);

    artisanCommand('capell:upgrade', ['--free-lock' => (string) $lock->holder('capell:upgrade')?->id()])->assertFailed();

    expect($lock->isHeld('capell:upgrade'))->toBeTrue();

    $lock->release('capell:upgrade', $token);
});

it('leaves a closed site closed and names the next command', function (): void {
    app()->maintenanceMode()->activate([]);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('php artisan up')
        ->assertSuccessful();

    expect(app()->isDownForMaintenance())->toBeTrue();
});

it('says that the site stays closed when the upgrade did not finish', function (): void {
    app()->maintenanceMode()->activate([]);

    artisanCommand('capell:upgrade', ['--force' => true, '--force-step' => ['no-such-step']])
        ->expectsOutputToContain('The site stays closed')
        ->assertFailed();

    expect(app()->isDownForMaintenance())->toBeTrue();
});

it('leaves the next command to the program that runs it as one of its steps', function (): void {
    app()->maintenanceMode()->activate([]);
    putenv(UpgradeCommand::STEP_OF_ANOTHER_PROGRAM . '=1');

    try {
        artisanCommand('capell:upgrade', ['--force' => true, '--force-step' => ['no-such-step']])
            ->doesntExpectOutputToContain('The site stays closed')
            ->assertFailed();
    } finally {
        putenv(UpgradeCommand::STEP_OF_ANOTHER_PROGRAM);
    }
});

it('says nothing about a site that is open', function (): void {
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->doesntExpectOutputToContain('php artisan up')
        ->assertSuccessful();
});
