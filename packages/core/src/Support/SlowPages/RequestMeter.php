<?php

declare(strict_types=1);

namespace Capell\Core\Support\SlowPages;

use Capell\Core\Actions\SlowPages\RecordSlowPageAction;
use Capell\Core\Data\Diagnostics\RequestMeasurementData;
use Capell\Core\Octane\Resettable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Override;
use Symfony\Component\HttpFoundation\Response;

/**
 * Times each request PHP answers. While the page is built it only counts; the clock is read once the answer is ready,
 * and a slow request is written down after the answer has gone. A quick one writes nothing.
 */
final class RequestMeter implements Resettable
{
    /** Different statements remembered for one request. More than this and none of them is the repeated one. */
    private const int STATEMENTS = 500;

    private const int LONGEST_STATEMENT = 4000;

    private int $queries = 0;

    private float $databaseMilliseconds = 0.0;

    /** @var array<string, int> */
    private array $statements = [];

    /** @var array<string, Connection> */
    private array $connections = [];

    private ?Request $request = null;

    private ?Response $response = null;

    private ?RequestMeasurementData $measurement = null;

    public function listen(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $this->countQuery($event);
        });
        $events->listen(RequestHandled::class, function (RequestHandled $event): void {
            $this->measure($event->request, $event->response);
        });
        // The answer has gone by now.
        $events->listen(Terminating::class, function (): void {
            $this->finish();
        });
    }

    #[Override]
    public function flushOctaneState(): void
    {
        $this->reset();
        // The same process answers the next request, whose peak must not be this one's.
        memory_reset_peak_usage();
    }

    private function reset(): void
    {
        $this->queries = 0;
        $this->databaseMilliseconds = 0.0;
        $this->statements = [];
        $this->connections = [];
        $this->request = null;
        $this->response = null;
        $this->measurement = null;
    }

    private function countQuery(QueryExecuted $event): void
    {
        $this->queries++;
        $this->databaseMilliseconds += (float) $event->time;
        $this->connections[$event->connectionName] = $event->connection;

        $statement = strlen($event->sql) > self::LONGEST_STATEMENT ? substr($event->sql, 0, self::LONGEST_STATEMENT) : $event->sql;

        if (isset($this->statements[$statement])) {
            $this->statements[$statement]++;
        } elseif (count($this->statements) < self::STATEMENTS) {
            $this->statements[$statement] = 1;
        }
    }

    /** A request may answer another one inside it; the outer one is ready last, and it is the one somebody waited for. */
    private function measure(Request $request, Response $response): void
    {
        $started = $request->server('REQUEST_TIME_FLOAT');
        $this->measurement = null;

        if (! is_numeric($started) || ! SlowPageSettings::enabled()) {
            return;
        }

        $milliseconds = (int) round((microtime(true) - (float) $started) * 1000);

        if ($milliseconds < SlowPageSettings::lowestLimit()) {
            return;
        }

        $this->request = $request;
        $this->response = $response;
        $this->measurement = new RequestMeasurementData(
            milliseconds: $milliseconds,
            databaseMilliseconds: min($milliseconds, (int) round($this->databaseMilliseconds)),
            queries: $this->queries,
            statements: $this->statements,
            peakMemory: memory_get_peak_usage(true),
        );
    }

    private function finish(): void
    {
        [$request, $response, $measurement, $connections] = [$this->request, $this->response, $this->measurement, $this->connections];

        $this->reset();

        if ($request instanceof Request && $response instanceof Response && $measurement instanceof RequestMeasurementData) {
            resolve(RecordSlowPageAction::class)->handle($request, $response, $measurement, $this->doubleQuotesAreText($connections));
        }

        // What finding the name and writing the line took belongs to no page.
        $this->reset();
    }

    /**
     * A database that writes its names in another way uses double quotes for text, which may hold what a visitor typed.
     *
     * @param  array<string, Connection>  $connections
     */
    private function doubleQuotesAreText(array $connections): bool
    {
        return array_any($connections, static fn (Connection $connection): bool => ! str_starts_with($connection->getQueryGrammar()->wrap('name'), '"'));
    }
}
