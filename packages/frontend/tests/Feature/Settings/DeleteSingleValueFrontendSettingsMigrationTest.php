<?php

declare(strict_types=1);

use Capell\Frontend\Http\Middleware\ServeStaticMaintenancePage;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    File::delete(resolve(MaintenanceManifestStore::class)->path());
    config()->set('capell.lockdown.file', storage_path('framework/testing/frontend-lockdown.json'));
    File::delete(config('capell.lockdown.file'));
});

afterEach(function (): void {
    File::delete(resolve(MaintenanceManifestStore::class)->path());
});

function storeRetiredFrontendSetting(string $name, bool $value): void
{
    DB::table('settings')->updateOrInsert(
        ['group' => 'frontend', 'name' => $name],
        ['locked' => false, 'payload' => json_encode($value)],
    );
}

function writeMaintenanceSwitchesOn(): void
{
    resolve(MaintenanceManifestStore::class)->write([
        'version' => 2,
        'global_active' => true,
        'sites' => [
            '10' => [
                'active' => true,
                'domains' => [[
                    'scheme' => 'https',
                    'port' => null,
                    'domain' => 'example.test',
                    'path' => '/',
                    'site_id' => 10,
                    'file' => 'maintenance/https.example.test/index.html',
                ]],
            ],
        ],
    ]);
}

function runDeleteSingleValueFrontendSettingsMigration(): void
{
    (require dirname(__DIR__, 3) . '/database/settings/2026_12_10_000001_delete_single_value_frontend_settings.php')->up();
}

it('keeps a site online when its maintenance switches had no effect because custom maintenance pages were off', function (): void {
    storeRetiredFrontendSetting('custom_maintenance_page_enabled', false);
    writeMaintenanceSwitchesOn();

    runDeleteSingleValueFrontendSettingsMigration();

    $manifest = resolve(MaintenanceManifestStore::class)->read();
    $response = resolve(ServeStaticMaintenancePage::class)->handle(
        Request::create('https://example.test/products'),
        fn (): Response => response('fresh html'),
    );

    expect($manifest['global_active'])->toBeFalse()
        ->and($manifest['sites']['10']['active'])->toBeFalse()
        ->and($manifest['sites']['10']['domains'])->toHaveCount(1)
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('fresh html')
        ->and(DB::table('settings')->where(['group' => 'frontend', 'name' => 'custom_maintenance_page_enabled'])->exists())->toBeFalse();
});

it('keeps maintenance switches on when custom maintenance pages were already on', function (): void {
    storeRetiredFrontendSetting('custom_maintenance_page_enabled', true);
    writeMaintenanceSwitchesOn();

    runDeleteSingleValueFrontendSettingsMigration();

    $manifest = resolve(MaintenanceManifestStore::class)->read();

    expect($manifest['global_active'])->toBeTrue()
        ->and($manifest['sites']['10']['active'])->toBeTrue();
});
