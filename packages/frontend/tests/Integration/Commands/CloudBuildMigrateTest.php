<?php

declare(strict_types=1);

use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
    $this->originalDefaultConnection = config('database.default');
    $this->originalSettingsPaths = [config('settings.migrations_path'), config('settings.migrations_paths')];

    $this->migrator = resolve(Migrator::class);
    $this->originalMigrationPaths = $this->migrator->paths();
    // This empty Cloud host has no harness fixtures supplying its settings table.
    new ReflectionProperty($this->migrator, 'paths')->setValue($this->migrator, []);
});

afterEach(function (): void {
    new ReflectionProperty($this->migrator, 'paths')->setValue($this->migrator, $this->originalMigrationPaths);
    DB::purge('cloud_empty');
    config([
        'database.default' => $this->originalDefaultConnection,
        'settings.migrations_path' => $this->originalSettingsPaths[0],
        'settings.migrations_paths' => $this->originalSettingsPaths[1],
    ]);
    $this->workspace->restore();
});

it('migrates an empty database after only the Cloud build step has run', function (): void {
    // Laravel Cloud builds with capell:frontend-install, then its deploy command runs
    // `migrate --force` on an empty database before capell:install has ever run.
    $database = $this->workspace->root . '/cloud-empty.sqlite';
    File::put($database, '');
    config([
        'database.connections.cloud_empty' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true],
        'database.default' => 'cloud_empty',
        'settings.migrations_path' => null,
        'settings.migrations_paths' => [database_path('settings')],
    ]);
    File::put(base_path('vite.config.js'), "export default { input: ['resources/js/app.js'] };\n");
    app()->bind('capell.tailwind.generator', fn (): object => new readonly class($this->workspace->root)
    {
        public function __construct(private string $root) {}

        /** @return list<string> */
        public function generate(?string $outputPath = null): array
        {
            $path = $outputPath ?? $this->root . '/resources/css/frontend.css';
            File::ensureDirectoryExists(dirname($path));
            File::put($path, '/* generated */');

            return [$path];
        }
    });

    artisanCommand('capell:frontend-install', ['--no-interaction' => true])->assertExitCode(0);

    expect(File::glob(database_path('migrations/*_create_settings_table.php')))->toHaveCount(1)
        ->and(Schema::hasTable('settings'))->toBeFalse();

    $exitCode = Artisan::call('migrate', [
        '--force' => true,
        '--realpath' => true,
        '--path' => [database_path('migrations'), database_path('settings')],
    ]);

    expect($exitCode)->toBe(0, Artisan::output())
        ->and(Schema::hasTable('settings'))->toBeTrue()
        ->and(DB::table('settings')->where('group', 'frontend')->where('name', 'cache_enabled')->exists())->toBeTrue();
});
