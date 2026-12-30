<?php

declare(strict_types=1);

namespace Capell\Core\Actions\SlowPages;

use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\Diagnostics\RequestMeasurementData;
use Capell\Core\Data\Diagnostics\RequestSubjectData;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Diagnostics\NotStoredReason;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\QueryDialects\LockWaitStatements;
use Capell\Core\Support\SlowPages\QueryShape;
use Capell\Core\Support\SlowPages\RouteRequestSubject;
use Capell\Core\Support\SlowPages\SlowPageSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Adds one slow request to its page's line for today, in one statement. Whoever asked is not in it. */
final readonly class RecordSlowPageAction
{
    /** Milliseconds a line may wait for a database somebody else is writing to. */
    private const int LONGEST_WAIT = 1000;

    public function __construct(private RouteRequestSubject $route, private DatabasePlatformRegistry $platforms) {}

    public function handle(Request $request, Response $response, RequestMeasurementData $measurement, bool $doubleQuotesAreText = false): void
    {
        // The server failed, which the error log tells. Often its database is away, and asking for it again here
        // would hold this process for a second wait while everybody else waits as well.
        if ($response->isServerError()) {
            return;
        }

        try {
            $subject = $this->subject($request, $response);

            if ($measurement->milliseconds < SlowPageSettings::limit($subject->kind)) {
                return;
            }

            [$repeats, $repeatedQuery] = $this->mostRepeated($measurement->statements, $doubleQuotesAreText);

            $this->write($subject, $measurement, $repeats, $repeatedQuery, $this->notStored($subject, $request, $response));
        } catch (Throwable) {
            // The visitor has the answer. A site without this table yet, or without its database, must not
            // log an error for each page as well.
        }
    }

    private function subject(Request $request, Response $response): RequestSubjectData
    {
        foreach (app()->tagged(NamesRequestSubject::TAG) as $names) {
            $subject = $names instanceof NamesRequestSubject ? $names->subject($request, $response) : null;

            if ($subject instanceof RequestSubjectData) {
                return $subject;
            }
        }

        return $this->route->subject($request, $response);
    }

    /**
     * Statements that differ only in the values written into them count as the same one.
     *
     * @param  array<string, int>  $statements
     * @return array{int, string|null}
     */
    private function mostRepeated(array $statements, bool $doubleQuotesAreText): array
    {
        $shapes = [];

        foreach ($statements as $statement => $times) {
            $shape = QueryShape::of((string) $statement, $doubleQuotesAreText);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + $times;
        }

        arsort($shapes);
        $query = array_key_first($shapes);

        return $query === null || $shapes[$query] < 2 ? [0, null] : [$shapes[$query], (string) $query];
    }

    private function notStored(RequestSubjectData $subject, Request $request, Response $response): ?NotStoredReason
    {
        if ($subject->kind !== SlowPageKind::Visitor || $subject->isUpdate || ! $request->isMethodCacheable() || $response->getStatusCode() !== Response::HTTP_OK) {
            return null;
        }

        // Only whether the page asked who it is; a guard of the application's own may not know that.
        $guard = Auth::guard();
        $signedIn = method_exists($guard, 'hasUser') && $guard->hasUser();

        return match (true) {
            $signedIn => NotStoredReason::SignedIn,
            $request->query->count() > 0 => NotStoredReason::Question,
            $response->headers->getCookies() !== [] => NotStoredReason::SetsCookie,
            $response->headers->hasCacheControlDirective('private'), $response->headers->hasCacheControlDirective('no-store') => NotStoredReason::MarkedPrivate,
            default => null,
        };
    }

    private function write(RequestSubjectData $subject, RequestMeasurementData $measurement, int $repeats, ?string $repeatedQuery, ?NotStoredReason $notStored): void
    {
        $query = SlowPageDay::query();
        $table = $query->getModel()->getTable();
        $counts = [
            'hits' => 1,
            'total_ms' => $measurement->milliseconds,
            'database_ms' => $measurement->databaseMilliseconds,
            'queries' => $measurement->queries,
            'repeats' => $repeats,
        ];
        $highest = ['worst_ms' => $measurement->milliseconds, 'peak_memory' => $measurement->peakMemory];
        // What was seen last is the best guide to how the page is now.
        $latest = [
            'label' => $subject->label === null ? null : mb_substr($subject->label, 0, 191),
            'repeated_query' => $repeatedQuery,
            'not_stored' => $notStored?->value,
        ];
        $changes = array_keys($latest);

        // Whole numbers measured here and the model's own column names; no input reaches these fragments.
        // Qualified with the table: PostgreSQL finds a bare column ambiguous between the stored row and the new one.
        foreach ($counts as $column => $amount) {
            $changes[$column] = SqlFragment::raw($query->getQuery()->getGrammar()->wrap($table . '.' . $column) . ' + ' . $amount)->expression();
        }

        foreach ($highest as $column => $amount) {
            $stored = $query->getQuery()->getGrammar()->wrap($table . '.' . $column);
            $changes[$column] = SqlFragment::raw(sprintf('case when %1$s < %2$d then %2$d else %1$s end', $stored, $amount))->expression();
        }

        $this->withShortWait($query->getModel()->getConnection(), static fn (): int => $query->upsert([[
            'day' => CarbonImmutable::now('UTC')->toDateString(),
            'subject_key' => $subject->key(),
            'kind' => $subject->kind->value,
            'name' => mb_substr($subject->name, 0, 191),
            'link' => $subject->link,
            'site_id' => $subject->siteId,
            'is_update' => $subject->isUpdate,
            ...$latest,
            ...$counts,
            ...$highest,
        ]], ['subject_key', 'day'], $changes));
    }

    /**
     * SQLite locks the whole database, and by default waits a minute for it. During a long import that would hold the
     * process of every slow request. The others lock one row, and only for this one statement.
     *
     * @param  Closure(): int  $write
     */
    private function withShortWait(Connection $connection, Closure $write): void
    {
        if ($this->platforms->for($connection)->family() !== DatabaseFamily::Sqlite) {
            $write();

            return;
        }

        $wait = (int) $connection->scalar(LockWaitStatements::SQLITE_READ, useReadPdo: false);
        $connection->statement(sprintf(LockWaitStatements::SQLITE_SET, min($wait, self::LONGEST_WAIT)));

        try {
            $write();
        } finally {
            $connection->statement(sprintf(LockWaitStatements::SQLITE_SET, $wait));
        }
    }
}
