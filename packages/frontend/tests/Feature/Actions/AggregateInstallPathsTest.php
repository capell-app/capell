<?php

declare(strict_types=1);

use Capell\Core\Data\VendorAssetData;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Actions\IntegrateViteInputsAction;
use Capell\Frontend\Support\Tailwind\TailwindAssetsGenerator;
use Illuminate\Support\Facades\File;
use Symfony\Component\Filesystem\Path;

/*
 * A host installed from the capell-app/capell aggregate keeps Frontend at
 * vendor/capell-app/capell/packages/frontend; there is no vendor/capell-app/frontend.
 * Paths Frontend writes into the application must point at the files that exist.
 */

beforeEach(function (): void {
    $this->originalBasePath = base_path();
    $this->aggregateRoot = storage_path('framework/testing/aggregate-app-' . bin2hex(random_bytes(6)));
    $this->frontendRoot = $this->aggregateRoot . '/vendor/capell-app/capell/packages/frontend';
    File::ensureDirectoryExists($this->frontendRoot . '/resources/js');
    File::ensureDirectoryExists($this->frontendRoot . '/resources/css');
    File::put($this->frontendRoot . '/resources/js/capell-vite-inputs.js', 'export function capellViteInputs() { return []; }');
    File::put($this->frontendRoot . '/resources/css/capell-frontend.css', '');
    File::ensureDirectoryExists($this->aggregateRoot . '/resources/css/capell');

    app()->setBasePath($this->aggregateRoot);
    CapellCore::getPackage('capell-app/frontend')->path = $this->frontendRoot;
});

afterEach(function (): void {
    app()->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->aggregateRoot);
});

function aggregateViteConfig(string $import = ''): string
{
    $config = <<<'JS'
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
            ],
        }),
    ],
});
JS;

    return $import === '' ? $config : $import . PHP_EOL . str_replace("input: [\n", "input: [\n                ...capellViteInputs(),\n", $config);
}

it('imports the Vite input helper from where Frontend is installed in an aggregate host', function (): void {
    File::put(base_path('vite.config.js'), aggregateViteConfig());

    IntegrateViteInputsAction::run();
    $config = File::get(base_path('vite.config.js'));

    expect($config)->toContain("import { capellViteInputs } from './vendor/capell-app/capell/packages/frontend/resources/js/capell-vite-inputs.js';")
        ->and($config)->not->toContain('./vendor/capell-app/frontend/')
        ->and(substr_count($config, '...capellViteInputs()'))->toBe(1);
});

it('repairs a Vite import written for the split layout that does not exist in an aggregate host', function (): void {
    File::put(base_path('vite.config.js'), aggregateViteConfig("import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';"));

    IntegrateViteInputsAction::run();
    $config = File::get(base_path('vite.config.js'));

    expect($config)->toContain("from './vendor/capell-app/capell/packages/frontend/resources/js/capell-vite-inputs.js';")
        ->and($config)->not->toContain('./vendor/capell-app/frontend/')
        ->and(substr_count($config, 'capell-vite-inputs.js'))->toBe(1);
});

it('imports Frontend stylesheets into the generated Tailwind entry from the aggregate', function (): void {
    CapellCore::registerVendorAsset(VendorAssetData::tailwindImport('resources/css/capell-frontend.css', 'capell-app/frontend'));

    $imports = resolve(TailwindAssetsGenerator::class)->collect()->imports()->all();
    $frontendImports = array_values(array_filter($imports, static fn (string $import): bool => str_ends_with($import, '/resources/css/capell-frontend.css')));

    expect($frontendImports)->not->toBeEmpty();
    foreach ($frontendImports as $import) {
        expect($import)->toContain('vendor/capell-app/capell/packages/frontend/')
            ->not->toContain('vendor/capell-app/frontend/')
            ->and(is_file(Path::join(base_path('resources/css/capell'), $import)))->toBeTrue();
    }
});
