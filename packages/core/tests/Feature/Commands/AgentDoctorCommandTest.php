<?php

declare(strict_types=1);

use Capell\Core\Actions\Diagnostics\BuildAgentDoctorReportAction;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\PackageCapability;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Page;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function registerAgentDoctorProbeTheme(): void
{
    resolve(ThemeRegistry::class)->register(new ThemeDefinitionData(
        key: 'doctor-probe-theme',
        name: 'Doctor probe',
        description: 'A theme the doctor must list.',
        package: 'vendor/doctor-probe-theme',
        previewImage: '/preview.svg',
        tags: [],
        bestFit: [],
        presets: [],
        extends: 'default',
    ));
}

/** Fail selected database reads like an unreachable server, with secrets in the driver message. */
function failAgentDoctorDatabaseReads(?Closure $shouldFail = null): void
{
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($shouldFail): void {
        if ($shouldFail instanceof Closure && ! $shouldFail($query)) {
            return;
        }

        $driverError = new class('SQLSTATE[HY000] [2002] Connection refused: db-secret.internal:3306 user=capell_secret_user password=hunter2-secret') extends PDOException
        {
            /** @var string PDO reports the SQLSTATE as the exception code. */
            protected $code = 'HY000';
        };

        throw new QueryException('mysql', $query, $bindings, $driverError);
    });
}

/** @return array<string, mixed> */
function agentDoctorReport(): array
{
    expect(Artisan::call('capell:agent:doctor', ['--json' => true]))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('reports what an agent can build with as one JSON document', function (): void {
    registerAgentDoctorProbeTheme();
    CapellCore::registerPageType(new PageTypeData('doctor-probe-page', Page::class, 'Doctor probe page'));
    resolve(ExtensionContributionReceiptRegistry::class)->recordContribution(
        ExtensionContributionType::BuilderBlock,
        'doctor-probe-block',
        'Vendor\\Probe\\Block',
        'Vendor\\Probe\\Provider',
        'admin',
    );

    $report = agentDoctorReport();

    expect($report['capell-agent-doctor'])->toBe(2)
        ->and(array_column($report['themes'], 'key'))->toContain('doctor-probe-theme')
        ->and(collect($report['themes'])->firstWhere('key', 'doctor-probe-theme'))->toMatchArray(['extends' => 'default', 'installed' => false])
        ->and(array_column($report['pageTypes'], 'name'))->toContain('doctor-probe-page')
        ->and(array_column($report['widgets'], 'key'))->toContain('doctor-probe-block')
        ->and(array_column($report['makers'], 'key'))->toContain('core.action')
        ->and(collect($report['makers'])->firstWhere('key', 'core.action')['command'])->toBe('php artisan capell:make core.action --name=<Name> --dry-run')
        ->and(array_column($report['packages'], 'name'))->toContain('capell-app/core')
        ->and(array_column($report['commands'], 'command'))->toContain('php artisan capell:make')
        ->and($report['diagnostics'])->toBe([]);
});

it('reports a theme with a theme record as installed', function (): void {
    registerAgentDoctorProbeTheme();
    Theme::factory()->create(['key' => 'doctor-probe-theme']);

    expect(collect(agentDoctorReport()['themes'])->firstWhere('key', 'doctor-probe-theme')['installed'])->toBeTrue();
});

it('reports theme install state as unknown, without the database error text, when the theme records cannot be read', function (): void {
    registerAgentDoctorProbeTheme();
    Theme::factory()->create(['key' => 'doctor-probe-theme']);
    failAgentDoctorDatabaseReads();

    $json = Artisan::call('capell:agent:doctor', ['--json' => true]) === 0 ? Artisan::output() : '';
    $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect(collect($report['themes'])->firstWhere('key', 'doctor-probe-theme')['installed'])->toBeNull()
        ->and($report['diagnostics'])->toHaveCount(1)
        ->and($report['diagnostics'][0]['id'])->toBe('themes.records-unreadable')
        ->and($report['diagnostics'][0]['message'])->toContain('SQLSTATE HY000');

    Artisan::call('capell:agent:doctor');
    $table = Artisan::output();

    expect($table)->toMatch('/doctor-probe-theme\b.*\bunknown\b/')
        ->toContain('Theme install state is unknown');

    foreach ([$json, $table] as $output) {
        expect($output)->not->toContain('db-secret.internal')
            ->not->toContain('capell_secret_user')
            ->not->toContain('hunter2-secret')
            ->not->toContain('Connection refused');
    }
});

function registerAgentDoctorProbePackage(): void
{
    CapellCore::registerPackage('vendor/doctor-probe-package');
}

it('reports a non-core package as not installed when it has no extension record', function (): void {
    registerAgentDoctorProbePackage();

    $packages = collect(agentDoctorReport()['packages']);

    expect($packages->firstWhere('name', 'vendor/doctor-probe-package')['installed'])->toBeFalse()
        ->and($packages->firstWhere('name', 'capell-app/core')['installed'])->toBeTrue();
});

it('reports non-core package install state as unknown, without the database error text, when the extension records cannot be read', function (): void {
    registerAgentDoctorProbePackage();
    failAgentDoctorDatabaseReads();

    $json = Artisan::call('capell:agent:doctor', ['--json' => true]) === 0 ? Artisan::output() : '';
    $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $packages = collect($report['packages']);
    $ids = array_column($report['diagnostics'], 'id');

    expect($packages->firstWhere('name', 'vendor/doctor-probe-package')['installed'])->toBeNull()
        // Core does not depend on the extension records.
        ->and($packages->firstWhere('name', 'capell-app/core')['installed'])->toBeTrue()
        ->and($ids)->toContain('packages.records-unreadable')
        ->and(collect($report['diagnostics'])->firstWhere('id', 'packages.records-unreadable')['message'])->toContain('SQLSTATE HY000');

    Artisan::call('capell:agent:doctor');
    $table = Artisan::output();

    expect($table)->toMatch('/vendor\/doctor-probe-package\b.*\bunknown\b/')
        ->toContain('Install state of non-core packages is unknown');

    foreach ([$json, $table] as $output) {
        expect($output)->not->toContain('db-secret.internal')
            ->not->toContain('capell_secret_user')
            ->not->toContain('hunter2-secret')
            ->not->toContain('Connection refused');
    }
});

it('preserves a boot extension read failure after the database recovers', function (string $failurePoint): void {
    CapellCore::clearExtensionCache();
    if ($failurePoint === 'individual record') {
        CapellCore::registerPackage('vendor/preloaded-probe');
        CapellCore::isPackageInstalled('vendor/preloaded-probe');
    }

    registerAgentDoctorProbePackage();
    // Another worker's record write does not clear this runtime's lifecycle snapshot.
    DB::table('capell_extensions')->insert([
        'composer_name' => 'vendor/doctor-probe-package',
        'status' => ExtensionStatusEnum::Enabled->value,
        'installed_at' => now(),
    ]);
    $reads = new class
    {
        public bool $recovered = false;

        public int $failed = 0;
    };
    // Use the active driver's identifier quoting (and any configured table prefix).
    $extensionTable = DB::connection()->getQueryGrammar()->wrapTable('capell_extensions');
    failAgentDoctorDatabaseReads(function (string $query) use ($reads, $failurePoint, $extensionTable): bool {
        if ($reads->recovered) {
            return false;
        }

        if ($failurePoint !== 'schema' && ! str_contains($query, $extensionTable)) {
            return false;
        }

        if ($failurePoint === 'preload only' && $reads->failed > 0) {
            return false;
        }

        $reads->failed++;
        throw_if($failurePoint === 'records' && $reads->failed > 1, RuntimeException::class, 'A later extension read also failed.');

        return true;
    });

    // This is the lifecycle read used to decide provider admission during boot.
    CapellCore::isPackageInstalled('vendor/doctor-probe-package');
    expect($reads->failed)->toBeGreaterThan(0);
    $reads->recovered = true;
    expect(CapellExtension::query()->where('composer_name', 'vendor/doctor-probe-package')->exists())->toBeTrue();

    $report = agentDoctorReport();
    $packages = collect($report['packages']);
    expect($packages->firstWhere('name', 'vendor/doctor-probe-package')['installed'])->toBeNull()
        ->and($packages->firstWhere('name', 'capell-app/core')['installed'])->toBeTrue()
        ->and(collect($report['diagnostics'])->firstWhere('id', 'packages.records-unreadable')['message'])->toContain('SQLSTATE HY000');

    Artisan::call('capell:agent:doctor');
    $table = Artisan::output();
    expect($table)->toMatch('/vendor\/doctor-probe-package\b.*\bunknown\b/');

    foreach ([json_encode($report, JSON_THROW_ON_ERROR), $table] as $output) {
        expect($output)->not->toContain('db-secret.internal')
            ->not->toContain('capell_secret_user')
            ->not->toContain('hunter2-secret')
            ->not->toContain('Connection refused');
    }

    // A deliberate runtime refresh starts a new lifecycle snapshot.
    CapellCore::clearExtensionCache();
    $refreshed = agentDoctorReport();
    expect(collect($refreshed['packages'])->firstWhere('name', 'vendor/doctor-probe-package')['installed'])->toBeTrue()
        ->and($refreshed['diagnostics'])->toBe([]);
})->with(['records', 'preload only', 'individual record', 'schema']);

it('reports unknown when a package registered after preload first fails to read inside doctor', function (): void {
    CapellCore::registerPackage('vendor/preloaded-probe');
    CapellCore::isPackageInstalled('vendor/preloaded-probe');
    registerAgentDoctorProbePackage();
    // Preserve the first package's preload, as with a record written by another worker.
    DB::table('capell_extensions')->insert([
        'composer_name' => 'vendor/doctor-probe-package',
        'status' => ExtensionStatusEnum::Enabled->value,
        'installed_at' => now(),
    ]);
    failAgentDoctorDatabaseReads();

    $report = agentDoctorReport();

    expect(collect($report['packages'])->firstWhere('name', 'vendor/doctor-probe-package')['installed'])->toBeNull()
        ->and(collect($report['diagnostics'])->firstWhere('id', 'packages.records-unreadable')['message'])->toContain('SQLSTATE HY000');
});

it('tells an agent how to get MCP when Agent Bridge is missing', function (): void {
    $mcp = agentDoctorReport()['mcp'];

    expect($mcp['agentBridge'])->toBeFalse()
        ->and($mcp['status'])->toBe('missing')
        ->and($mcp['nextStep'])->toContain('Agent Bridge extension');
});

it('finds Agent Bridge by the capability its manifest declares, not by its package name', function (): void {
    $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/manifest-v3/valid-premium-package.json'), true, flags: JSON_THROW_ON_ERROR);
    $data['name'] = 'vendor/any-name-at-all';
    $data['capabilities'] = [PackageCapability::AgentBridge->value];
    resolve(CapellPackageRegistry::class)->register(CapellManifestData::fromArray($data));

    expect(agentDoctorReport()['mcp'])->toMatchArray(['agentBridge' => true]);
});

it('asks for laravel/mcp, not another Agent Bridge install, when Agent Bridge is already installed into Capell', function (): void {
    expect(BuildAgentDoctorReportAction::mcpStatus(laravelMcp: false, agentBridge: true))
        ->toMatchArray(['agentBridge' => true, 'status' => 'missing-laravel-mcp', 'nextStep' => 'composer require laravel/mcp'])
        ->and(BuildAgentDoctorReportAction::mcpStatus(laravelMcp: true, agentBridge: true)['status'])->toBe('ready');
});

it('prints a readable summary without the JSON flag', function (): void {
    artisanCommand('capell:agent:doctor')
        ->expectsOutputToContain('Makers: ')
        ->expectsOutputToContain('MCP: missing')
        ->expectsOutputToContain('Run with --json for the same report as JSON.')
        ->assertExitCode(0);
});
