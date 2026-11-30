<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult(0, ''));

    $this->hostConfigPath = config_path('paginateroute.php');
    $this->originalHostConfig = File::exists($this->hostConfigPath) ? File::get($this->hostConfigPath) : null;
});

afterEach(function (): void {
    if ($this->originalHostConfig === null) {
        File::delete($this->hostConfigPath);

        return;
    }

    File::put($this->hostConfigPath, $this->originalHostConfig);
});

it('keeps a config file the host has already changed when upgrading', function (): void {
    $hostConfig = "<?php\n\nreturn ['mode' => 'normal'];\n";
    File::put($this->hostConfigPath, $hostConfig);

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(0);

    expect(File::get($this->hostConfigPath))->toBe($hostConfig);
});

it('publishes a config file the host does not have yet when upgrading', function (): void {
    File::delete($this->hostConfigPath);

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(0);

    expect(File::get($this->hostConfigPath))
        ->toBe(File::get(dirname(__DIR__, 3) . '/publishes/config/paginateroute.php'));
});
