<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;

/**
 * Evidence that a queue worker is taking jobs from each monitored queue.
 *
 * Core's schedule dispatches a small job onto every monitored queue every
 * five minutes, and the worker that runs it records a timestamp here. A
 * missing or stale timestamp while the scheduler is running means nothing is
 * working that queue, which on its own looks like a site that works: pages
 * render while publishing, cache refreshes and installs wait for ever. The
 * timestamps live in the default cache store, so every node reads the same
 * value when that store is shared.
 */
final readonly class QueueHeartbeat
{
    public const string CACHE_KEY_PREFIX = 'capell:queue:heartbeat:';

    public const string DISPATCHED_KEY_PREFIX = 'capell:queue:heartbeat-dispatched:';

    public const string MEMORY_KEY_PREFIX = 'capell:queue:heartbeat-memory:';

    /** Laravel's own limit for a worker started without --memory. */
    public const int DEFAULT_WORKER_MEMORY_MB = 128;

    public const string SCHEDULE_NAME = 'capell:queue-heartbeat';

    /** Three missed five-minute beats before the worker is reported as stopped. */
    public const int STALE_AFTER_SECONDS = 900;

    public function __construct(private Repository $cache) {}

    public static function cacheKey(string $connection, string $queue): string
    {
        return self::CACHE_KEY_PREFIX . $connection . ':' . $queue;
    }

    public static function defaultConnection(): string
    {
        $connection = config('queue.default', 'sync');

        return is_string($connection) && $connection !== '' ? $connection : 'sync';
    }

    public static function driver(string $connection): string
    {
        $driver = config(sprintf('queue.connections.%s.driver', $connection), $connection);

        return is_string($driver) && $driver !== '' ? $driver : $connection;
    }

    /**
     * Whether config/queue.php defines the connection. A typo in
     * CAPELL_HEALTH_QUEUES names one it does not, which can take no job.
     */
    public static function isConfigured(string $connection): bool
    {
        return is_array(config('queue.connections.' . $connection));
    }

    /** How a monitored queue is named to the operator: the queue alone on the default connection. */
    public static function displayName(string $connection, string $queue): string
    {
        return $connection === self::defaultConnection() ? $queue : $connection . ':' . $queue;
    }

    /**
     * The --memory a `queue:work` command line gives its worker, in megabytes. Null for any other process, for no
     * limit (0) and for a limit that is no plain number.
     */
    public static function workerMemoryLimit(ArgvInput $input): ?int
    {
        if ($input->getFirstArgument() !== 'queue:work') {
            return null;
        }

        $limit = $input->getParameterOption('--memory', (string) self::DEFAULT_WORKER_MEMORY_MB);

        return is_string($limit) && ctype_digit($limit) && (int) $limit > 0 ? (int) $limit : null;
    }

    /**
     * Notes when the first heartbeat job was sent to a queue, so a queue that
     * has never recorded a beat is only reported once a worker has had the
     * whole staleness window to take one, for example after an upgrade.
     */
    public function markDispatched(string $connection, string $queue): void
    {
        try {
            $this->cache->add(self::DISPATCHED_KEY_PREFIX . $connection . ':' . $queue, CarbonImmutable::now()->getTimestamp());
        } catch (Throwable) {
            // An unwritable cache is reported by the cache checks.
        }
    }

    public function firstDispatchedAt(string $connection, string $queue): ?CarbonImmutable
    {
        return $this->timestampAt(self::DISPATCHED_KEY_PREFIX . $connection . ':' . $queue);
    }

    public function record(string $connection, string $queue): void
    {
        $this->cache->forever(self::cacheKey($connection, $queue), CarbonImmutable::now()->getTimestamp());
    }

    /** What the worker held, and the limit it was started with, both in megabytes. */
    public function recordMemory(string $connection, string $queue, int $used, int $limit): void
    {
        $this->cache->forever(self::MEMORY_KEY_PREFIX . $connection . ':' . $queue, $used . '/' . $limit);
    }

    public function forgetMemory(string $connection, string $queue): void
    {
        $this->cache->forget(self::MEMORY_KEY_PREFIX . $connection . ':' . $queue);
    }

    /** @return array{used: int, limit: int}|null */
    public function memory(string $connection, string $queue): ?array
    {
        try {
            $recorded = $this->cache->get(self::MEMORY_KEY_PREFIX . $connection . ':' . $queue);
        } catch (Throwable) {
            return null;
        }

        return is_string($recorded) && preg_match('/^(\d+)\/(\d+)$/', $recorded, $parts) === 1
            ? ['used' => (int) $parts[1], 'limit' => (int) $parts[2]]
            : null;
    }

    /**
     * Null when no beat was recorded or the cache cannot be read. An unreadable
     * cache is reported by the cache checks.
     */
    public function lastBeatAt(string $connection, string $queue): ?CarbonImmutable
    {
        return $this->timestampAt(self::cacheKey($connection, $queue));
    }

    public function isStale(CarbonImmutable $beatAt): bool
    {
        return $beatAt->diffInSeconds(CarbonImmutable::now()) > self::STALE_AFTER_SECONDS;
    }

    /**
     * The queues named in capell.health.queues, each either a queue on the
     * default connection ("default") or a connection and queue
     * ("redis:marketplace"). With none named, the default connection's own
     * queue is monitored.
     *
     * @return list<array{connection: string, queue: string}>
     */
    public function monitoredQueues(): array
    {
        $defaultConnection = self::defaultConnection();
        $configured = config('capell.health.queues', []);
        $entries = array_values(array_filter(
            array_map(
                static fn (mixed $entry): string => is_string($entry) ? trim($entry) : '',
                is_array($configured) ? $configured : [],
            ),
            static fn (string $entry): bool => $entry !== '',
        ));

        if ($entries === []) {
            $entries = [$this->defaultQueueName($defaultConnection)];
        }

        $queues = [];

        foreach ($entries as $entry) {
            [$connection, $queue] = str_contains($entry, ':')
                ? explode(':', $entry, 2)
                : [$defaultConnection, $entry];
            if ($connection === '') {
                continue;
            }

            if ($queue === '') {
                continue;
            }

            $queues[$connection . ':' . $queue] = ['connection' => $connection, 'queue' => $queue];
        }

        return array_values($queues);
    }

    private function timestampAt(string $key): ?CarbonImmutable
    {
        try {
            $timestamp = $this->cache->get($key);
        } catch (Throwable) {
            return null;
        }

        // The Redis store, which Valkey uses, keeps numbers unserialised and
        // returns them as numeric strings.
        if (is_string($timestamp) && ctype_digit($timestamp)) {
            $timestamp = (int) $timestamp;
        }

        return is_int($timestamp) ? CarbonImmutable::createFromTimestamp($timestamp) : null;
    }

    private function defaultQueueName(string $connection): string
    {
        $queue = config(sprintf('queue.connections.%s.queue', $connection), 'default');

        return is_string($queue) && $queue !== '' ? $queue : 'default';
    }
}
