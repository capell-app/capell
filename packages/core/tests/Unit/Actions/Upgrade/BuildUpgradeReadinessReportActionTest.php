<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\BuildUpgradeReadinessReportAction;
use Capell\Core\Enums\Upgrade\UpgradeReadinessResult;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('blocks queued admin upgrades when the queue driver is sync', function (): void {
    config(['queue.default' => 'sync']);

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Queue connection "sync" uses the sync driver');
});

it('blocks queued admin upgrades when a differently named queue connection uses the sync driver', function (): void {
    // Bug caught: only a connection literally named "sync" was refused, so a connection
    // named "web" with the sync driver passed and the upgrade ran inside the web request.
    config(['queue.default' => 'web', 'queue.connections.web' => ['driver' => 'sync']]);

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Queue connection "web" uses the sync driver');
});

it('blocks database queue upgrades when a differently named connection has no jobs table', function (): void {
    // Bug caught: the jobs table was only checked for a connection named "database" and
    // under the default table name, so a renamed connection with a missing table passed.
    config([
        'queue.default' => 'operations',
        'queue.connections.operations' => ['driver' => 'database', 'table' => 'missing_operations_jobs', 'queue' => 'default', 'retry_after' => 90],
    ]);

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('"missing_operations_jobs" table is missing');
});

it('blocks database queue upgrades when the jobs table is missing', function (): void {
    config(['queue.default' => 'database']);
    Schema::dropIfExists('jobs');

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Queue connection "database" uses the database driver, but its "jobs" table is missing');
});

it('passes readiness checks for an asynchronous queue driver', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::Ready)
        ->and($report->errors)->toBe([]);
});

it('blocks queued upgrades when the readiness cache lock is already held', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);
    $lock = new DatabaseUpgradeLock;
    $token = $lock->acquire('capell:upgrade', 60);

    expect($token)->not->toBeNull();

    $report = BuildUpgradeReadinessReportAction::run();

    $lock->release('capell:upgrade', (string) $token);

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Upgrade coordination lock is already held');
});

it('passes the database queue table check when jobs table exists', function (): void {
    config(['queue.default' => 'database']);

    Schema::dropIfExists('jobs');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    $report = BuildUpgradeReadinessReportAction::run();

    expect(implode("\n", $report->errors))->not->toContain('jobs');
});

it('says nothing about a legacy manifest upgrade command that is not registered', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../../../tests/fixtures/upgrade-package'),
    );

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::Ready)
        ->and($report->errors)->toBe([])
        ->and(implode("\n", $report->warnings))->not->toContain('test:upgrade');
});

it('warns when a package still runs a registered legacy manifest upgrade command', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);
    Artisan::command('test:upgrade', fn (): int => 0);

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../../../tests/fixtures/upgrade-package'),
    );

    $report = BuildUpgradeReadinessReportAction::run();

    expect(implode("\n", $report->warnings))
        ->toContain('package still uses an older update step')
        ->not->toContain('test:upgrade')
        ->not->toContain('UpgradeStepContract');
});

it('blocks queued upgrades when operation tables are missing', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);
    Schema::dropIfExists('capell_upgrade_run_events');
    Schema::dropIfExists('capell_upgrade_runs');

    $report = BuildUpgradeReadinessReportAction::run();

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Upgrade operation tables are missing');
});

it('blocks queued upgrades when database connectivity fails', function (): void {
    $originalDefaultConnection = config('database.default');

    config([
        'queue.default' => 'array',
        'database.default' => 'capell_upgrade_broken',
        'database.connections.capell_upgrade_broken' => [
            'driver' => 'sqlite',
            'database' => '/definitely/missing/capell-upgrade.sqlite',
            'prefix' => '',
        ],
    ]);

    DB::purge('capell_upgrade_broken');

    try {
        $report = BuildUpgradeReadinessReportAction::run();
    } finally {
        config(['database.default' => $originalDefaultConnection]);
        DB::purge('capell_upgrade_broken');
    }

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Database connection failed');
});

it('blocks queued upgrades when the migration lock path is not writable', function (): void {
    config(['queue.default' => 'background', 'queue.connections.background' => ['driver' => 'array']]);

    $originalStoragePath = storage_path();
    $storagePath = tempnam(sys_get_temp_dir(), 'capell-upgrade-readiness-');

    app()->useStoragePath($storagePath);

    try {
        $report = BuildUpgradeReadinessReportAction::run();
    } finally {
        app()->useStoragePath($originalStoragePath);
        if (is_string($storagePath) && file_exists($storagePath)) {
            unlink($storagePath);
        }
    }

    expect($report->result)->toBe(UpgradeReadinessResult::ManualRequired)
        ->and(implode("\n", $report->errors))->toContain('Migration lock path is not writable');
});
