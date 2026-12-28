<?php

declare(strict_types=1);

use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Actions\Diagnostics\DispatchQueueHeartbeatsAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Jobs\Diagnostics\RecordQueueHeartbeatJob;
use Capell\Core\Support\Diagnostics\Checks\QueueWorkerCheck;
use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArgvInput;

beforeEach(function (): void {
    $this->originalEnvironment = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');

    Config::set('queue.default', 'redis');
    Config::set('queue.connections.redis', ['driver' => 'redis', 'queue' => 'default']);
    Config::set('queue.connections.sync', ['driver' => 'sync']);
    Config::set('capell.health.queues', []);
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);
    Cache::forget(QueueHeartbeat::cacheKey('redis', 'default'));
    Cache::forget(QueueHeartbeat::MEMORY_KEY_PREFIX . 'redis:default');
});

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => $this->originalEnvironment);
});

function queueWorkerResult(): DoctorCheckResultData
{
    return resolve(QueueWorkerCheck::class)->check();
}

it('passes when the worker took a heartbeat job from the default queue recently', function (): void {
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');

    $result = queueWorkerResult();

    expect($result->passed)->toBeTrue()
        ->and($result->id)->toBe('core.queue.worker')
        ->and($result->severity)->toBe(DoctorCheckSeverity::Warning)
        ->and($result->evidence['state'])->toBe(QueueWorkerCheck::STATE_HEALTHY)
        ->and($result->evidence['queues'])->toBe(['default']);
});

it('warns naming the queue when its heartbeat is stale while the scheduler runs', function (): void {
    resolve(QueueHeartbeat::class)->record('redis', 'default');
    $this->travel(20)->minutes();
    resolve(SchedulerHeartbeat::class)->record();

    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and($result->isCriticalFailure())->toBeFalse()
        ->and($result->evidence['state'])->toBe(QueueWorkerCheck::STATE_STOPPED)
        ->and(array_keys($result->evidence['stale_queues']))->toBe(['default'])
        ->and($result->message)->toContain('No queue worker has taken a heartbeat job from default')
        ->and($result->remediation)->toContain('queue:work');
});

it('warns about a monitored queue that never recorded a heartbeat once its first job is 15 minutes old, named with its connection', function (): void {
    Config::set('queue.connections.marketplace', ['driver' => 'redis', 'queue' => 'marketplace']);
    Config::set('capell.health.queues', ['default', 'marketplace:installs']);
    Cache::forget(QueueHeartbeat::DISPATCHED_KEY_PREFIX . 'marketplace:installs');
    resolve(QueueHeartbeat::class)->markDispatched('marketplace', 'installs');
    $this->travel(10)->minutes();
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');

    expect(queueWorkerResult()->passed)->toBeTrue();

    $this->travel(10)->minutes();
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');

    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and(array_keys($result->evidence['stale_queues']))->toBe(['marketplace:installs']);
});

it('leaves the stopped scheduler to the hosting check when both heartbeats are stale', function (): void {
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');
    $this->travel(20)->minutes();

    $result = queueWorkerResult();

    expect($result->passed)->toBeTrue()
        ->and($result->evidence['state'])->toBe(QueueWorkerCheck::STATE_SCHEDULER_STOPPED)
        ->and($result->evidence['stale_queues'])->toBe([])
        ->and($result->message)->toContain('scheduler is stopped');
});

it('warns on the database driver when an unreserved job has waited 20 minutes', function (): void {
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database', ['driver' => 'database', 'table' => 'queue_worker_check_jobs', 'queue' => 'default']);
    Schema::dropIfExists('queue_worker_check_jobs');
    Schema::create('queue_worker_check_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    $twentyMinutesAgo = now()->subMinutes(20)->getTimestamp();
    DB::table('queue_worker_check_jobs')->insert([
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $twentyMinutesAgo, 'created_at' => $twentyMinutesAgo],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $twentyMinutesAgo, 'available_at' => $twentyMinutesAgo, 'created_at' => $twentyMinutesAgo],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
    ]);
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('database', 'default');

    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and($result->evidence['waiting_jobs'])->toBe(['default' => 1])
        ->and($result->evidence['stale_queues'])->toBe([])
        ->and($result->message)->toContain('Jobs have waited more than 15 minutes for a worker on default (1).');
});

it('warns on the database driver when an unreserved job has waited 20 minutes and the scheduler heartbeat is stale too', function (): void {
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database', ['driver' => 'database', 'table' => 'queue_worker_check_jobs', 'queue' => 'default']);
    Schema::dropIfExists('queue_worker_check_jobs');
    Schema::create('queue_worker_check_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    resolve(SchedulerHeartbeat::class)->record();
    $this->travel(20)->minutes();
    $twentyMinutesAgo = now()->subMinutes(20)->getTimestamp();
    DB::table('queue_worker_check_jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $twentyMinutesAgo, 'created_at' => $twentyMinutesAgo,
    ]);

    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and($result->evidence['state'])->toBe(QueueWorkerCheck::STATE_STOPPED)
        ->and($result->evidence['scheduler_heartbeat_at'])->not->toBeNull()
        ->and($result->evidence['stale_queues'])->toBe([])
        ->and($result->evidence['waiting_jobs'])->toBe(['default' => 1])
        ->and($result->message)->toContain('Jobs have waited more than 15 minutes for a worker on default (1).');
});

it('names a monitored queue on a connection config/queue.php does not define, and still checks the others', function (): void {
    Config::set('capell.health.queues', ['default', 'markteplace:installs']);
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');

    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and($result->isCriticalFailure())->toBeFalse()
        ->and($result->evidence['state'])->toBe(QueueWorkerCheck::STATE_STOPPED)
        ->and($result->evidence['queues'])->toBe(['default'])
        ->and($result->evidence['unknown_connections'])->toBe(['markteplace:installs'])
        ->and($result->message)->toContain('CAPELL_HEALTH_QUEUES names markteplace:installs on a queue connection that config/queue.php does not define');
});

it('skips an unknown connection and keeps sending beats to the other queues when one refuses its job', function (): void {
    Config::set('capell.health.queues', ['markteplace:installs', 'broken:installs', 'quiet:default']);
    Config::set('queue.connections.broken', ['driver' => 'exploding']);
    Config::set('queue.connections.quiet', ['driver' => 'null']);
    resolve(QueueManager::class)->addConnector('exploding', static fn (): never => throw new RuntimeException('connector refused'));
    Exceptions::fake();

    $dispatched = DispatchQueueHeartbeatsAction::run();

    expect($dispatched)->toBe(1)
        ->and(resolve(QueueHeartbeat::class)->firstDispatchedAt('quiet', 'default'))->not->toBeNull()
        ->and(resolve(QueueHeartbeat::class)->firstDispatchedAt('broken', 'installs'))->not->toBeNull()
        ->and(resolve(QueueHeartbeat::class)->firstDispatchedAt('markteplace', 'installs'))->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'connector refused');
});

it('does not flood a queue: a second beat within ten minutes adds no job, and one after the unique window does', function (): void {
    Queue::fake();
    Config::set('capell.health.queues', ['default', 'marketplace:installs']);
    Config::set('queue.connections.marketplace', ['driver' => 'redis', 'queue' => 'marketplace']);
    $event = collect(resolve(Schedule::class)->events())
        ->first(fn (Event $event): bool => $event->description === QueueHeartbeat::SCHEDULE_NAME);

    $event?->run(app());
    $event?->run(app());

    Queue::assertPushed(RecordQueueHeartbeatJob::class, 2);

    $this->travel(11)->minutes();
    $event?->run(app());

    Queue::assertPushed(RecordQueueHeartbeatJob::class, 4);
});

it('does not check the worker outside production or on the sync driver', function (): void {
    app()->detectEnvironment(static fn (): string => 'local');

    expect(queueWorkerResult()->evidence['state'])->toBe(QueueWorkerCheck::STATE_NOT_CHECKED);

    app()->detectEnvironment(static fn (): string => 'production');
    Config::set('queue.default', 'sync');

    expect(queueWorkerResult())
        ->passed->toBeTrue()
        ->evidence->toMatchArray(['state' => QueueWorkerCheck::STATE_SYNC]);
});

it('runs as part of the doctor report', function (): void {
    app()->detectEnvironment(fn (): string => $this->originalEnvironment);

    $report = BuildDoctorReportAction::run(includePackageDoctors: false);

    expect($report->checks->firstWhere('id', 'core.queue.worker'))->not->toBeNull();
});

it('schedules a heartbeat job onto every monitored queue except sync ones, and the job records the beat', function (): void {
    Queue::fake();
    Config::set('capell.health.queues', ['default', 'marketplace:installs', 'sync:inline']);
    Config::set('queue.connections.marketplace', ['driver' => 'redis', 'queue' => 'marketplace']);

    $event = collect(resolve(Schedule::class)->events())
        ->first(fn (Event $event): bool => $event->description === QueueHeartbeat::SCHEDULE_NAME);

    expect($event)->toBeInstanceOf(Event::class)
        ->and($event?->expression)->toBe('*/5 * * * *');

    $event?->run(app());

    Queue::assertPushed(RecordQueueHeartbeatJob::class, 2);
    Queue::assertPushed(RecordQueueHeartbeatJob::class, fn (RecordQueueHeartbeatJob $job): bool => $job->connection === 'redis' && $job->queue === 'default');
    Queue::assertPushed(RecordQueueHeartbeatJob::class, fn (RecordQueueHeartbeatJob $job): bool => $job->connection === 'marketplace' && $job->queue === 'installs');

    new RecordQueueHeartbeatJob('marketplace', 'installs')->handle(resolve(QueueHeartbeat::class));

    expect(resolve(QueueHeartbeat::class)->lastBeatAt('marketplace', 'installs'))->not->toBeNull();
});

it('warns when a worker holds nearly all the memory it may use', function (int $used, int $limit, bool $passed): void {
    resolve(SchedulerHeartbeat::class)->record();
    resolve(QueueHeartbeat::class)->record('redis', 'default');
    resolve(QueueHeartbeat::class)->recordMemory('redis', 'default', $used, $limit);

    $result = queueWorkerResult();

    expect($result->passed)->toBe($passed)
        ->and($result->evidence['state'])->toBe($passed ? QueueWorkerCheck::STATE_HEALTHY : QueueWorkerCheck::STATE_SHORT_OF_MEMORY)
        ->and($result->remediation === null)->toBe($passed);

    if (! $passed) {
        expect($result->message)->toContain(sprintf('default (%d of %d MB)', $used, $limit))
            ->and($result->remediation)->toContain('--memory=512')
            ->and($result->isCriticalFailure())->toBeFalse();
    }
})->with([
    "many extensions and Laravel's own limit" => [110, 128, false],
    'past the limit' => [140, 128, false],
    'the limit the guide prints' => [110, 512, true],
]);

it('reads the limit a worker was started with', function (array $arguments, ?int $limit): void {
    expect(QueueHeartbeat::workerMemoryLimit(new ArgvInput($arguments)))->toBe($limit);
})->with([
    'none given' => [['artisan', 'queue:work', '--tries=3'], 128],
    'with an equals sign' => [['artisan', 'queue:work', '--memory=512'], 512],
    'as the next word' => [['artisan', 'queue:work', '--memory', '256'], 256],
    "a share of PHP's limit" => [['artisan', 'queue:work', '--memory=80%'], null],
    'another process' => [['artisan', 'horizon:work', '--memory=512'], null],
    'no limit' => [['artisan', 'queue:work', '--memory=0'], null],
]);

it('lets the heartbeat job record what its worker holds', function (): void {
    new RecordQueueHeartbeatJob('redis', 'default')->handle(resolve(QueueHeartbeat::class), new ArgvInput(['artisan', 'queue:work', '--memory=512']));

    $memory = resolve(QueueHeartbeat::class)->memory('redis', 'default');

    assert($memory !== null);

    expect($memory['limit'])->toBe(512)->and($memory['used'])->toBeGreaterThan(0);
});

it('forgets the figure of an earlier worker when the limit of this one cannot be read', function (): void {
    $heartbeat = resolve(QueueHeartbeat::class);
    $heartbeat->recordMemory('redis', 'default', 110, 128);

    new RecordQueueHeartbeatJob('redis', 'default')->handle($heartbeat, new ArgvInput(['artisan', 'horizon:work']));

    expect($heartbeat->memory('redis', 'default'))->toBeNull();
});

it('warns outside production when jobs wait and nothing works on them, and names the command', function (): void {
    app()->detectEnvironment(static fn (): string => 'local');
    Config::set('queue.default', 'database');
    Config::set('queue.connections.database', ['driver' => 'database', 'table' => 'queue_worker_check_jobs', 'queue' => 'default']);
    Schema::dropIfExists('queue_worker_check_jobs');
    Schema::create('queue_worker_check_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    DB::table('queue_worker_check_jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ]);

    // A job that has just been queued says nothing about the worker.
    expect(queueWorkerResult()->passed)->toBeTrue();

    $this->travel(20)->minutes();
    $result = queueWorkerResult();

    expect($result->passed)->toBeFalse()
        ->and($result->isCriticalFailure())->toBeFalse()
        ->and($result->evidence['waiting_jobs'])->toBe(['default' => 1])
        ->and($result->remediation)->toContain('php artisan queue:work');

    // A worker takes the job.
    DB::table('queue_worker_check_jobs')->delete();

    expect(queueWorkerResult()->passed)->toBeTrue();
});
