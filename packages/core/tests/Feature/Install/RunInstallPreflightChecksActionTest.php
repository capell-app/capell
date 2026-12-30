<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Actions\Install\RunInstallPreflightChecksAction;
use Capell\Core\Contracts\Database\DatabasePlatform;
use Capell\Core\Data\Install\InstallReadinessCheckData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Install\InstallReadinessStatus;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Tests\Support\Install\HostUsersTable;
use Capell\Core\Tests\Support\Install\RecordingInstallProgressReporter;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;

function runInstallPreflightInput(string $siteUrl = 'https://example.test'): InstallInputData
{
    return new InstallInputData(
        siteUrl: $siteUrl,
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
}

function installReadinessCheck(mixed $value): InstallReadinessCheckData
{
    throw_unless($value instanceof InstallReadinessCheckData, RuntimeException::class, 'Expected an install readiness check.');

    return $value;
}

it('passes every environment check on a machine that is ready', function (): void {
    $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
    $statuses = collect($report->checks)->pluck('status', 'key');

    foreach (['runtime', 'filesystem', 'database-configuration', 'site-url'] as $key) {
        expect($statuses->get($key))->toBe(InstallReadinessStatus::Passed, $key);
    }

    expect(fn (): mixed => RunInstallPreflightChecksAction::run(runInstallPreflightInput(), new RecordingInstallProgressReporter))
        ->not->toThrow(RuntimeException::class);
});

it('blocks installation when the site URL is invalid', function (): void {
    expect(fn (): mixed => RunInstallPreflightChecksAction::run(
        new InstallInputData(
            siteUrl: 'not-a-url',
            packages: [],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
        ),
        new RecordingInstallProgressReporter,
    ))->toThrow(RuntimeException::class, 'Install preflight failed');
});

it('reports missing installation root paths as blocking filesystem checks', function (): void {
    $originalBasePath = base_path();
    $temporaryBasePath = sys_get_temp_dir() . '/capell-preflight-' . bin2hex(random_bytes(8));
    File::makeDirectory($temporaryBasePath);
    app()->setBasePath($temporaryBasePath);

    try {
        $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
    } finally {
        app()->setBasePath($originalBasePath);
        File::deleteDirectory($temporaryBasePath);
    }

    $filesystemCheck = installReadinessCheck(collect($report->checks)->firstWhere('key', 'filesystem'));

    expect($filesystemCheck)
        ->and($filesystemCheck->status)->toBe(InstallReadinessStatus::Blocked)
        ->and($filesystemCheck->message)->toContain('composer.json is missing or unreadable.')
        ->and($filesystemCheck->message)->toContain('does not exist.');
});

it('reports existing but non-writable installation root paths', function (): void {
    $originalBasePath = base_path();
    $temporaryBasePath = sys_get_temp_dir() . '/capell-preflight-' . bin2hex(random_bytes(8));
    $paths = [
        $temporaryBasePath . '/bootstrap/cache',
        $temporaryBasePath . '/storage',
        $temporaryBasePath . '/database',
    ];

    File::makeDirectory($temporaryBasePath);
    foreach ($paths as $path) {
        File::makeDirectory($path, 0755, true);
        chmod($path, 0555);
    }

    app()->setBasePath($temporaryBasePath);

    try {
        $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
    } finally {
        app()->setBasePath($originalBasePath);
        foreach ($paths as $path) {
            chmod($path, 0755);
        }

        File::deleteDirectory($temporaryBasePath);
    }

    $filesystemCheck = installReadinessCheck(collect($report->checks)->firstWhere('key', 'filesystem'));

    expect($filesystemCheck->message)->toContain('is not writable.');
});

it('reports missing, unsupported, and extension-incomplete database configuration', function (): void {
    $originalDatabaseDefault = config('database.default');
    $originalDatabaseConnections = config('database.connections');

    try {
        config([
            'database.default' => 'missing_connection',
            'database.connections.missing_connection' => null,
        ]);

        $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
        $databaseCheck = installReadinessCheck(collect($report->checks)->firstWhere('key', 'database-configuration'));

        expect($databaseCheck->status)->toBe(InstallReadinessStatus::Blocked)
            ->and($databaseCheck->message)->toContain('database connection');

        config([
            'database.default' => 'unsupported_connection',
            'database.connections.unsupported_connection.driver' => 'sqlsrv',
        ]);

        $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
        $databaseCheck = installReadinessCheck(collect($report->checks)->firstWhere('key', 'database-configuration'));

        expect($databaseCheck->status)->toBe(InstallReadinessStatus::Blocked)
            ->and($databaseCheck->message)->toContain('sqlsrv');

        $platform = Mockery::mock(DatabasePlatform::class);
        $platform->shouldReceive('drivers')->andReturn(['mysql']);
        $platform->shouldReceive('phpExtension')->andReturn('capell_missing_extension');
        $originalRegistry = resolve(DatabasePlatformRegistry::class);
        app()->instance(DatabasePlatformRegistry::class, new DatabasePlatformRegistry([$platform]));
        CapellDatabase::clearResolvedInstance(DatabasePlatformRegistry::class);

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
        ]);

        try {
            $report = RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput());
            $databaseCheck = installReadinessCheck(collect($report->checks)->firstWhere('key', 'database-configuration'));
        } finally {
            app()->instance(DatabasePlatformRegistry::class, $originalRegistry);
            CapellDatabase::clearResolvedInstance(DatabasePlatformRegistry::class);
        }

        expect($databaseCheck->status)->toBe(InstallReadinessStatus::Blocked)
            ->and($databaseCheck->message)->toContain('mysql', 'capell_missing_extension');
    } finally {
        config([
            'database.default' => $originalDatabaseDefault,
            'database.connections' => $originalDatabaseConnections,
        ]);
    }
});

it('stops where users have no whole-number key, before anything is installed', function (Closure $key, bool $stops): void {
    $check = HostUsersTable::keyedBy(
        $key,
        static fn (): mixed => collect(RunInstallPreflightChecksAction::make()->report(runInstallPreflightInput())->blockingChecks())->firstWhere('key', 'user-key'),
    );

    expect($check instanceof InstallReadinessCheckData)->toBe($stops);

    if ($stops) {
        expect(installReadinessCheck($check)->message)->toBe(__('capell-core::install.user_key.not_a_number'))
            ->and(installReadinessCheck($check)->remediation)->not->toBeEmpty();
    }
})->with([
    'UUID' => [static fn (Blueprint $table): mixed => $table->uuid('id')->primary(), true],
    'ULID' => [static fn (Blueprint $table): mixed => $table->ulid('id')->primary(), true],
    'whole number' => [static fn (Blueprint $table): mixed => $table->id(), false],
]);

it('freshly resolves the combined selected packages before installation', function (): void {
    $factory = FakeProcessFactory::bind()->byDefault(exitCode: 2, errorOutput: "\e[31mdependency conflict\e[0m\n");
    $input = new InstallInputData(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        extraPackages: ['capell-app/admin', 'capell-app/frontend'],
    );
    $action = RunInstallPreflightChecksAction::make();

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $report = $action->report($input);
        $selectedCheck = collect($report->checks)->firstWhere('key', 'selected-packages');
        expect($selectedCheck)->toBeInstanceOf(InstallReadinessCheckData::class);
        $check = installReadinessCheck($selectedCheck);
        expect($check->status)->toBe(InstallReadinessStatus::Blocked)
            ->and($check->message)->toBe('dependency conflict')
            ->and($check->remediation)->toContain('Composer repositories');
    }

    expect($factory->commands())->toHaveCount(2);
    foreach ($factory->commands() as $command) {
        expect($command)->toContain('require', '--dry-run', '--no-scripts', '--no-plugins', 'capell-app/admin:*', 'capell-app/frontend:*');
    }

    $reporter = new RecordingInstallProgressReporter;
    expect(fn (): mixed => runBoundAction(RunInstallPreflightChecksAction::class, $action, $input, $reporter))->toThrow(RuntimeException::class, 'dependency conflict');
    expect(implode(' ', $reporter->lines))->toContain('dependency conflict');
});

it('preflights the same explicit and prerelease constraints that installation will require', function (): void {
    GetPluginsAction::mock()->shouldReceive('handle')->with('download')->andReturn(collect([
        'capell-app/address' => new PackageData(name: 'capell-app/address', type: PackageTypeEnum::Plugin, version: '1.1.0-beta.45'),
    ]));
    $factory = FakeProcessFactory::bind();
    $input = new InstallInputData(
        siteUrl: 'https://example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        extraPackages: ['capell-app/address', 'vendor/explicit:^2.0'],
    );

    $check = installReadinessCheck(collect(RunInstallPreflightChecksAction::make()->report($input)->checks)->firstWhere('key', 'selected-packages'));
    expect($check->status)->toBe(InstallReadinessStatus::Passed);
    expect($factory->commands()[0])->toContain('capell-app/address:^1.1.0-beta.45', 'vendor/explicit:^2.0', '--dry-run');
});
