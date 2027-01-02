<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunCapellUpgradeAction;
use Capell\Core\Console\Commands\UpgradeCommand;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\Upgrade\UpgradeRunEventLevel;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Enums\Upgrade\UpgradeStage;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Support\Json\JsonCodec;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Marketplace\Actions\UpdateEverything\ListUpdateEverythingObstaclesAction;
use Capell\Marketplace\Actions\UpdateEverything\LookUpdateEverythingAction;
use Capell\Marketplace\Actions\UpdateEverything\RunUpdateEverythingAction;
use Capell\Marketplace\Actions\UpdateEverything\StartUpdateEverythingAction;
use Capell\Marketplace\Enums\MarketplaceReadinessStatus;
use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Capell\Marketplace\Enums\UpdateEverythingStage;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Jobs\UpdateEverythingJob;
use Capell\Marketplace\Models\MarketplaceInstance;
use Capell\Marketplace\Support\UpdateEverything\ComposerChanges;
use Capell\Marketplace\Support\UpdateEverything\DatabaseCopy;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingComposer;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Capell\Marketplace\Tests\Support\UpdateEverythingSite;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Queue::fake();
    $this->site = new UpdateEverythingSite;
    $this->owner = $this->site->signInOwner();
});

afterEach(function (): void {
    app()->maintenanceMode()->deactivate();
    $run = $this->site->store()->read();

    // Whatever a run ends with, the person reads words and not a key.
    $keys = array_map(static fn (string $note): string => 'capell-marketplace::update_everything.notes.' . $note, $run?->notes ?? []);

    if ($run?->reason !== null) {
        $keys[] = 'capell-marketplace::update_everything.failures.' . $run->reason;
    }

    foreach ($keys as $key) {
        expect(__($key))->not->toContain('update_everything.');
    }

    $this->site->remove();
});

it('needs every part of the server that the update uses', function (string $check): void {
    expect(ListUpdateEverythingObstaclesAction::run())->toBe([]);

    $this->site->readiness($check, MarketplaceReadinessStatus::Warn);

    expect(ListUpdateEverythingObstaclesAction::run())->toBe([$check])
        ->and(__('capell-marketplace::update_everything.obstacles.' . $check))->not->toContain('update_everything')
        ->and(fn (): mixed => LookUpdateEverythingAction::run($this->owner))->toThrow(HttpException::class);
    Queue::assertNothingPushed();
})->with(['process_execution', 'release_root_writable', 'queue_worker', 'shared_cache', 'timeout_chain']);

it('needs free disk space, free memory and a web server that takes the new code', function (?int $disk, ?int $memory, array $obstacles, bool $keepsOldCode = false): void {
    $this->site->host($disk, $memory, $keepsOldCode);

    expect(ListUpdateEverythingObstaclesAction::run())->toBe($obstacles);
})->with([
    'enough of both' => [ListUpdateEverythingObstaclesAction::DISK_BYTES, ListUpdateEverythingObstaclesAction::MEMORY_BYTES, []],
    'too little disk' => [ListUpdateEverythingObstaclesAction::DISK_BYTES - 1, null, ['disk']],
    'too little memory' => [null, ListUpdateEverythingObstaclesAction::MEMORY_BYTES - 1, ['memory']],
    'old code stays in memory' => [null, null, ['old_code'], true],
]);

it('refuses people without the right on every click', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);
    $other = test()->createUser();

    expect(fn (): mixed => LookUpdateEverythingAction::run($other))->toThrow(HttpException::class)
        ->and(fn (): mixed => StartUpdateEverythingAction::run($other, 'the-run', true))->toThrow(HttpException::class)
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Ready);
    Queue::assertNothingPushed();
});

it('asks for the right again when the worker starts, and changes nothing without it', function (): void {
    $this->site->stored(UpdateEverythingStatus::Queued, ['changes' => ComposerChanges::parse(UpdateEverythingSite::LIST)]);
    $this->owner->syncPermissions([]);
    $this->owner->syncRoles([]);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Refused)
        ->and($this->site->run()->reason)->toBe('no_right')
        ->and($this->site->processes->ran('composer'))->toBe(0)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('looks first and lists what Composer would change', function (): void {
    expect(LookUpdateEverythingAction::run($this->owner))->toBeTrue();
    Queue::assertPushed(UpdateEverythingJob::class, 1);

    RunUpdateEverythingAction::run($this->site->run()->id);

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Ready)
        ->and($this->site->run()->changes)->toBe([
            ['name' => 'capell-app/core', 'from' => 'v1.0.99', 'to' => 'v1.0.100'],
            ['name' => 'acme/helper', 'from' => '1.0.0', 'to' => '1.1.0'],
            ['name' => 'acme/new', 'from' => null, 'to' => '2.0.0'],
        ])
        ->and($this->site->processes->ran('update capell-app/* --with-all-dependencies'))->toBe(1)
        ->and($this->site->processes->ran('--dry-run'))->toBe(1)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('says what Composer refuses and leaves the site alone', function (): void {
    $this->site->processes->answers = ['--dry-run' => [2, 'Your requirements could not be resolved: acme/reports needs core 1.0.99']];
    LookUpdateEverythingAction::run($this->owner);

    RunUpdateEverythingAction::run($this->site->run()->id);

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Refused)
        ->and($this->site->run()->reason)->toBe('composer_refused')
        ->and($this->site->run()->detail)->toContain('acme/reports needs core 1.0.99')
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('says that a package may not be downloaded, which is what a key that ran out leads to', function (): void {
    $this->site->processes->answers = ['--dry-run' => [100, "The 'https://packages.test/packages.json' URL required authentication (HTTP 401)."]];
    LookUpdateEverythingAction::run($this->owner);

    RunUpdateEverythingAction::run($this->site->run()->id);

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Refused)
        ->and($this->site->run()->reason)->toBe('no_download_right');
});

it('says why it does not start', function (Closure $prepare, UpdateEverythingStatus $status, string $reason): void {
    $this->site->stored($status, ['changes' => ComposerChanges::parse(UpdateEverythingSite::LIST)]);
    $prepare($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Refused)
        ->and($this->site->run()->reason)->toBe($reason)
        ->and($this->site->processes->ran('composer update'))->toBe($reason === 'nothing_to_update' ? 1 : 0);
})->with([
    'nothing would change' => [fn (UpdateEverythingSite $site): array => $site->processes->answers = ['--dry-run' => [0, 'Nothing to install, update or remove']], UpdateEverythingStatus::Looking, 'nothing_to_update'],
    'the site is closed already' => [function (): void {
        app()->maintenanceMode()->activate([]);
    }, UpdateEverythingStatus::Queued, 'closed_already'],
    'the server lost what the update needs' => [function (UpdateEverythingSite $site): void {
        $site->readiness('queue_worker', MarketplaceReadinessStatus::Warn);
    }, UpdateEverythingStatus::Queued, 'obstacles'],
]);

it('lets Composer read a paid extension that is up to date already', function (): void {
    sitePaidExtension();
    $read = [];
    $this->site->processes->answers = ['--dry-run' => [0, '', function () use (&$read): void {
        foreach (File::glob(storage_path('framework/composer/marketplace-auth-*/auth.json')) as $file) {
            $read[] = JsonCodec::decodeArray(File::get($file));
        }
    }]];

    resolve(UpdateEverythingComposer::class)->update(dryRun: true, timeoutSeconds: 10);

    expect($read)->toBe([['bearer' => ['packages.test' => 'a-token']]]);
});

it('lets Composer read a paid extension when the old versions are put back', function (): void {
    sitePaidExtension();
    $read = null;
    $this->site->restore = function (mixed $snapshot, int $seconds, array $hashes = [], ?string $home = null) use (&$read): bool {
        $read = JsonCodec::decodeArray(File::get($home . '/auth.json'));

        return true;
    };
    $this->site->processes->answers = ['--dry-run' => [0, UpdateEverythingSite::LIST], 'composer update' => [1, 'It broke here']];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($read)->toBe(['bearer' => ['packages.test' => 'a-token']])
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::WentBack)
        ->and(File::glob(storage_path('framework/composer/marketplace-auth-*')))->toBe([]);
});

it('puts no development packages on a site that was installed without them', function (): void {
    file_put_contents($this->site->directory . '/root/vendor/composer/installed.json', '{"packages":[],"dev":false}');
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        ->and($this->site->processes->ran('--no-dev'))->toBe(2);
});

it('does not offer an update it could not check afterwards', function (): void {
    $this->site->adminStatus = 500;
    LookUpdateEverythingAction::run($this->owner);

    RunUpdateEverythingAction::run($this->site->run()->id);

    expect($this->site->run()->reason)->toBe('pages_unreachable')
        ->and($this->site->processes->ran('--dry-run'))->toBe(0);
});

it('starts once, however many people press the button', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);

    expect(StartUpdateEverythingAction::run($this->owner, 'the-run', true))->toBeString()
        ->and(StartUpdateEverythingAction::run($this->owner, 'the-run', true))->toBeNull()
        ->and(LookUpdateEverythingAction::run($this->owner))->toBeFalse();
    Queue::assertPushed(UpdateEverythingJob::class, 1);
});

it('does not start from a list that is too old or was replaced', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);

    expect(StartUpdateEverythingAction::run($this->owner, 'another-list', true))->toBeNull();

    $this->travel(StartUpdateEverythingAction::LIST_SECONDS + 1)->seconds();

    expect(StartUpdateEverythingAction::run($this->owner, 'the-run', true))->toBeNull();
    Queue::assertNothingPushed();
});

it('needs the word of the person where nothing can copy the database', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);

    expect(fn (): mixed => StartUpdateEverythingAction::run($this->owner, 'the-run'))->toThrow(ValidationException::class)
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Ready);
});

it('closes the site, copies, updates, upgrades, checks and opens again, in that order', function (): void {
    $closed = [];
    $note = function () use (&$closed): void {
        $closed[] = app()->isDownForMaintenance();
    };
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST, $note],
        'composer update' => [0, '', $note],
        'capell:upgrade' => [0, '', $note],
        'capell:runtime-refresh' => [0, '', $note],
    ];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    $order = array_values(array_filter(array_map(
        static fn (string $line): ?string => preg_match('/(--dry-run|composer update|health-probe|capell:upgrade|runtime-refresh)/', str_contains($line, '--dry-run') ? '--dry-run' : $line, $match) === 1 ? $match[1] : null,
        $this->site->processes->commands,
    )));

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        ->and($order)->toBe(['--dry-run', 'composer update', 'health-probe', 'capell:upgrade', 'runtime-refresh'])
        ->and($closed)->toBe([false, true, true, false])
        ->and(app()->isDownForMaintenance())->toBeFalse()
        ->and(is_file(storage_path('framework/maintenance.php')))->toBeFalse()
        // The pages were asked behind the notice that visitors see.
        ->and(end($this->site->cookies))->toStartWith('laravel_maintenance=');
});

it('shows the new list instead of updating to something the person has not read', function (): void {
    $this->site->stored(UpdateEverythingStatus::Queued, ['changes' => [['name' => 'capell-app/core', 'from' => 'v1.0.98', 'to' => 'v1.0.99']]]);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Ready)
        ->and($this->site->run()->reason)->toBe('list_changed')
        ->and($this->site->run()->changes[0]['to'])->toBe('v1.0.100')
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('goes back by itself when a step before the database fails', function (string $command, string $reason, int $scripts): void {
    $this->site->processes->answers = ['--dry-run' => [0, UpdateEverythingSite::LIST], $command => [1, 'It broke here']];
    // The old versions start again once they are back.
    $this->site->restore = function () use ($command): bool {
        unset($this->site->processes->answers[$command]);

        return true;
    };
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::WentBack)
        ->and($this->site->run()->reason)->toBe($reason)
        ->and($this->site->run()->detail)->toContain('It broke here')
        ->and($this->site->restores)->toBe(1)
        // Once more for the old versions, whose files the new ones may have replaced.
        ->and($this->site->scripts)->toBe($scripts)
        ->and($this->site->processes->ran('view:clear'))->toBe(1)
        ->and($this->site->processes->ran('capell:upgrade'))->toBe(0)
        ->and(app()->isDownForMaintenance())->toBeFalse();
})->with([
    'Composer' => ['composer update', 'composer_failed', 1],
    'the new versions do not start' => ['capell:health-probe', 'does_not_start', 2],
]);

it('stays closed and says how to put the old versions back when that fails', function (string $installed, string $command): void {
    file_put_contents($this->site->directory . '/root/vendor/composer/installed.json', $installed);
    $this->site->restore = fn () => throw new RuntimeException('No network');
    $this->site->processes->answers = ['--dry-run' => [0, UpdateEverythingSite::LIST], 'composer update' => [1, 'It broke here']];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    $kept = storage_path('app/capell-update/before-the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->reason)->toBe('could_not_go_back')
        // With the old composer files: without them this would install the new versions on the old database.
        ->and($this->site->run()->command)->toBe(sprintf("cp '%s/composer.json' '%s/composer.lock' . && %s", $kept, $kept, $command))
        ->and(app()->isDownForMaintenance())->toBeTrue();
})->with([
    'with development packages' => ['{"packages":[],"dev":true}', 'composer install && php artisan up'],
    'without them' => ['{"packages":[],"dev":false}', 'composer install --no-dev && php artisan up'],
]);

it('starts with Composer again after going back has failed', function (): void {
    $this->site->processes->answers = ['--dry-run' => [0, UpdateEverythingSite::LIST], 'capell:health-probe' => [1, 'It broke here']];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->stage)->toBe(UpdateEverythingStage::Composer);

    $this->site->processes->answers = [];
    $this->site->processes->commands = [];

    expect(Artisan::call('capell:update-everything --continue'))->toBe(0)
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        ->and($this->site->processes->ran('composer update'))->toBe(1);
});

it('fetches a mended release when somebody tries again after the database upgrade failed', function (): void {
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [1, 'SQLSTATE: Duplicate column name', fn () => recordedUpgrade(UpgradeStage::Migrations)],
    ];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->stage)->toBe(UpdateEverythingStage::Upgrade);

    // Somebody opened the site in the meantime.
    app()->maintenanceMode()->deactivate();
    $closedDuringComposer = null;
    $this->site->processes->commands = [];
    $this->site->processes->answers = ['composer update' => [0, '', function () use (&$closedDuringComposer): void {
        $closedDuringComposer = app()->isDownForMaintenance();
    }]];

    expect(Artisan::call('capell:update-everything --continue'))->toBe(0)
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        ->and($this->site->processes->ran('composer update'))->toBe(1)
        ->and($this->site->processes->ran('capell:upgrade'))->toBe(1)
        ->and($closedDuringComposer)->toBeTrue()
        ->and($this->site->restores)->toBe(0)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('goes on with the versions in place when a second try cannot fetch newer ones', function (bool $halfReplaced, UpdateEverythingStatus $status, int $upgrades): void {
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [1, 'The server ran out of time', fn () => recordedUpgrade(UpgradeStage::Migrations)],
    ];
    queuedUpdate($this->site);
    RunUpdateEverythingAction::run('the-run');

    $this->site->processes->commands = [];
    $this->site->processes->answers = ['composer update' => [1, 'Could not resolve host', function () use ($halfReplaced): void {
        if ($halfReplaced) {
            file_put_contents($this->site->directory . '/root/composer.lock', '{"packages":[{"name":"capell-app/core"}]}');
        }
    }]];

    Artisan::call('capell:update-everything --continue');

    expect($this->site->run()->status)->toBe($status)
        ->and($this->site->processes->ran('capell:upgrade'))->toBe($upgrades)
        ->and(in_array('composer', $this->site->run()->notes, true))->toBe(! $halfReplaced)
        ->and(app()->isDownForMaintenance())->toBe($halfReplaced);

    if (! $halfReplaced) {
        return;
    }

    // Nobody knows what is in place now, so a Composer that fails once more must not lead to the upgrade.
    $this->site->processes->answers = ['composer update' => [1, 'Could not resolve host']];
    Artisan::call('capell:update-everything --continue');

    expect($this->site->run()->reason)->toBe('composer_failed')
        ->and($this->site->processes->ran('capell:upgrade'))->toBe(0);
})->with([
    'nothing was replaced' => [false, UpdateEverythingStatus::Succeeded, 1],
    'Composer stopped in the middle' => [true, UpdateEverythingStatus::Closed, 0],
]);

it('keeps the way into the closed site off the page visitors see and out of the log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry->message . json_encode($entry->context);
    });
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [1, 'It broke here', fn () => recordedUpgrade(UpgradeStage::Migrations)],
    ];
    queuedUpdate($this->site);
    RunUpdateEverythingAction::run('the-run');

    $this->site->processes->answers['composer update'] = [1, 'Could not resolve host'];
    Artisan::call('capell:update-everything --continue');

    $secret = (string) $this->site->run()->secret;

    expect($secret)->not->toBe('')
        ->and(app()->maintenanceMode()->data()['template'])
        ->toContain(__('capell-marketplace::update_everything.closed_page_title'))
        ->not->toContain($secret)
        ->and($logged)->not->toBeEmpty()
        ->and(implode("\n", $logged))->not->toContain($secret);
});

it('makes a new copy when the site was in use on its old database, and keeps the good one otherwise', function (bool $databaseChanged, ?string $copyLocation): void {
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'stage' => UpdateEverythingStage::Composer,
        'databaseChanged' => $databaseChanged,
        'copyLocation' => '/copies/before.sqlite',
        'notes' => ['styles'],
    ]);

    expect(Artisan::call('capell:update-everything --continue'))->toBe(0)
        // The person makes the copy on this site, so a new one has no place here.
        ->and($this->site->run()->copyLocation)->toBe($copyLocation)
        ->and($this->site->run()->notes)->toBe([]);
})->with([
    'the old database' => [false, null],
    'a database that has changed' => [true, '/copies/before.sqlite'],
]);

it('does not close a site again that somebody opened after asking for another try', function (): void {
    $this->site->stored(UpdateEverythingStatus::Closed, ['stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true, 'continueRequested' => true]);

    expect(Artisan::call('capell:update-everything --scheduled'))->toBe(0)
        ->and($this->site->processes->commands)->toBe([])
        ->and(app()->isDownForMaintenance())->toBeFalse();

    app()->maintenanceMode()->activate(['secret' => 'the-secret']);

    expect(Artisan::call('capell:update-everything --scheduled'))->toBe(0)
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded);
});

it('stays closed when another upgrade held the lock and this one then fails', function (): void {
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [RunCapellUpgradeAction::UPGRADE_LOCKED, 'Another upgrade is running.'],
    ];
    Sleep::whenFakingSleep(function (): void {
        $this->site->processes->answers['capell:upgrade'] = [1, 'A requirement is missing', fn () => recordedUpgrade(null)];
    });
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->reason)->toBe('upgrade_failed')
        ->and($this->site->restores)->toBe(0)
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

it('never puts old code on a database that has changed', function (): void {
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [1, 'SQLSTATE: no such column', fn () => recordedUpgrade(UpgradeStage::Migrations)],
    ];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->reason)->toBe('upgrade_failed')
        ->and($this->site->run()->detail)->toContain('no such column')
        ->and($this->site->restores)->toBe(0)
        ->and($this->site->run()->command)->toBe('php artisan capell:update-everything --continue')
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

it('is the only one to say what comes next, and asks the upgrade to leave that out', function (): void {
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    $upgrades = array_filter($this->site->processes->environments, static fn (string $line): bool => str_contains($line, 'capell:upgrade'), ARRAY_FILTER_USE_KEY);

    expect($upgrades)->not->toBeEmpty()->each->toHaveKey(UpgradeCommand::STEP_OF_ANOTHER_PROGRAM);
});

it('goes back when the upgrade refused before it touched the database', function (): void {
    $this->site->restore = fn (): bool => false;
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [1, 'A requirement is missing', fn () => recordedUpgrade(null)],
    ];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::WentBack)
        ->and($this->site->restores)->toBe(1)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('keeps the site closed when a page is broken after the upgrade', function (): void {
    $this->site->processes->answers = [
        '--dry-run' => [0, UpdateEverythingSite::LIST],
        'capell:upgrade' => [0, '', function (): void {
            $this->site->homeStatus = 500;
        }],
    ];
    queuedUpdate($this->site);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->reason)->toBe('pages_broken')
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

it('takes a stopped update up at the step it stopped at', function (): void {
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true, 'starts' => 1]);

    expect(Artisan::call('capell:update-everything --scheduled'))->toBe(0);

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        ->and($this->site->processes->ran('composer update'))->toBe(0)
        ->and($this->site->processes->ran('capell:upgrade'))->toBe(1)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('waits for the lock that a killed upgrade leaves behind', function (): void {
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true, 'starts' => 1]);
    $this->site->processes->answers = ['capell:upgrade' => [RunCapellUpgradeAction::UPGRADE_LOCKED, 'Another upgrade is running.']];

    $lock = resolve(DatabaseUpgradeLock::class);
    $token = $lock->acquire(CacheEnum::UpgradeLock->value, 60);
    $waits = 0;
    Sleep::whenFakingSleep(function () use (&$waits, $lock, $token): void {
        if (++$waits === 3) {
            $lock->release(CacheEnum::UpgradeLock->value, (string) $token);
            $this->site->processes->answers = [];
        }
    });

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded)
        // Every try leaves an upgrade in the history, so there is none while the lock is held.
        ->and($this->site->processes->ran('capell:upgrade'))->toBe(2);
});

it('leaves a running update to the process that does it', function (): void {
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Composer]);

    $this->site->store()->whileWorking(function (): void {
        expect($this->site->store()->hasStopped($this->site->run()))->toBeFalse();

        RunUpdateEverythingAction::run('the-run');
        expect(Artisan::call('capell:update-everything --continue'))->toBe(1);
    });

    expect($this->site->processes->commands)->toBe([])
        ->and($this->site->store()->hasStopped($this->site->run()))->toBeTrue();
});

it('waits for the first slow visit after an update', function (): void {
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Check, 'databaseChanged' => true]);
    $this->site->homeStatus = 504;
    Sleep::whenFakingSleep(function (): void {
        $this->site->homeStatus = 200;
    });

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Succeeded);
});

it('is not held up by the lock of the process that was stopped', function (): void {
    Cache::lock('capell-marketplace:composer-install', 7200)->get();
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Open]);

    RunUpdateEverythingAction::run('the-run');

    expect(Cache::lock('capell-marketplace:composer-install', 10)->get())->toBeTrue();
});

it('lets an extension that is being updated finish before a closed update goes on', function (): void {
    Cache::lock('capell-marketplace:composer-install', 60)->get();
    $this->site->stored(UpdateEverythingStatus::Closed, ['stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true, 'continueRequested' => true]);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->processes->commands)->toBe([])
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->continueRequested)->toBeTrue()
        ->and(Cache::lock('capell-marketplace:composer-install', 60)->get())->toBeFalse();
});

it('hands over to a person when going back keeps dying too', function (): void {
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Running, [
        'stage' => UpdateEverythingStage::Composer, 'starts' => 2 * RunUpdateEverythingAction::MAX_STARTS,
    ]);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->run()->reason)->toBe('could_not_go_back')
        ->and($this->site->run()->command)->toBe('php artisan up')
        ->and(app()->isDownForMaintenance())->toBeTrue();
});

it('gives up on an update whose process keeps dying', function (): void {
    $log = Log::spy();
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Running, [
        'stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true, 'starts' => RunUpdateEverythingAction::MAX_STARTS,
    ]);

    RunUpdateEverythingAction::run('the-run');

    $log->shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $context['reason'] === 'stopped_often'
        && $context['command'] === 'php artisan capell:update-everything --continue');
    expect($this->site->run()->reason)->toBe('stopped_often')
        ->and($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->processes->commands)->toBe([]);
});

it('leaves a failed update alone until somebody asks', function (): void {
    $this->site->stored(UpdateEverythingStatus::Closed, ['stage' => UpdateEverythingStage::Upgrade, 'databaseChanged' => true]);

    expect(Artisan::call('capell:update-everything --scheduled'))->toBe(0);

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Closed)
        ->and($this->site->processes->commands)->toBe([]);
});

it('waits its turn while an extension is being installed', function (): void {
    queuedUpdate($this->site);
    Cache::lock('capell-marketplace:composer-install', 60)->get();

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->reason)->toBe('busy')
        ->and($this->site->processes->commands)->toBe([]);
});

it('copies a SQLite database by itself into a folder only the site can read', function (): void {
    $database = $this->site->directory . '/site.sqlite';
    new PDO('sqlite:' . $database)->exec("create table posts (title text); insert into posts values ('Hello')");
    config()->set('database.connections.live', ['driver' => 'sqlite', 'database' => $database]);
    $default = config('database.default');
    config()->set('database.default', 'live');

    try {
        $copy = resolve(DatabaseCopy::class);
        $kind = $copy->kind();
        $path = $copy->make($kind);
    } finally {
        config()->set('database.default', $default);
    }

    $copied = new PDO('sqlite:' . $path)->query('select title from posts', PDO::FETCH_COLUMN, 0);

    expect($kind)->toBe(UpdateEverythingCopy::Automatic)
        ->and($path)->toStartWith(storage_path('app/capell-update/copies/'))
        ->and($copied instanceof PDOStatement ? iterator_to_array($copied) : [])->toBe(['Hello'])
        ->and(fileperms($path) & 0777)->toBe(0600);
});

it('changes nothing when the site cannot be closed for visitors', function (): void {
    queuedUpdate($this->site);
    app()->instance(MaintenanceMode::class, new class implements MaintenanceMode
    {
        public function activate(array $payload): void {}

        public function deactivate(): void {}

        public function active(): bool
        {
            return false;
        }

        public function data(): array
        {
            return [];
        }
    });

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::WentBack)
        ->and($this->site->run()->reason)->toBe('could_not_close')
        ->and($this->site->processes->ran('--dry-run'))->toBe(1)
        ->and($this->site->processes->ran('composer update'))->toBe(1);
});

it('changes nothing when the copy of the database fails', function (): void {
    queuedUpdate($this->site, ['copy' => UpdateEverythingCopy::Backup]);

    RunUpdateEverythingAction::run('the-run');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::WentBack)
        ->and($this->site->run()->reason)->toBe('no_copy')
        ->and($this->site->processes->ran('--dry-run'))->toBe(1)
        ->and($this->site->processes->ran('composer update'))->toBe(1)
        ->and(app()->isDownForMaintenance())->toBeFalse();
});

it('keeps the state in a file that the database and the cache cannot take away', function (): void {
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Upgrade]);
    Cache::flush();

    expect(resolve(UpdateEverythingStore::class)->read()?->stage)->toBe(UpdateEverythingStage::Upgrade)
        ->and(fileperms(storage_path('app/capell-update/run.json')) & 0777)->toBe(0600);
});

function sitePaidExtension(): void
{
    CapellCore::registerPackage('capell-app/paid-suite', version: '1.0.0');
    MarketplaceInstance::query()->create([
        'instance_id' => 'instance-update',
        'signing_secret_encrypted' => 'secret-value',
        'last_heartbeat_at' => now(),
    ]);
    config()->set('capell-marketplace.marketplace.base_url', 'https://marketplace.test/api');
    Http::swap(new Factory);
    Http::fake([
        'marketplace.test/api/extensions/by-composer*' => Http::response(['data' => [[
            'slug' => 'paid-suite',
            'name' => 'Paid Suite',
            'composer_name' => 'capell-app/paid-suite',
            'kind' => 'package',
            'price_cents' => 4900,
            'is_paid' => true,
            'latest_version' => '1.0.0',
        ]]]),
        'marketplace.test/api/extensions/upgrade-authorization' => Http::response(['data' => [
            'composer_name' => 'capell-app/paid-suite',
            'version_constraint' => '^1.0.0',
            'composer_auth' => ['type' => 'bearer', 'repository_url' => 'https://packages.test/composer', 'host' => 'packages.test', 'token' => 'a-token'],
        ]]),
        '*' => Http::response(),
    ]);
}

/** @param  array<string, mixed>  $values */
function queuedUpdate(UpdateEverythingSite $site, array $values = []): void
{
    $site->stored(UpdateEverythingStatus::Queued, ['changes' => ComposerChanges::parse(UpdateEverythingSite::LIST), ...$values]);
}

function recordedUpgrade(?UpgradeStage $reached): void
{
    $run = UpgradeRun::query()->create(['status' => UpgradeRunStatus::Failed, 'dry_run' => false]);
    $run->events()->create([
        'level' => UpgradeRunEventLevel::Info,
        'stage' => $reached,
        'message' => 'Recorded by the upgrade',
        'occurred_at' => now(),
    ]);
}

it('leaves a trace and the run itself when the queue gives up', function (): void {
    $log = Log::spy();
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Composer]);

    new UpdateEverythingJob('the-run')->failed(new RuntimeException('Killed'));

    $log->shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $context['run'] === 'the-run');
    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Running);
});
