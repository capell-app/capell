<?php

declare(strict_types=1);

use Capell\Tests\Support\JavascriptFixture;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
});

afterEach(function (): void {
    $this->workspace->restore();
});

it('publishes its settings migrations and none of the schema migrations of Capell', function (): void {
    File::put(base_path('vite.config.js'), "export default { input: ['resources/js/app.js'] };\n");

    artisanCommand('capell:frontend-install')
        ->assertExitCode(0);

    $published = static fn (string $folder): array => array_map(basename(...), File::glob(database_path($folder . '/*.php')));

    expect($published('settings'))->toContain('2026_05_10_190835_01_create_frontend_settings.php')
        ->and(array_filter($published('migrations'), static fn (string $file): bool => ! str_ends_with($file, '_create_settings_table.php')))->toBe([]);
});

it('leaves the front end of an application alone when Capell goes into its own panel', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $viteConfig = "export default { input: ['resources/js/app.js'] };\n";
    File::put(base_path('vite.config.js'), $viteConfig);
    File::delete(resource_path('css/capell/frontend.css'));
    File::deleteDirectory(public_path('vendor/capell-frontend'));

    artisanCommand('capell:frontend-install')->assertExitCode(0);

    expect(File::get(base_path('vite.config.js')))->toBe($viteConfig)
        ->and(File::exists(resource_path('css/capell/frontend.css')))->toBeFalse()
        ->and(File::exists(public_path('vendor/capell-frontend/manifest.json')))->toBeTrue();
});

it('generates frontend tailwind assets during the non-interactive install lifecycle', function (): void {
    $assetPath = base_path('resources/css/capell-install-test-' . uniqid() . '/frontend.css');
    $manifestPath = base_path('bootstrap/cache/capell-vite-inputs.json');
    $viteConfigPath = base_path('vite.config.js');
    $originalViteConfig = File::exists($viteConfigPath) ? File::get($viteConfigPath) : null;
    File::delete($manifestPath);
    File::put($viteConfigPath, <<<'JS'
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        {
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
            ],
        },
    ],
});
JS);

    app()->bind('capell.tailwind.generator', fn (): object => new readonly class($assetPath)
    {
        public function __construct(private string $assetPath) {}

        /** @return list<string> */
        public function generate(?string $outputPath = null): array
        {
            $path = $outputPath ?? $this->assetPath;
            File::ensureDirectoryExists(dirname($path));
            File::put($path, '/* generated during install */');

            return [$path];
        }
    });

    try {
        artisanCommand('capell:frontend-install', ['--no-interaction' => true])
            ->expectsOutputToContain('Generated Tailwind assets at: ' . $assetPath)
            ->assertExitCode(0);

        expect(File::get($assetPath))->toBe('/* generated during install */')
            ->and(json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR))->toBe([
                'inputs' => [
                    str_replace(DIRECTORY_SEPARATOR, '/', str_replace(base_path() . DIRECTORY_SEPARATOR, '', $assetPath)),
                ],
            ])
            ->and(JavascriptFixture::viteInputs($viteConfigPath, [
                str_replace(DIRECTORY_SEPARATOR, '/', str_replace(base_path() . DIRECTORY_SEPARATOR, '', $assetPath)),
            ]))->toEqualCanonicalizing([
                'resources/css/app.css',
                'resources/js/app.js',
                str_replace(DIRECTORY_SEPARATOR, '/', str_replace(base_path() . DIRECTORY_SEPARATOR, '', $assetPath)),
            ]);
    } finally {
        File::deleteDirectory(dirname($assetPath));
        File::delete($manifestPath);

        if ($originalViteConfig === null) {
            File::delete($viteConfigPath);
        } else {
            File::put($viteConfigPath, $originalViteConfig);
        }
    }
});
