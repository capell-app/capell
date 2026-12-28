<?php

declare(strict_types=1);

use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\Patches\ViteThemeInputPatch;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Tests\Support\JavascriptFixture;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->testDirectory = sys_get_temp_dir() . '/capell-vite-theme-input-patch-test-' . uniqid();

    File::ensureDirectoryExists($this->testDirectory);
    $this->app->setBasePath($this->testDirectory);
});

afterEach(function (): void {
    if (is_dir($this->testDirectory)) {
        File::deleteDirectory($this->testDirectory);
    }
});

it('registers the Filament theme in a standard Laravel Vite input array', function (): void {
    file_put_contents(base_path('vite.config.js'), <<<'JS'
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
});
JS);

    $patch = new ViteThemeInputPatch;

    expect($patch->probe())->toBe(PatchStatus::Applicable);

    $patch->apply();

    expect($patch->probe())->toBe(PatchStatus::AlreadyApplied)
        ->and(JavascriptFixture::viteInputs(base_path('vite.config.js')))->toBe([
            'resources/css/app.css',
            'resources/js/app.js',
            'resources/css/filament/admin/theme.css',
        ]);
});

it('leaves vite.config.js alone when vite.config.filament.js already builds the theme', function (): void {
    // The skeleton builds the admin theme through its own Vite config (capell-skeleton #26);
    // adding it to vite.config.js as well would build it twice.
    $siteConfig = "export default defineConfig({ plugins: [laravel({ input: ['resources/css/app.css', 'resources/js/app.js'] })] });";
    file_put_contents(base_path('vite.config.js'), $siteConfig);
    file_put_contents(base_path('vite.config.filament.js'), <<<'JS'
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/filament/admin/theme.css'],
            buildDirectory: 'build/filament',
            refresh: true,
        }),
    ],
});
JS);

    expect((new ViteThemeInputPatch)->probe())->toBe(PatchStatus::AlreadyApplied)
        ->and(file_get_contents(base_path('vite.config.js')))->toBe($siteConfig);
});

it('still registers the theme when vite.config.filament.js does not build it', function (): void {
    file_put_contents(base_path('vite.config.js'), "export default defineConfig({ plugins: [laravel({ input: ['resources/css/app.css'] })] });");
    file_put_contents(base_path('vite.config.filament.js'), "export default defineConfig({ plugins: [laravel({ input: ['resources/css/filament/other/theme.css'] })] });");

    expect((new ViteThemeInputPatch)->probe())->toBe(PatchStatus::Applicable);
});

it('leaves vite.config.js alone when vite.config.filament.js builds the theme as a single string input', function (): void {
    $siteConfig = "export default defineConfig({ plugins: [laravel({ input: ['resources/css/app.css'] })] });";
    file_put_contents(base_path('vite.config.js'), $siteConfig);
    file_put_contents(base_path('vite.config.filament.js'), "export default defineConfig({ plugins: [laravel({ input: 'resources/css/filament/admin/theme.css', buildDirectory: 'build/filament' })] });");

    expect((new ViteThemeInputPatch)->probe())->toBe(PatchStatus::AlreadyApplied)
        ->and(file_get_contents(base_path('vite.config.js')))->toBe($siteConfig);
});

it('still registers the theme when vite.config.filament.js only mentions it in a comment', function (): void {
    file_put_contents(base_path('vite.config.js'), "import { defineConfig } from 'vite';\nimport laravel from 'laravel-vite-plugin';\nexport default defineConfig({ plugins: [laravel({ input: ['resources/css/app.css'] })] });");
    file_put_contents(base_path('vite.config.filament.js'), <<<'JS'
// TODO restore resources/css/filament/admin/theme.css
export default defineConfig({
    plugins: [laravel({ input: ['resources/css/filament/other/theme.css'] /* resources/css/filament/admin/theme.css */ })],
});
JS);

    $patch = new ViteThemeInputPatch;
    expect($patch->probe())->toBe(PatchStatus::Applicable);

    $patch->apply();

    expect(JavascriptFixture::viteInputs(base_path('vite.config.js')))->toBe([
        'resources/css/app.css',
        'resources/css/filament/admin/theme.css',
    ]);
});

it('preserves an existing Filament theme input', function (): void {
    file_put_contents(
        base_path('vite.config.js'),
        "export default { input: ['resources/css/filament/admin/theme.css'] };",
    );

    expect((new ViteThemeInputPatch)->probe())->toBe(PatchStatus::AlreadyApplied);
});

it('builds the admin theme when vite.config.js names it only in a comment', function (string $inputs): void {
    file_put_contents(base_path('vite.config.js'), <<<JS
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            {$inputs}
            refresh: ['app/**/*.php', 'resources/views/**'],
        }),
    ],
});
JS);

    $patch = new ViteThemeInputPatch;
    expect($patch->probe())->toBe(PatchStatus::Applicable);

    $patch->apply();

    expect(JavascriptFixture::viteInputs(base_path('vite.config.js')))->toBe([
        'resources/css/app.css',
        'resources/js/app.js',
        'resources/css/filament/admin/theme.css',
    ])->and($patch->probe())->toBe(PatchStatus::AlreadyApplied);
})->with([
    'a note above the inputs' => ["// TODO: add resources/css/filament/admin/theme.css\n            input: ['resources/css/app.css', 'resources/js/app.js'],"],
    'an earlier list of inputs' => ["// input: ['resources/css/app.css', 'resources/css/filament/admin/theme.css'],\n            input: ['resources/css/app.css', 'resources/js/app.js'],"],
    'a line that is switched off at the end of the list' => ["input: [\n                'resources/css/app.css',\n                'resources/js/app.js',\n                // 'resources/css/filament/admin/theme.css',\n            ],"],
    'a note behind the last input' => ["input: [\n                'resources/css/app.css',\n                'resources/js/app.js' // then ['resources/css/filament/admin/theme.css']\n            ],"],
    'a block between the inputs' => ["input: ['resources/css/app.css', /* 'resources/css/filament/admin/theme.css', */ 'resources/js/app.js'],"],
]);

it('leaves a vite.config.js alone that builds the theme, also when a comment names it too', function (string $config): void {
    file_put_contents(base_path('vite.config.js'), $config);

    $patch = new ViteThemeInputPatch;

    expect($patch->probe())->toBe(PatchStatus::AlreadyApplied)
        ->and(fn () => $patch->apply())->toThrow(RuntimeException::class)
        ->and(file_get_contents(base_path('vite.config.js')))->toBe($config);
})->with([
    'beside a comment' => ["// resources/css/filament/admin/theme.css is the admin\nexport default { input: ['resources/css/app.css', 'resources/css/filament/admin/theme.css'] };"],
    'behind patterns and an address that look like comments' => ["export default { refresh: ['app/**', 'lang/**/*.php'], base: 'https://example.test', input: ['resources/css/app.css', 'resources/css/filament/admin/theme.css'] };"],
]);

it('leaves a list of inputs alone when a file name in it has brackets', function (): void {
    $config = "export default { input: ['resources/css/app.css', 'resources/js/pages/[id].js'] };";
    file_put_contents(base_path('vite.config.js'), $config);

    $patch = new ViteThemeInputPatch;

    expect($patch->probe())->toBe(PatchStatus::Customised)
        ->and(fn () => $patch->apply())->toThrow(RuntimeException::class)
        ->and(file_get_contents(base_path('vite.config.js')))->toBe($config);
});

it('does not rewrite a customised Vite configuration without a Laravel input array', function (): void {
    file_put_contents(base_path('vite.config.js'), 'export default defineConfig({ plugins: [] });');

    expect((new ViteThemeInputPatch)->probe())->toBe(PatchStatus::Customised);
});

it('is contributed to the Core install patch registry for Admin installs', function (): void {
    $patches = resolve(InstallPatchRegistry::class)->patchesFor(new InstallPatchContext(
        packageNames: ['capell-app/admin'],
        hasFilamentAdminPanelProvider: true,
    ));

    expect(collect($patches)->pluck('patch')->map->id()->all())
        ->toContain('vite-theme-input-patch');
});
