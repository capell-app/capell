<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\ProblemReports;

use Capell\Admin\Data\ProblemReports\RecentErrorData;
use Capell\Admin\Models\FailedJob;
use Capell\Admin\Support\ProblemReports\ErrorMessageCleaner;
use Capell\Admin\Support\ProblemReports\PublicCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The newest errors of this installation, from the end of the log file and the failed background jobs, each
 * cleaned before it is returned. The caller decides who may see them: neither source says which site an error
 * belongs to.
 *
 * @method static list<RecentErrorData> run()
 */
final class ReadRecentErrorsAction
{
    use AsFake;
    use AsObject;

    private const int LIMIT = 10;

    private const int FRAMES = 8;

    /** Only the end of the log is read, however large the file has grown. */
    private const int LOG_BYTES = 524_288;

    public function __construct(private readonly ErrorMessageCleaner $cleaner) {}

    /** @return list<RecentErrorData> */
    public function handle(): array
    {
        $errors = [];

        foreach ([...$this->loggedErrors(), ...$this->failedJobs()] as $error) {
            $known = $errors[$error->key] ?? null;

            // The same fault again and again is one choice, shown with the last time it happened.
            if ($known === null || $error->happenedAt > $known->happenedAt) {
                $errors[$error->key] = $error;
            }
        }

        usort($errors, static fn (RecentErrorData $a, RecentErrorData $b): int => $b->happenedAt <=> $a->happenedAt);

        return array_slice($errors, 0, self::LIMIT);
    }

    /** @return list<RecentErrorData> */
    private function loggedErrors(): array
    {
        $path = $this->logPath();
        $log = $path === null ? '' : $this->end($path);

        preg_match_all(
            '~^\[(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}[^\]]*)\] [\w.-]+\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): (.*?)(?=^\[\d{4}-\d{2}-\d{2}[T ]|\z)~ms',
            $log,
            $entries,
            PREG_SET_ORDER,
        );

        $errors = [];

        foreach (array_slice($entries, -50) as [, $time, $entry]) {
            // The log writes the exception as JSON, so quotes and the backslashes of a class are doubled in it.
            $isException = preg_match('~\[object\] \(([\w\\\\]+)\(code: [^)]*\): (.*?) at (\S[^\r\n]*?):(\d+)\)~s', $entry, $match) === 1;

            $error = $isException
                ? $this->error($time, stripslashes($match[1]), stripslashes($match[2]), $match[3], $match[4], $entry)
                : $this->error($time, null, $entry, '', 0, '');

            if ($error instanceof RecentErrorData) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /** @return list<RecentErrorData> */
    private function failedJobs(): array
    {
        try {
            if (! Schema::hasTable((new FailedJob)->getTable())) {
                return [];
            }

            $jobs = FailedJob::query()->latest('failed_at')->limit(self::LIMIT)->get(['failed_at', 'exception']);
        } catch (Throwable) {
            return [];
        }

        $errors = [];

        foreach ($jobs as $job) {
            $exception = $job->getAttribute('exception');
            if (! is_string($exception)) {
                continue;
            }

            if (preg_match('~^([\w\\\\]+): (.*?) in ([^\r\n]+?):(\d+)[\r\n]~s', $exception . "\n", $match) !== 1) {
                continue;
            }

            $error = $this->error((string) $job->getAttribute('failed_at'), $match[1], $match[2], $match[3], $match[4], $exception);

            if ($error instanceof RecentErrorData) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    private function error(string $time, ?string $class, string $message, string $path, int|string $line, string $trace): ?RecentErrorData
    {
        try {
            $happenedAt = CarbonImmutable::parse($time);
        } catch (Throwable) {
            return null;
        }

        $class = $class !== null && PublicCode::isClass($class) ? $class : null;
        $message = $this->cleaner->clean($message);
        $location = $path === '' ? '' : PublicCode::location($path, $line);

        return new RecentErrorData(
            key: hash('xxh128', implode('|', [$class, $message, $path, $line])),
            happenedAt: $happenedAt,
            class: $class,
            message: $message,
            location: $location,
            trace: $this->frames($trace),
        );
    }

    /** @return list<string> */
    private function frames(string $trace): array
    {
        preg_match_all('~^#\d+ (.+?)\((\d+)\): ~m', $trace, $frames, PREG_SET_ORDER);

        $locations = array_filter(array_map(
            static fn (array $frame): ?string => PublicCode::location($frame[1], $frame[2]),
            $frames,
        ));

        return array_slice(array_values(array_unique($locations)), 0, self::FRAMES);
    }

    /** The file the default log channel writes to, or null when the log goes somewhere this cannot read. */
    private function logPath(): ?string
    {
        $channels = [config('logging.default')];

        while ($channels !== []) {
            $name = array_shift($channels);
            $channel = is_string($name) ? config('logging.channels.' . $name) : null;

            if (! is_array($channel)) {
                continue;
            }

            $driver = $channel['driver'] ?? null;
            $path = $channel['path'] ?? null;

            if ($driver === 'stack' && is_array($channel['channels'] ?? null)) {
                // A stack that names itself must not go round for ever.
                $channels = [...$channels, ...array_diff($channel['channels'], [$name])];

                if (count($channels) > 20) {
                    return null;
                }

                continue;
            }

            if (! is_string($path)) {
                continue;
            }

            if ($driver === 'daily') {
                $files = glob(preg_replace('~(\.\w+)?$~', '-????-??-??$1', $path, 1) ?? '') ?: [];
                sort($files);
                $path = end($files) ?: $path;
            }

            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function end(string $path): string
    {
        $size = filesize($path);

        return (string) file_get_contents($path, offset: max(0, (int) $size - self::LOG_BYTES), length: self::LOG_BYTES);
    }
}
