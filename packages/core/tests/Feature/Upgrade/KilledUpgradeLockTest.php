<?php

declare(strict_types=1);

use Capell\Core\Enums\Upgrade\UpgradeLockState;
use Capell\Core\Support\Database\QueryDialects\SessionActivityStatements;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Support\Upgrade\MachineIdentity;
use Capell\Core\Support\Upgrade\UpgradeLockHolder;
use Capell\Core\Support\Upgrade\UpgradeProcessProof;
use Capell\Core\Tests\Support\UpgradeInAnotherProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;

const UPGRADE_LOCK_NAME = 'capell:upgrade';

beforeEach(function (): void {
    $this->others = UpgradeInAnotherProcess::share();
});

afterEach(function (): void {
    $this->others->stop();
});

/** @param array<string, mixed> $facts */
function rewriteUpgradeLockOwner(array $facts): void
{
    $owner = json_decode((string) DB::table(DatabaseUpgradeLock::TABLE)->value('owner'), true, flags: JSON_THROW_ON_ERROR);

    DB::table(DatabaseUpgradeLock::TABLE)->update(['owner' => json_encode([...$owner, ...$facts], JSON_THROW_ON_ERROR)]);
}

function upgradeLockHolder(): UpgradeLockHolder
{
    $holder = new DatabaseUpgradeLock()->holder(UPGRADE_LOCK_NAME);
    assert($holder instanceof UpgradeLockHolder);

    return $holder;
}

function upgradeLockRanOut(): void
{
    DB::table(DatabaseUpgradeLock::TABLE)->update(['expires_at' => now()->subHour()]);
}

it('starts at once when the upgrade on this server was killed', function (): void {
    $upgrade = $this->others->start();
    expect($this->others->gotTheLock($upgrade))->toBeTrue();

    $this->others->kill($upgrade);

    expect(new DatabaseUpgradeLock()->isHeld(UPGRADE_LOCK_NAME))->toBeFalse()
        ->and(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->not->toBeNull();
});

it('never starts beside an upgrade that still works, also when its time has run out', function (): void {
    $upgrade = $this->others->start();
    expect($this->others->gotTheLock($upgrade))->toBeTrue()
        ->and(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull();

    upgradeLockRanOut();

    expect(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull()
        ->and(new DatabaseUpgradeLock()->isHeld(UPGRADE_LOCK_NAME))->toBeTrue();
});

it('waits for a program that the killed upgrade had started', function (): void {
    $upgrade = $this->others->start('with-child');
    $this->others->gotTheLock($upgrade);
    $this->others->kill($upgrade);

    expect(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull();

    $this->others->endChildren();
    $until = hrtime(true) + 10_000_000_000;

    while (($token = new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500)) === null && hrtime(true) < $until) {
        Sleep::usleep(20_000);
    }

    expect($token)->not->toBeNull();
});

it('keeps the time limit for what it cannot see, and says who, since when and how to free it', function (array $facts): void {
    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    $this->others->kill($upgrade);
    rewriteUpgradeLockOwner($facts);

    $lock = new DatabaseUpgradeLock;
    $holder = upgradeLockHolder();

    expect($lock->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull()
        ->and($holder->state)->toBe(UpgradeLockState::Unknown)
        ->and($holder->message())
        ->toContain((string) $holder->host)
        ->toContain($holder->since->format('H:i'))
        ->toContain($holder->until->format('H:i'))
        ->toContain('php artisan capell:upgrade --free-lock=' . $holder->id());

    upgradeLockRanOut();

    expect($lock->acquire(UPGRADE_LOCK_NAME, 1500))->not->toBeNull();
})->with([
    'another server' => [['host' => 'web-2', 'boot' => '00000000-0000-4000-8000-000000000002']],
    'another container on this server' => [['host' => 'a1b2c3d4e5f6']],
    'another server with the same name' => [['boot' => '00000000-0000-4000-8000-000000000002', 'machine' => 'another-one']],
    'a server with the same name that gives no number of its own' => [['boot' => '00000000-0000-4000-8000-000000000002', 'machine' => null]],
    'the same folder mounted a second time' => [['device' => -1]],
    'a folder that keeps no locks' => [['device' => null]],
]);

it('keeps the time limit when the file that proves it is not here', function (): void {
    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    unlink(UpgradeProcessProof::path((string) DB::table(DatabaseUpgradeLock::TABLE)->value('token')));

    expect(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull();
});

it('keeps the time limit for a lock that an earlier release took', function (): void {
    DB::table(DatabaseUpgradeLock::TABLE)->insert([
        'name' => UPGRADE_LOCK_NAME, 'token' => 'of-an-earlier-release', 'owner' => gethostname(),
        'acquired_at' => now(), 'expires_at' => now()->addMinutes(25),
    ]);

    $lock = new DatabaseUpgradeLock;

    expect($lock->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull()
        ->and(upgradeLockHolder()->message())->toContain((string) gethostname());
});

it('starts at once after the server itself restarted, and only where that is certain', function (): void {
    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    $this->others->kill($upgrade);
    rewriteUpgradeLockOwner(['host' => 'web-1', 'boot' => 'before', 'machine' => 'this-one']);

    $seenFrom = static fn (?string $machine): DatabaseUpgradeLock => new DatabaseUpgradeLock(new UpgradeProcessProof(new MachineIdentity('web-1', 'after', $machine)));

    expect($seenFrom('a-copy')->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull()
        ->and($seenFrom(null)->acquire(UPGRADE_LOCK_NAME, 1500))->toBeNull()
        ->and($seenFrom('this-one')->acquire(UPGRADE_LOCK_NAME, 1500))->not->toBeNull();
});

it('lets exactly one of several upgrades start after a killed one', function (): void {
    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    $this->others->kill($upgrade);

    $next = array_map(fn (): Process => $this->others->start(), range(1, 5));
    $started = array_filter($next, fn (Process $process): bool => $this->others->gotTheLock($process));

    expect($started)->toHaveCount(1);
});

it('waits while the database still works for the killed upgrade', function (): void {
    $slow = match (DB::connection()->getDriverName()) {
        'mysql', 'mariadb' => 'sql:SELECT SLEEP(4)',
        'pgsql' => 'sql:SELECT pg_sleep(4)',
        default => null,
    };

    if ($slow === null) {
        $this->markTestSkipped('SQLite has no server that goes on working.');
    }

    $upgrade = $this->others->start($slow);
    $this->others->gotTheLock($upgrade);
    // The answer is written just before the statement is sent.
    Sleep::usleep(500_000);
    $this->others->kill($upgrade);

    $lock = new DatabaseUpgradeLock;
    $state = upgradeLockHolder()->state;
    $until = hrtime(true) + 30_000_000_000;

    while (($token = $lock->acquire(UPGRADE_LOCK_NAME, 1500)) === null && hrtime(true) < $until) {
        Sleep::usleep(200_000);
    }

    expect($state)->toBe(UpgradeLockState::DatabaseBusy)
        ->and($token)->not->toBeNull();
});

it('starts at once after an upgrade that ended while the database was away', function (): void {
    $lock = new DatabaseUpgradeLock;
    $token = (string) $lock->acquire(UPGRADE_LOCK_NAME, 1500);

    Schema::rename(DatabaseUpgradeLock::TABLE, 'locks_out_of_reach');
    $lock->release(UPGRADE_LOCK_NAME, $token);
    Schema::rename('locks_out_of_reach', DatabaseUpgradeLock::TABLE);

    expect($lock->acquire(UPGRADE_LOCK_NAME, 1500))->not->toBeNull();
});

it('starts at once when a connection pool gives it the database session of the killed upgrade', function (): void {
    $ownSession = match (DB::connection()->getDriverName()) {
        'mysql', 'mariadb' => SessionActivityStatements::MYSQL_SESSION_ID,
        'pgsql' => SessionActivityStatements::POSTGRES_SESSION_ID,
        default => null,
    };

    if ($ownSession === null) {
        $this->markTestSkipped('SQLite has no sessions.');
    }

    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    $this->others->kill($upgrade);
    rewriteUpgradeLockOwner(['session' => (int) data_get(DB::selectOne($ownSession), 'id')]);

    expect(new DatabaseUpgradeLock()->acquire(UPGRADE_LOCK_NAME, 1500))->not->toBeNull();
});

it('frees a lock only by its own id, and never one that still works', function (): void {
    $upgrade = $this->others->start();
    $this->others->gotTheLock($upgrade);
    $lock = new DatabaseUpgradeLock;
    $id = upgradeLockHolder()->id();

    expect($lock->free(UPGRADE_LOCK_NAME, $id))->toBeNull();

    $this->others->kill($upgrade);
    rewriteUpgradeLockOwner(['host' => 'web-2']);

    expect($lock->free(UPGRADE_LOCK_NAME, 'deadbeef'))->toBeNull()
        ->and($lock->isHeld(UPGRADE_LOCK_NAME))->toBeTrue()
        ->and($lock->free(UPGRADE_LOCK_NAME, $id))->not->toBeNull()
        ->and($lock->isHeld(UPGRADE_LOCK_NAME))->toBeFalse();
});
