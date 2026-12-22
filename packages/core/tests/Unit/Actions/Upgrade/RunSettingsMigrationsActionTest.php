<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunSettingsMigrationsAction;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

it('persists a settings migration and leaves settings untouched during a dry run', function (bool $dryRun): void {
    $directory = sys_get_temp_dir() . '/capell-settings-upgrade-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($directory);
    $migration = '2099_01_01_000001_settings_fixture';
    File::put($directory . '/' . $migration . '.php', <<<'PHP'
        <?php
        return new class extends Spatie\LaravelSettings\Migrations\SettingsMigration {
            #[Override]
            public function up(): void {
                $this->migrator->add('upgrade_fixture.enabled', true);
            }
        };
        PHP);
    config(['settings.migrations_paths' => [$directory]]);
    // Consumers may expose this optional command; the supported settings version
    // registers its migrations with Laravel's migrator instead.
    Artisan::command('settings:migrate {--force}', fn (): int => $this->call('migrate', ['--force' => (bool) $this->option('force'), '--path' => [$directory], '--realpath' => true]));
    if (! Schema::hasTable('settings')) {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->json('payload');
            $table->timestamps();
        });
    }

    try {
        $result = RunSettingsMigrationsAction::run(dryRun: $dryRun);
        $setting = DB::table('settings')->where('group', 'upgrade_fixture')->where('name', 'enabled')->first();
        expect($result->exitCode)->toBe(0)
            ->and($setting !== null)->toBe(! $dryRun)
            ->and(DB::table('migrations')->where('migration', $migration)->exists())->toBe(! $dryRun);
        if ($dryRun) {
            expect($result->output)->toContain('[dry-run]');
        } else {
            expect(json_decode((string) $setting?->payload, true, flags: JSON_THROW_ON_ERROR))->toBeTrue();
        }
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['apply' => false, 'dry run' => true]);

it('runs pending settings migrations through the migrator for a full upgrade when settings:migrate is not registered', function (): void {
    expect(Artisan::all())->not->toHaveKey('settings:migrate');

    $directory = sys_get_temp_dir() . '/capell-settings-upgrade-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($directory);
    $migration = '2099_01_01_000002_settings_fixture_without_command';
    File::put($directory . '/' . $migration . '.php', <<<'PHP'
        <?php
        return new class extends Spatie\LaravelSettings\Migrations\SettingsMigration {
            #[Override]
            public function up(): void {
                $this->migrator->add('upgrade_fixture.without_command', true);
            }
        };
        PHP);
    config(['settings.migrations_path' => null, 'settings.migrations_paths' => [$directory, $directory . '/missing']]);
    if (! Schema::hasTable('settings')) {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->json('payload');
            $table->timestamps();
        });
    }

    try {
        $unattended = RunSettingsMigrationsAction::run();
        expect($unattended->output)->toContain('skipped')
            ->and(DB::table('migrations')->where('migration', $migration)->exists())->toBeFalse();

        $result = RunSettingsMigrationsAction::run(includePublished: true);
        $again = RunSettingsMigrationsAction::run(includePublished: true);

        expect($result->exitCode)->toBe(0)
            ->and($again->exitCode)->toBe(0)
            ->and(DB::table('settings')->where('group', 'upgrade_fixture')->where('name', 'without_command')->count())->toBe(1)
            ->and(DB::table('migrations')->where('migration', $migration)->count())->toBe(1);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('runs settings migrations Capell published to database/settings when Spatie points elsewhere', function (): void {
    $published = database_path('settings');
    File::ensureDirectoryExists($published);
    $migration = '2099_01_01_000003_published_settings_fixture';
    $file = $published . '/' . $migration . '.php';
    File::put($file, <<<'PHP'
        <?php
        return new class extends Spatie\LaravelSettings\Migrations\SettingsMigration {
            #[Override]
            public function up(): void {
                $this->migrator->add('upgrade_fixture.published', true);
            }
        };
        PHP);
    config(['settings.migrations_path' => null, 'settings.migrations_paths' => [sys_get_temp_dir() . '/capell-custom-settings-' . bin2hex(random_bytes(4))]]);
    if (! Schema::hasTable('settings')) {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->json('payload');
            $table->timestamps();
        });
    }

    try {
        expect(RunSettingsMigrationsAction::run(includePublished: true)->exitCode)->toBe(0)
            ->and(DB::table('settings')->where('group', 'upgrade_fixture')->where('name', 'published')->exists())->toBeTrue();
    } finally {
        File::delete($file);
    }
});

it('leaves copies of the host permission migrations unrun when the settings paths include the host migrations folder', function (InstallMode $mode, bool $onlyLeftover): void {
    $leftover = InstallMode::HOST_PERMISSION_MIGRATIONS[2];
    $ordinary = '2099_01_01_000004_ordinary_change';
    $names = $onlyLeftover ? [$leftover] : [$leftover, $ordinary];
    $original = database_path();
    $directory = sys_get_temp_dir() . '/capell-settings-leftovers-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($directory . '/migrations');
    foreach ($names as $name) {
        File::put($directory . '/migrations/' . $name . '.php', "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration\n{\n    public function up(): void {}\n};\n");
    }

    DB::table('migrations')->whereIn('migration', $names)->delete();
    app()->useDatabasePath($directory);
    config(['capell.install.mode' => $mode->value, 'settings.migrations_path' => null, 'settings.migrations_paths' => [$directory . '/migrations']]);

    try {
        expect(RunSettingsMigrationsAction::run(includePublished: true)->exitCode)->toBe(0)
            ->and(DB::table('migrations')->whereIn('migration', $names)->orderBy('migration')->pluck('migration')->all())
            ->toBe($mode === InstallMode::Embedded ? array_slice($names, 1) : $names)
            ->and(File::exists($directory . '/migrations/' . $leftover . '.php'))->toBeTrue();
    } finally {
        app()->useDatabasePath($original);
        File::deleteDirectory($directory);
    }
})->with(['embedded' => InstallMode::Embedded, 'standalone' => InstallMode::Standalone])->with(['with another migration' => false, 'alone' => true]);
