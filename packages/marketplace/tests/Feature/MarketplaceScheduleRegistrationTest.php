<?php

declare(strict_types=1);

use Capell\Marketplace\Jobs\RecordMarketplaceWorkerHeartbeatJob;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @return list<string> */
function scheduledMarketplaceCommands(): array
{
    return array_values(array_filter(array_map(
        static fn (Event $event): string => (string) $event->command,
        resolve(Schedule::class)->events(),
    ), static fn (string $command): bool => str_contains($command, 'capell:marketplace:')));
}

function containsScheduledCommand(string $needle): bool
{
    return array_any(scheduledMarketplaceCommands(), fn (string $command): bool => str_contains($command, $needle));
}

it('schedules the marketplace heartbeat so update detection does not depend on someone logging in', function (): void {
    expect(containsScheduledCommand('capell:marketplace:heartbeat'))->toBeTrue();
});

it('does not schedule automatic updates unless the site has opted in', function (): void {
    expect(containsScheduledCommand('capell:marketplace:auto-update'))->toBeFalse();
});

it('registers the heartbeat and auto-update commands with artisan', function (): void {
    expect(array_keys(Artisan::all()))
        ->toContain('capell:marketplace:heartbeat')
        ->toContain('capell:marketplace:auto-update');
});

it('lets one worker probe wait, however long no worker comes for it', function (): void {
    if (! Schema::hasTable('jobs')) {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    config([
        'capell-marketplace.marketplace.operations_queue_connection' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
    ]);
    $probe = array_find(
        resolve(Schedule::class)->events(),
        static fn (Event $event): bool => $event->description === RecordMarketplaceWorkerHeartbeatJob::class,
    );
    assert($probe instanceof Event);

    for ($minute = 0; $minute < 5; $minute++) {
        $this->travel(61)->seconds();

        if ($probe->filtersPass(app())) {
            $probe->run(app());
        }
    }

    expect(DB::table('jobs')->count())->toBe(1);

    // Once a worker has taken it, the next minute asks again.
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp()]);

    expect($probe->filtersPass(app()))->toBeTrue();
});
