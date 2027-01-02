<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Tells whether the process that took the upgrade lock still works.
 *
 * It keeps a file of its own locked for as long as it lives. The operating system lets go of that when the process
 * ends, however it ends, and not before every program it started has ended too. A process number would prove less: the
 * system gives it to another process later, and it says nothing of a program that outlives the one that started it.
 *
 * The answer counts only where both processes look at the same file through the same system. Everywhere else, and
 * whenever anything is missing, the answer is null: not known.
 */
final class UpgradeProcessProof
{
    /**
     * For the whole process, so that the lock outlives the object that took it.
     *
     * @var array<string, resource>
     */
    private static array $held = [];

    private readonly MachineIdentity $here;

    public function __construct(?MachineIdentity $here = null)
    {
        $this->here = $here ?? MachineIdentity::current();
    }

    public static function path(string $token): string
    {
        return storage_path('framework/cache/capell-upgrade-' . $token . '.lock');
    }

    /**
     * Locks the file of this token until letGo() or the end of this process.
     *
     * @return array{host: string|null, pid: int|null, boot: string|null, machine: string|null, device: int|null}
     */
    public function take(string $token): array
    {
        return [
            // The column holds 255 characters, and only a made-up name is longer than this.
            'host' => $this->here->host === null ? null : mb_substr($this->here->host, 0, 100),
            'pid' => getmypid() ?: null,
            'boot' => $this->here->boot,
            'machine' => $this->here->machine,
            'device' => $this->lockFile($token),
        ];
    }

    public function letGo(string $token): void
    {
        $this->unlock($token);
        $this->forget($token);
    }

    /** Leaves the file, which then proves to the next upgrade that this one has ended. */
    public function unlock(string $token): void
    {
        $handle = self::$held[$token] ?? null;
        unset(self::$held[$token]);

        if (is_resource($handle)) {
            // Said aloud, as a program started in the meantime has the same open file.
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function forget(string $token): void
    {
        $path = self::path($token);

        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @param  array<array-key, mixed>  $facts  what take() gave when the lock was taken
     */
    public function stillWorks(string $token, array $facts): ?bool
    {
        $text = static fn (string $key): ?string => is_string($facts[$key] ?? null) ? $facts[$key] : null;
        $there = new MachineIdentity($text('host'), $text('boot'), $text('machine'));
        $sameStart = $this->here->isSameStartAs($there);

        if (! is_int($facts['device'] ?? null) || (! $sameStart && ! $this->here->isLaterStartOf($there))) {
            return null;
        }

        $handle = @fopen(self::path($token), 'r');

        if ($handle === false) {
            return null;
        }

        try {
            // The same folder mounted twice can keep two sets of locks.
            if ($sameStart && (fstat($handle)['dev'] ?? null) !== $facts['device']) {
                return null;
            }

            $wouldBlock = 0;

            // Shared, so that two processes that ask at the same moment do not take each other for the holder.
            if (flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
                return false;
            }

            return $wouldBlock === 1 ? true : null;
        } finally {
            fclose($handle);
        }
    }

    /** The device the locked file is on, or null when this place does not keep locks. */
    private function lockFile(string $token): ?int
    {
        $path = self::path($token);

        try {
            File::ensureDirectoryExists(dirname($path));
            $handle = fopen($path, 'c+');
        } catch (Throwable) {
            return null;
        }

        if ($handle === false) {
            return null;
        }

        $device = fstat($handle)['dev'] ?? null;

        if (! flock($handle, LOCK_EX | LOCK_NB) || ! $this->isSeenByOthers($path) || ! is_int($device)) {
            fclose($handle);
            $this->forget($token);

            return null;
        }

        self::$held[$token] = $handle;

        return $device;
    }

    /** Some network folders accept a lock and then give it to the next one as well. */
    private function isSeenByOthers(string $path): bool
    {
        $second = @fopen($path, 'r');

        if ($second === false) {
            return false;
        }

        $wouldBlock = 0;
        $taken = flock($second, LOCK_SH | LOCK_NB, $wouldBlock);
        fclose($second);

        return ! $taken && $wouldBlock === 1;
    }
}
