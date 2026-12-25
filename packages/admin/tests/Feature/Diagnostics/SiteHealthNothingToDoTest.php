<?php

declare(strict_types=1);

use Capell\Admin\Actions\Diagnostics\BuildOptimizerReadinessDiagnosticsAction;
use Capell\Admin\Actions\Diagnostics\BuildProductionEnvironmentDiagnosticsAction;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Support\Diagnostics\ServerSettingsSiteHealthReportExtender;
use Capell\Core\Contracts\Health\ServerSettingsReader;
use Capell\Core\Data\Diagnostics\ServerSettingsData;
use Capell\Core\Enums\PackageCapability;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

uses(CreatesAdminUser::class)->group('diagnostics');

afterEach(function (): void {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

/** @param  array<string, string>  $headers */
function openedAt(string $url, array $headers = []): void
{
    $request = Request::create($url);
    $request->headers->add($headers);

    app()->instance('request', $request);
}

function environmentRow(string $label): DiagnosticCheckData
{
    return collect(BuildProductionEnvironmentDiagnosticsAction::run())->firstOrFail(fn (DiagnosticCheckData $check): bool => $check->label === $label);
}

/** @param  array<string, mixed>  $measured */
function serverSettingRow(string $setting, array $measured): ?DiagnosticCheckData
{
    $mib = 1024 ** 2;
    $data = new ServerSettingsData(...[
        'cores' => 8, 'memoryTotalBytes' => 8 * 1024 * $mib, 'swapPeakUsedPercent' => 0.0, 'production' => true,
        'opcacheEnabled' => true, 'validateTimestamps' => false, 'opcacheMemoryBytes' => 256 * $mib, 'opcacheMemoryUsedBytes' => 100 * $mib,
        'internedBufferBytes' => 16 * $mib, 'internedUsedBytes' => 2 * $mib, 'maxAcceleratedFiles' => 16229, 'cachedScripts' => 4000,
        'fpmMaxChildren' => 12, 'fpmWorkerRssBytes' => 135 * $mib, 'queueWorkers' => 1, 'queueWorkerRssBytes' => 135 * $mib,
        'queuePeakDepth' => 10, 'queueHistoryHours' => 168,
        ...$measured,
    ]);
    $reader = new readonly class($data) implements ServerSettingsReader
    {
        public function __construct(private ServerSettingsData $data) {}

        public function read(): ServerSettingsData
        {
            return $this->data;
        }
    };

    return collect(new ServerSettingsSiteHealthReportExtender($reader)->sections()[0]->checks)
        ->first(fn (DiagnosticCheckData $check): bool => $check->label === $setting);
}

it('lists only what needs somebody, and keeps every note in the closed part', function (): void {
    Permission::findOrCreate('View:SiteHealthPage', 'web');
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SiteHealthPage');
    Site::factory()->createOne();
    app()->bind('tests.quiet-extender', fn (): SiteHealthReportExtender => new class implements SiteHealthReportExtender
    {
        /** @return list<DiagnosticSectionData> */
        public function sections(): array
        {
            return [new DiagnosticSectionData('Every status', array_map(
                static fn (string $status): DiagnosticCheckData => new DiagnosticCheckData($status, 'Row ' . $status, 'Detail'),
                ['red', 'BYPASS', 'amber', 'MISS', 'a status nobody has heard of', 'green', 'HIT', 'not_configured', 'not_measured', 'note'],
            ))];
        }
    });
    app()->tag('tests.quiet-extender', SiteHealthReportExtender::TAG);

    $page = Livewire::test(SiteHealthPage::class)
        ->assertSuccessful()
        ->assertSeeInOrder(['Row red', 'Row amber', 'data-site-health-quiet', 'Row green', 'Row not_configured'], false)
        ->instance();
    $listed = collect($page->findings())->map(fn (ReportFindingData $finding): string => $finding->title);
    $quiet = collect($page->quietSections())->flatMap(fn (DiagnosticSectionData $section): array => $section->checks)->pluck('label');

    expect($listed->filter(fn (string $title): bool => str_starts_with($title, 'Row '))->values()->all())
        ->toBe(['Row red', 'Row BYPASS', 'Row amber', 'Row MISS', 'Row a status nobody has heard of'])
        ->and($quiet->filter(fn (string $label): bool => str_starts_with($label, 'Row '))->values()->all())
        ->toBe(['Row green', 'Row HIT', 'Row not_configured', 'Row not_measured', 'Row note'])
        ->and($page->quietCount())->toBe($quiet->count())
        ->and($page->summary()[0]->value + $page->summary()[1]->value)->toBe($listed->count());
});

it('notes optimiser tools nobody uses, and asks for them once something does', function (string $label): void {
    $process = Mockery::mock(Process::class);
    $process->shouldReceive('run');
    $process->shouldReceive('isSuccessful')->andReturnFalse();
    $process->shouldReceive('getOutput')->andReturn('');
    $process->shouldReceive('getErrorOutput')->andReturn('missing');
    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldReceive('make')->andReturn($process);
    app()->instance(ProcessFactoryInterface::class, $factory);
    config(['capell-frontend-optimizer' => []]);
    app()->useStoragePath(sys_get_temp_dir() . '/site-health-no-optimiser');
    app()->usePublicPath(sys_get_temp_dir() . '/site-health-no-optimiser-public');

    $row = fn (): DiagnosticCheckData => collect(BuildOptimizerReadinessDiagnosticsAction::run())->firstWhere('label', $label);

    expect($row()->isNote())->toBeTrue();

    resolve(CapellPackageRegistry::class)->register(CapellManifestData::fromArray(capellManifestV3Array(name: 'test/optimizer', overrides: ['capabilities' => [PackageCapability::FrontendOptimizer->value]])));

    expect($row()->needsAttention())->toBeTrue();
})->with([
    'Node' => fn (): string => (string) __('capell-admin::diagnostics.node_runtime'),
    'Playwright' => fn (): string => (string) __('capell-admin::diagnostics.playwright_runtime'),
    'profile' => fn (): string => (string) __('capell-admin::diagnostics.latest_optimizer_profile'),
]);

it('notes a server value it could not read, and lists the same value once it is read and wrong', function (string $setting, array $unread, array $wrong): void {
    expect(serverSettingRow($setting, $unread)?->isNote())->toBeTrue()
        ->and(serverSettingRow($setting, $wrong)?->needsAttention())->toBeTrue();
})->with([
    'PHP-FPM workers' => ['pm.max_children', ['fpmMaxChildren' => null], ['fpmMaxChildren' => 60]],
    'swap' => ['swap', ['swapPeakUsedPercent' => null], ['swapPeakUsedPercent' => 90.0]],
]);

it('still lists an opcache that is running out of room', function (string $setting, array $full): void {
    expect(serverSettingRow('opcache', ['opcacheEnabled' => false, 'production' => false])?->isNote())->toBeTrue()
        ->and(serverSettingRow('opcache', ['opcacheEnabled' => false])?->needsAttention())->toBeTrue()
        ->and(serverSettingRow('opcache', ['opcacheEnabled' => false])?->remediation)->toContain('opcache.enable=1')
        ->and(serverSettingRow($setting, $full)?->needsAttention())->toBeTrue();
})->with([
    ['opcache.memory_consumption', ['opcacheMemoryUsedBytes' => 250 * 1024 ** 2]],
    ['opcache.max_accelerated_files', ['cachedScripts' => 16000]],
]);

it('notes a tip that only makes the server a little quicker', function (string $setting, array $measured): void {
    $row = serverSettingRow($setting, $measured);

    expect($row?->isNote())->toBeTrue()
        ->and($row?->remediation)->not->toBeEmpty();
})->with([
    ['opcache.validate_timestamps', ['validateTimestamps' => true]],
    ['opcache.interned_strings_buffer', ['internedUsedBytes' => 16 * 1024 ** 2]],
    ['queue:work processes', ['queueWorkers' => 3, 'queuePeakDepth' => 0]],
]);

it('asks for trusted proxies only when a proxy it does not trust passed the page on', function (): void {
    config(['trustedproxy.proxies' => null, 'app.trusted_proxies' => null]);
    openedAt('https://bakery.example/admin/site-health');
    expect(environmentRow('Trusted proxies')->isNote())->toBeTrue();

    foreach (['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https', 'Forwarded' => 'for=203.0.113.7', 'CF-Connecting-IP' => '203.0.113.7'] as $header => $value) {
        openedAt('https://bakery.example/admin/site-health', [$header => $value]);
        expect(environmentRow('Trusted proxies')->needsAttention())->toBeTrue();
    }

    // Set in bootstrap/app.php, which no config value shows.
    Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
    expect(environmentRow('Trusted proxies')->passes())->toBeTrue();
});

it('leaves a copy on somebody’s own computer alone', function (string $url): void {
    config(['app.env' => 'local', 'app.url' => $url, 'queue.default' => 'sync']);
    openedAt($url . '/admin/site-health');

    expect(environmentRow('Application environment')->isNote())->toBeTrue()
        ->and(environmentRow('Queue connection')->isNote())->toBeTrue()
        ->and(environmentRow('Trusted proxies')->isNote())->toBeTrue();

    if (str_contains($url, 'localhost')) {
        expect(environmentRow('App URL')->isNote())->toBeTrue();
    }
})->with(['http://localhost:8000', 'http://bakery.localhost', 'http://bakery.test']);

it('lists local settings that were left on a site people can reach', function (string $env, string $appUrl, string $openedAt, array $headers, array $listed): void {
    config(['app.env' => $env, 'app.url' => $appUrl, 'queue.default' => 'sync']);
    openedAt($openedAt, $headers);

    foreach ($listed as $label) {
        expect(environmentRow($label)->needsAttention())->toBeTrue();
    }
})->with([
    'opened at a public address' => ['local', 'http://localhost', 'https://bakery.example/admin', [], ['App URL', 'Application environment', 'Queue connection']],
    'set to a public address' => ['local', 'https://bakery.example', 'http://localhost/admin', [], ['Application environment', 'Queue connection']],
    'passed on by a proxy' => ['local', 'http://localhost', 'http://localhost/admin', ['X-Forwarded-For' => '203.0.113.7'], ['App URL', 'Application environment', 'Trusted proxies']],
    'production still on localhost' => ['production', 'http://localhost', 'http://localhost/admin', [], ['App URL', 'Queue connection']],
]);

it('never quietens debug mode, not even on a local copy', function (): void {
    config(['app.env' => 'local', 'app.url' => 'http://localhost', 'app.debug' => true]);
    openedAt('http://localhost/admin/site-health');

    expect(environmentRow('Debug mode')->fails())->toBeTrue();
});
