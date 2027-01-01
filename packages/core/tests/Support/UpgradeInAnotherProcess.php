<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Upgrades in processes of their own, on a database and a storage folder they share with the test.
 */
final class UpgradeInAnotherProcess
{
    private const string CONNECTION = 'upgrade_lock';

    /** @var list<Process> */
    private array $processes = [];

    /** @var list<int> */
    private array $children = [];

    private int $answers = 0;

    private function __construct(
        public readonly string $directory,
        private readonly string $connectionBefore,
        private readonly string $storageBefore,
        private readonly bool $ownDatabase,
    ) {}

    public static function share(): self
    {
        $directory = sys_get_temp_dir() . '/capell-upgrade-lock-' . bin2hex(random_bytes(6));
        mkdir($directory . '/storage/framework/cache', recursive: true);
        // The real path, as another process would name it.
        $directory = (string) realpath($directory);

        $default = DB::connection();
        $sqlite = $default->getDriverName() === 'sqlite';
        $config = $sqlite
            ? ['driver' => 'sqlite', 'database' => $directory . '/site.sqlite', 'prefix' => '', 'foreign_key_constraints' => false, 'busy_timeout' => 10000]
            : $default->getConfig();

        if ($sqlite) {
            touch($directory . '/site.sqlite');
        }

        $shared = new self($directory, DB::getDefaultConnection(), storage_path(), $sqlite);
        file_put_contents($directory . '/connection.json', json_encode($config, JSON_THROW_ON_ERROR));
        config()->set('database.connections.' . self::CONNECTION, $config);
        app()->useStoragePath($directory . '/storage');
        DB::setDefaultConnection(self::CONNECTION);

        if (! Schema::hasTable(DatabaseUpgradeLock::TABLE)) {
            (require dirname(__DIR__, 2) . '/database/migrations/2026_07_23_000001_create_capell_upgrade_locks_table.php')->up();
        }

        DB::table(DatabaseUpgradeLock::TABLE)->delete();

        return $shared;
    }

    /**
     * @param  list<string>  $phpArguments
     */
    public function start(string $work = 'wait', array $phpArguments = []): Process
    {
        $process = new Process([
            PHP_BINARY,
            ...$phpArguments,
            dirname(__DIR__) . '/fixtures/upgrade-lock-holder.php',
            dirname(__DIR__, 4),
            $this->directory . '/connection.json',
            $this->directory . '/storage',
            $this->directory . '/answer-' . $this->answers++,
            $work,
        ]);
        $process->start();
        $this->processes[] = $process;

        return $process;
    }

    /** Whether the started upgrade got the lock. It waits until every process started so far has said so. */
    public function gotTheLock(Process $process): bool
    {
        $number = array_search($process, $this->processes, true);
        $answer = $this->directory . '/answer-' . $number;
        $until = hrtime(true) + 60_000_000_000;

        while (! file_exists($answer)) {
            throw_if(! $process->isRunning() && ! file_exists($answer), RuntimeException::class, 'The other upgrade did not start: ' . $process->getErrorOutput() . $process->getOutput());
            throw_if(hrtime(true) > $until, RuntimeException::class, 'The other upgrade did not answer.');
            Sleep::usleep(20_000);
        }

        $said = json_decode((string) file_get_contents($answer), true, flags: JSON_THROW_ON_ERROR);

        if (is_int($said['child'] ?? null)) {
            $this->children[] = $said['child'];
        }

        return $said['token'] !== null;
    }

    /** As the system does when memory runs out: nothing in the process gets to tidy up. */
    public function kill(Process $process): void
    {
        $process->signal(9);

        while ($process->isRunning()) {
            Sleep::usleep(5_000);
        }
    }

    public function endChildren(): void
    {
        foreach ($this->children as $child) {
            new Process(['kill', '-9', (string) $child])->run();
        }

        $this->children = [];
    }

    public function stop(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }

        $this->endChildren();

        if (! $this->ownDatabase) {
            DB::table(DatabaseUpgradeLock::TABLE)->delete();
        }

        DB::purge(self::CONNECTION);
        DB::setDefaultConnection($this->connectionBefore);
        app()->useStoragePath($this->storageBefore);
        new Process(['rm', '-r', $this->directory])->run();
    }
}
