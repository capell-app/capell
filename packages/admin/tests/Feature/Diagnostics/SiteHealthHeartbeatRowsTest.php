<?php

declare(strict_types=1);

use Capell\Admin\Actions\Diagnostics\BuildProductionEnvironmentDiagnosticsAction;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    $this->originalEnvironment = app()->environment();
    Config::set('queue.default', 'redis');
    Config::set('queue.connections.redis', ['driver' => 'redis', 'queue' => 'default']);
    Config::set('capell.health.queues', []);
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);
    Cache::forget(QueueHeartbeat::cacheKey('redis', 'default'));
});

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => $this->originalEnvironment);
});

function siteHealthRow(string $label): DiagnosticCheckData
{
    $row = new Collection(BuildProductionEnvironmentDiagnosticsAction::run())->firstWhere('label', $label);

    expect($row)->toBeInstanceOf(DiagnosticCheckData::class);

    return $row;
}

function runSiteHealthInProduction(): void
{
    app()->detectEnvironment(static fn (): string => 'production');
}

function markCoreInstalledMinutesAgo(int $minutes): void
{
    CapellExtension::query()->updateOrCreate(
        ['composer_name' => 'capell-app/core'],
        ['name' => 'Capell Core', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()->subMinutes($minutes), 'is_paid_marketplace_extension' => false],
    );
}

it('shows the scheduler green with the last run when the heartbeat is fresh', function (): void {
    runSiteHealthInProduction();
    resolve(SchedulerHeartbeat::class)->record();
    $this->travel(3)->minutes();

    expect(siteHealthRow('Scheduler'))
        ->status->toBe('green')
        ->detail->toBe('The scheduler last ran 3 minutes ago.')
        ->remediation->toBeNull();
});

it('shows the scheduler red in production when the heartbeat is 20 minutes old', function (): void {
    runSiteHealthInProduction();
    resolve(SchedulerHeartbeat::class)->record();
    $this->travel(20)->minutes();

    expect(siteHealthRow('Scheduler'))
        ->status->toBe('red')
        ->detail->toContain('The scheduler last ran 20 minutes ago.')
        ->remediation->toContain('schedule:run');
});

it('shows a stale scheduler amber outside production', function (): void {
    app()->detectEnvironment(static fn (): string => 'local');
    resolve(SchedulerHeartbeat::class)->record();
    $this->travel(20)->minutes();

    expect(siteHealthRow('Scheduler')->status)->toBe('amber');
});

it('shows the scheduler amber when no run is recorded on a site installed in the last 15 minutes', function (): void {
    runSiteHealthInProduction();
    markCoreInstalledMinutesAgo(5);

    expect(siteHealthRow('Scheduler'))
        ->status->toBe('amber')
        ->detail->toContain('No scheduler run has been recorded yet.');
});

it('shows the scheduler red when no run is recorded on a production site installed an hour ago', function (): void {
    runSiteHealthInProduction();
    markCoreInstalledMinutesAgo(60);

    expect(siteHealthRow('Scheduler'))
        ->status->toBe('red')
        ->detail->toContain('No scheduler run has been recorded yet.');
});

it('shows the queue worker green when the worker took a heartbeat job recently', function (): void {
    runSiteHealthInProduction();
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');

    expect(siteHealthRow('Queue worker'))
        ->status->toBe('green')
        ->detail->toContain('default');
});

it('shows the queue worker red naming the queue when its heartbeat is stale while the scheduler runs', function (): void {
    runSiteHealthInProduction();
    resolve(QueueHeartbeat::class)->record('redis', 'default');
    $this->travel(20)->minutes();
    resolve(SchedulerHeartbeat::class)->record();

    expect(siteHealthRow('Queue worker'))
        ->status->toBe('red')
        ->detail->toContain('No queue worker has taken a heartbeat job from default')
        ->remediation->toContain('queue:work');
});

it('leaves a stopped scheduler to its own row, and only notes that the queue worker could not be measured', function (): void {
    runSiteHealthInProduction();
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');
    $this->travel(20)->minutes();

    expect(siteHealthRow('Queue worker'))
        ->status->toBe(DiagnosticCheckData::NOT_MEASURED)
        ->detail->toContain('scheduler is stopped')
        ->and(siteHealthRow('Scheduler')->status)->toBe('red');
});
