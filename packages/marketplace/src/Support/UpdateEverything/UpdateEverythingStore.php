<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Core\Support\Filesystem\DirectoryCreator;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Where a run of Update everything is remembered.
 *
 * Files, not the database or the cache: the update migrates the one and clears the other. The lock belongs to the
 * process that works. The system frees it when that process ends, however it ends, so a run that says it is running
 * while nobody holds the lock has stopped. A Composer the process started keeps the lock until it ends as well.
 */
final readonly class UpdateEverythingStore
{
    /** How long a run may wait for a worker, or stand still, before the page says that it stopped. */
    public const int QUIET_SECONDS = 120;

    public function __construct(private Filesystem $files) {}

    public function directory(string $path = ''): string
    {
        $directory = storage_path('app/capell-update');
        DirectoryCreator::ensure($directory, 0700, 'The folder for updates could not be created.');

        return $path === '' ? $directory : $directory . '/' . $path;
    }

    public function read(): ?UpdateEverythingRunData
    {
        $path = storage_path('app/capell-update/run.json');

        if (! is_file($path)) {
            return null;
        }

        try {
            return UpdateEverythingRunData::from(JsonCodec::decodeArray($this->files->get($path)));
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }

    public function write(UpdateEverythingRunData $run): void
    {
        $run->updatedAt = now()->getTimestamp();

        // Replaced in one move, so a reader never sees half a file.
        $this->files->replace($this->directory('run.json'), JsonCodec::encode($run->toArray(), JSON_PRETTY_PRINT), 0600);
    }

    /** The copies of the database stay. The old composer files belong to the run. */
    public function forget(): void
    {
        $this->files->delete($this->directory('run.json'));

        foreach ($this->files->glob($this->directory('before-*')) as $directory) {
            $this->files->deleteDirectory($directory);
        }
    }

    /**
     * Do the work as the only process that may, or return null when another one is at it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult|null
     */
    public function whileWorking(Closure $work): mixed
    {
        // The page looks whether this lock is free, and holds it for that moment, so one refusal is not an answer.
        return $this->locked('run.lock', LOCK_EX | LOCK_NB, $work, tries: 10);
    }

    /**
     * Change the stored run without another request in between.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @return TResult|null
     */
    public function changing(Closure $change): mixed
    {
        return $this->locked('change.lock', LOCK_EX, $change);
    }

    public function someoneIsWorking(): bool
    {
        return $this->locked('run.lock', LOCK_SH | LOCK_NB, static fn (): bool => true) !== true;
    }

    /** The run says that it goes on, and no process is doing it. */
    public function hasStopped(UpdateEverythingRunData $run): bool
    {
        if (! $run->status->isActive() || $this->someoneIsWorking()) {
            return false;
        }

        // The state is read again: the process may have finished between the two looks.
        $now = $this->read();

        return $now instanceof UpdateEverythingRunData
            && $now->status->isActive()
            && ($now->status === UpdateEverythingStatus::Running
                || now()->getTimestamp() - (int) $now->updatedAt > self::QUIET_SECONDS);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult|null
     */
    private function locked(string $name, int $operation, Closure $work, int $tries = 1): mixed
    {
        $file = fopen($this->directory($name), 'c');

        throw_if($file === false, RuntimeException::class, 'The lock file for updates could not be opened.');

        try {
            while (! flock($file, $operation)) {
                if (--$tries < 1) {
                    return null;
                }

                Sleep::usleep(50_000);
            }

            return $work();
        } finally {
            fclose($file);
        }
    }
}
