<?php

declare(strict_types=1);

use Capell\Frontend\Actions\IntegrateViteInputsAction;
use Capell\Frontend\Actions\PrepareFrontendInstallationAction;
use Capell\Tests\Support\JavascriptFixture;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->viteConfigPath = base_path('vite.config.js');
    $this->originalViteConfig = File::exists($this->viteConfigPath) ? File::get($this->viteConfigPath) : null;
});

afterEach(function (): void {
    $this->originalViteConfig === null
        ? File::delete($this->viteConfigPath)
        : File::put($this->viteConfigPath, $this->originalViteConfig);
});

it('adds the Capell build files once when a comment holds the import, the call or both', function (string $top, string $inputs, string $lineEnd): void {
    $config = <<<JS
{$top}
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
JS;
    File::put($this->viteConfigPath, str_replace("\n", $lineEnd, $config));
    $prepare = resolve(PrepareFrontendInstallationAction::class);

    expect($prepare->viteInputHelperIsIntegrated())->toBeFalse();

    IntegrateViteInputsAction::run();
    IntegrateViteInputsAction::run();

    expect($prepare->viteInputHelperIsIntegrated())->toBeTrue()
        ->and(JavascriptFixture::viteInputs($this->viteConfigPath, ['resources/css/capell/frontend.css']))->toBe([
            'resources/css/capell/frontend.css',
            'resources/css/app.css',
            'resources/js/app.js',
        ]);
})->with([
    'a note about both' => [
        '// To do: capellViteInputs from capell-vite-inputs.js',
        "input: ['resources/css/app.css', 'resources/js/app.js'],",
    ],
    'an earlier list of inputs' => [
        '// To do: capellViteInputs from capell-vite-inputs.js',
        "// input: ['resources/css/old.css'],\n            input: [\n                'resources/css/app.css',\n                'resources/js/app.js',\n            ],",
    ],
    'the call is switched off' => [
        "import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';",
        "input: [\n                // ...capellViteInputs(),\n                'resources/css/app.css',\n                'resources/js/app.js',\n            ],",
    ],
    'the import is switched off' => [
        "// import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';",
        "input: [...capellViteInputs(), 'resources/css/app.css', 'resources/js/app.js'],",
    ],
])->with([
    'Unix line ends' => ["\n"],
    'Windows line ends' => ["\r\n"],
]);

it('leaves a configuration alone that already adds the Capell build files', function (string $config): void {
    File::put($this->viteConfigPath, $config);

    IntegrateViteInputsAction::run();

    expect(File::get($this->viteConfigPath))->toBe($config)
        ->and(resolve(PrepareFrontendInstallationAction::class)->viteInputHelperIsIntegrated())->toBeTrue();
})->with([
    'under another name' => ["import { capellViteInputs as capell } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';\nexport default { input: [...capell(), 'resources/js/app.js'] };\n"],
    'below a pattern that looks like a comment' => ["import { capellViteInputs } from './vendor/capell-app/frontend/resources/js/capell-vite-inputs.js';\nconst trim = (path) => path.replace(/\\/*$/, '');\nexport default { input: [...capellViteInputs(), 'resources/js/app.js'] };\n"],
]);
