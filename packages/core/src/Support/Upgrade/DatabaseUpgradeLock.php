<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Upgrade\UpgradeLockState;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\QueryDialects\SessionActivityStatements;
use Capell\Core\Support\TableName;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Mutual exclusion for upgrades, enforced by the database rather than the cache.
 *
 * An upgrade runs migrations. Two of them at once against one database races the
 * `migrations` table and can half-apply a schema change, so this has to be a real
 * guarantee. Cache::lock is only as global as the configured store: on the `file`
 * or `array` driver, or per-node Redis, every node believes it holds the lock.
 *
 * A unique index cannot be fooled by cache topology, so the lock lives there. The
 * row carries its own expiry because a hard-killed process never gets to release
 * it, and an upgrade lock stranded forever is its own kind of outage.
 *
 * The expiry is the last resort. The row also says which process took the lock, so
 * the next upgrade on the same server sees that this process is gone and starts at
 * once. Where that cannot be seen, the expiry decides. Where the process is seen to
 * work, it keeps the lock past its expiry, because two upgrades at once are worse
 * than a long wait.
 *
 * The lock table is itself created by a migration, so an installation upgrading
 * from before it existed has nowhere to put the row. In that case this falls back
 * to the cache lock, which is exactly the previous behaviour — no worse than
 * before, and it upgrades itself once the migration has run.
 */
final class DatabaseUpgradeLock
{
    public const string TABLE = 'capell_upgrade_locks';

    private const string CACHE_TOKEN_PREFIX = 'cache:';

    private readonly UpgradeProcessProof $proof;

    public function __construct(?UpgradeProcessProof $proof = null)
    {
        $this->proof = $proof ?? new UpgradeProcessProof;
    }

    /**
     * Take the lock, or return null when somebody else holds it.
     *
     * @return string|null the token required to release it
     */
    public function acquire(string $name, int $ttlSeconds): ?string
    {
        $ttlSeconds = max(1, $ttlSeconds);

        try {
            $tableExists = $this->tableExists();
        } catch (Throwable) {
            // A schema lookup failure is not evidence that this is a legacy
            // installation. Falling back here could let nodes with private cache
            // stores acquire independent locks while the database recovers.
            return null;
        }

        if (! $tableExists) {
            return $this->acquireThroughCache($name, $ttlSeconds);
        }

        $now = Date::now();
        $token = (string) Str::uuid();

        $this->clearStopped($name);

        // Locked before the row can be seen, so nobody finds a holder that looks gone.
        $owner = [...$this->proof->take($token), 'session' => $this->databaseSession()];

        try {
            DB::table(TableName::resolve(self::TABLE))->insert([
                'name' => $name,
                'token' => $token,
                'owner' => json_encode($owner, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'acquired_at' => $now,
                'expires_at' => $now->copy()->addSeconds($ttlSeconds),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException) {
            // The unique index rejected us: another process got there first.
            $this->proof->letGo($token);

            return null;
        }

        return $token;
    }

    /**
     * Release a lock we hold. Releasing one we no longer hold is a no-op, so a
     * process that overran its expiry cannot free the lock its successor took.
     */
    public function release(string $name, string $token): void
    {
        if (str_starts_with($token, self::CACHE_TOKEN_PREFIX)) {
            $this->releaseThroughCache($name, substr($token, strlen(self::CACHE_TOKEN_PREFIX)));

            return;
        }

        try {
            $this->delete($name, $token);
        } catch (Throwable) {
            // Losing the release is survivable: the file stays, unlocked, so the next upgrade here sees that nobody
            // works. Elsewhere the expiry frees it.
            $this->proof->unlock($token);

            return;
        }

        $this->proof->letGo($token);
    }

    /**
     * Who holds the lock, or held it last without letting go. Null when nobody does, and when only the cache lock of an
     * installation without the lock table could know.
     */
    public function holder(string $name): ?UpgradeLockHolder
    {
        try {
            if (! $this->tableExists()) {
                return null;
            }

            $row = DB::table(TableName::resolve(self::TABLE))->where('name', $name)->first();
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : $this->describe($row);
    }

    /**
     * Takes away a lock whose upgrade is gone, and says whose it was. Null when there was nothing to take away.
     *
     * It deletes exactly the lock it judged. Of two upgrades that find the same one, the unique index lets one start.
     */
    public function clearStopped(string $name): ?UpgradeLockHolder
    {
        $holder = $this->holder($name);

        return $holder instanceof UpgradeLockHolder && ! $holder->isHolding() && $this->takeAway($name, $holder) ? $holder : null;
    }

    /**
     * Takes away the lock with this id because a person says that its upgrade is gone. One that is seen to work stays.
     */
    public function free(string $name, string $id): ?UpgradeLockHolder
    {
        $holder = $this->holder($name);

        if (! $holder instanceof UpgradeLockHolder || $holder->id() !== $id
            || in_array($holder->state, [UpgradeLockState::Running, UpgradeLockState::DatabaseBusy], true)) {
            return null;
        }

        return $this->takeAway($name, $holder) ? $holder : null;
    }

    /**
     * Whether the lock is currently held, without acquiring it.
     *
     * Readiness reporting needs to answer "is an upgrade running?" without taking
     * the lock, which would otherwise reject the very upgrade it is checking for.
     */
    public function isHeld(string $name): bool
    {
        try {
            if (! $this->tableExists()) {
                return $this->isHeldThroughCache($name);
            }

            $row = DB::table(TableName::resolve(self::TABLE))->where('name', $name)->first();

            return $row !== null && $this->describe($row)->isHolding();
        } catch (Throwable) {
            // If lock state cannot be established, readiness must fail closed.
            // Treating an unavailable coordination backend as "not held" would
            // allow an upgrade to start without mutual exclusion.
            return true;
        }
    }

    /**
     * Without the lock table there is no way to read the cache lock's state, so
     * this takes it briefly and gives it straight back. That is what the code did
     * before the table existed, and it only applies on the fallback path.
     */
    private function isHeldThroughCache(string $name): bool
    {
        try {
            $lock = Cache::lock($name, 1);

            if ($lock->get() === false) {
                return true;
            }

            $lock->release();

            return false;
        } catch (Throwable) {
            // An unavailable fallback cache cannot prove the lock is free.
            // Readiness must block rather than allow an uncoordinated upgrade.
            return true;
        }
    }

    private function acquireThroughCache(string $name, int $ttlSeconds): ?string
    {
        try {
            $lock = Cache::lock($name, $ttlSeconds);

            if ($lock->get() === false) {
                return null;
            }

            return self::CACHE_TOKEN_PREFIX . $lock->owner();
        } catch (Throwable) {
            // With no lock table and no usable cache there is no safe way to
            // coordinate concurrent upgrades. Fail closed rather than proceeding
            // without the mutual exclusion this class promises.
            return null;
        }
    }

    private function releaseThroughCache(string $name, string $owner): void
    {
        if ($owner === '') {
            return;
        }

        try {
            Cache::restoreLock($name, $owner)->release();
        } catch (Throwable) {
            // The lock TTL still frees it.
        }
    }

    private function tableExists(): bool
    {
        return Schema::hasTable(TableName::resolve(self::TABLE));
    }

    private function takeAway(string $name, UpgradeLockHolder $holder): bool
    {
        try {
            if (! $this->delete($name, $holder->token)) {
                return false;
            }
        } catch (Throwable) {
            // The lock stays, and whoever asks next is told that it is held.
            return false;
        }

        $this->proof->forget($holder->token);

        return true;
    }

    private function delete(string $name, string $token): bool
    {
        return DB::table(TableName::resolve(self::TABLE))
            ->where('name', $name)
            ->where('token', $token)
            ->delete() === 1;
    }

    private function describe(stdClass $row): UpgradeLockHolder
    {
        $token = (string) $row->token;
        $owner = is_string($row->owner) ? $row->owner : null;
        $facts = $owner === null ? null : json_decode($owner, true);

        // Earlier releases wrote the name of the server and nothing else.
        if (! is_array($facts)) {
            $facts = ['host' => $owner];
        }

        return new UpgradeLockHolder(
            token: $token,
            host: is_string($facts['host'] ?? null) ? $facts['host'] : null,
            process: is_int($facts['pid'] ?? null) ? $facts['pid'] : null,
            since: CarbonImmutable::parse((string) $row->acquired_at),
            until: CarbonImmutable::parse((string) $row->expires_at),
            state: match ($this->proof->stillWorks($token, $facts)) {
                true => UpgradeLockState::Running,
                false => $this->stateWithoutProcess($facts['session'] ?? null),
                null => UpgradeLockState::Unknown,
            },
        );
    }

    private function stateWithoutProcess(mixed $session): UpgradeLockState
    {
        try {
            $working = match ($this->databaseFamily()) {
                DatabaseFamily::MySql, DatabaseFamily::MariaDb => SessionActivityStatements::MYSQL_WORKING,
                DatabaseFamily::PostgreSql => SessionActivityStatements::POSTGRES_WORKING,
                DatabaseFamily::Sqlite => null,
            };

            if ($working === null) {
                return UpgradeLockState::Stopped;
            }

            if (! is_int($session)) {
                return UpgradeLockState::Unknown;
            }

            $count = data_get(DB::selectOne($working, [$session], useReadPdo: false), 'working');

            return (int) $count === 0 ? UpgradeLockState::Stopped : UpgradeLockState::DatabaseBusy;
        } catch (Throwable) {
            return UpgradeLockState::Unknown;
        }
    }

    private function databaseSession(): ?int
    {
        try {
            $statement = match ($this->databaseFamily()) {
                DatabaseFamily::MySql, DatabaseFamily::MariaDb => SessionActivityStatements::MYSQL_SESSION_ID,
                DatabaseFamily::PostgreSql => SessionActivityStatements::POSTGRES_SESSION_ID,
                DatabaseFamily::Sqlite => null,
            };

            return $statement === null ? null : (int) data_get(DB::selectOne($statement, useReadPdo: false), 'id');
        } catch (Throwable) {
            return null;
        }
    }

    private function databaseFamily(): DatabaseFamily
    {
        return resolve(DatabasePlatformRegistry::class)->for(DB::connection())->family();
    }
}
