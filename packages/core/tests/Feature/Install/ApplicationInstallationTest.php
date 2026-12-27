<?php

declare(strict_types=1);

use Capell\Core\Support\Install\ApplicationInstallation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

function applicationInstallation(?string $composerRoot = null): ApplicationInstallation
{
    return new ApplicationInstallation(app(), $composerRoot ?? base_path());
}

function installationRecord(): ?bool
{
    $path = applicationInstallation()->path();

    return is_file($path) ? json_decode((string) file_get_contents($path), true)['installed'] : null;
}

function recordInstallation(bool $installed, int $secondsAgo = 0): void
{
    File::ensureDirectoryExists(dirname(applicationInstallation()->path()));
    File::put(applicationInstallation()->path(), json_encode(['installed' => $installed, 'checked_at' => Date::now()->getTimestamp() - $secondsAgo], JSON_THROW_ON_ERROR));
}

beforeEach(function (): void {
    // An application folder of its own: other tests leave files that name Capell in the shared one.
    $this->originalBasePath = base_path();
    $this->hostRoot = storage_path('framework/testing/host-app-' . bin2hex(random_bytes(6)));
    $this->hostFile = $this->hostRoot . '/app/ExampleOfTheHost.php';
    File::ensureDirectoryExists(dirname($this->hostFile));
    File::ensureDirectoryExists($this->hostRoot . '/storage/framework/cache');
    app()->setBasePath($this->hostRoot);
});

afterEach(function (): void {
    app()->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->hostRoot);
});

it('counts as installed until something says otherwise', function (): void {
    expect(applicationInstallation()->isInstalled())->toBeTrue();
});

it('records after Composer ran whether the files of the application name Capell', function (string $contents, bool $installed): void {
    File::put($this->hostFile, $contents);

    DB::enableQueryLog();
    applicationInstallation()->checkFiles();

    expect(installationRecord())->toBe($installed)
        ->and(DB::getQueryLog())->toBe([]);
})->with([
    'only required' => ['<?php // Nothing of the kind.', false],
    'installed' => ['<?php use Capell\Admin\Filament\Plugin\CapellAdminPlugin;', true],
]);

it('writes nothing for an application that Composer does not manage', function (): void {
    applicationInstallation(sys_get_temp_dir())->checkFiles();
    applicationInstallation(sys_get_temp_dir())->checkDatabase();

    expect(installationRecord())->toBeNull();
});

it('finds an installation made elsewhere from the database', function (): void {
    recordInstallation(false, secondsAgo: 120);

    applicationInstallation()->checkAgain();

    expect(installationRecord())->toBeTrue();
});

it('asks the database at most once a minute', function (bool $installed, int $secondsAgo, bool $asks): void {
    recordInstallation($installed, $secondsAgo);

    DB::enableQueryLog();
    applicationInstallation()->checkAgain();

    expect(DB::getQueryLog() !== [])->toBe($asks);
})->with([
    'not installed, asked just now' => [false, 5, false],
    'not installed, asked a while ago' => [false, 120, true],
    'installed' => [true, 100_000, false],
]);

it('keeps the record of an installation when Composer runs in the middle of it', function (): void {
    recordInstallation(true);

    applicationInstallation()->checkFiles();

    expect(installationRecord())->toBeTrue();
});

it('goes on waiting while the tables of Capell are missing', function (): void {
    recordInstallation(false, secondsAgo: 120);
    Schema::shouldReceive('hasTable')->andReturnFalse();

    applicationInstallation()->checkAgain();

    expect(installationRecord())->toBeFalse();
});

it('waits a minute before it asks a database again that did not answer', function (): void {
    recordInstallation(false, secondsAgo: 120);
    Schema::shouldReceive('hasTable')->once()->andThrow(new RuntimeException('The database is away.'));

    applicationInstallation()->checkAgain();
    applicationInstallation()->checkAgain();

    expect(installationRecord())->toBeFalse();
});

it('holds a callback back until an installation begins, and runs it once', function (): void {
    recordInstallation(false);
    $installation = applicationInstallation();
    $runs = 0;
    $installation->whenInstalled(function () use (&$runs): void {
        $runs++;
    });

    expect($runs)->toBe(0);

    $installation->begin();
    $installation->begin();

    expect($runs)->toBe(1)->and(installationRecord())->toBeTrue();
});

it('runs what was held back while providers registered once the configuration says embedded', function (): void {
    recordInstallation(false);
    $installation = applicationInstallation();
    $order = [];
    $installation->whenInstalled(function () use (&$order): void {
        $order[] = 'registering';
    });
    config(['capell.install.mode' => 'embedded']);
    $installation->whenInstalled(function () use (&$order): void {
        $order[] = 'booting';
    });

    expect($order)->toBe(['registering', 'booting']);
});

it('counts an application that has Capell in its own panel as installed', function (): void {
    recordInstallation(false);
    config(['capell.install.mode' => 'embedded']);

    expect(applicationInstallation()->isInstalled())->toBeTrue();
});
