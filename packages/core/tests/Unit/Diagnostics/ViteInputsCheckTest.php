<?php

declare(strict_types=1);

use Capell\Core\Support\Diagnostics\Checks\ViteInputsCheck;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->originalBasePath = $this->app->basePath();
    $this->site = sys_get_temp_dir() . '/capell-vite-inputs-check-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->site . '/bootstrap/cache');
    File::put($this->site . '/bootstrap/cache/capell-vite-inputs.json', '{"inputs":["resources/css/capell/theme.css"]}');
    $this->app->setBasePath($this->site);
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->site);
});

it('only calls the Capell styles part of the build when the Vite configuration really adds them', function (string $config, bool $passes): void {
    File::put(base_path('vite.config.js'), $config);

    expect((new ViteInputsCheck)->check()->passed)->toBe($passes);
})->with([
    'added' => ["export default { input: [...capellViteInputs(), 'resources/css/app.css'] };", true],
    'imported, with the line that adds them switched off' => ["import { capellViteInputs } from './capell-vite-inputs.js';\nexport default { input: [/* ...capellViteInputs(), */ 'resources/css/app.css'] };", false],
    'added below a pattern that looks like a comment' => ["const trim = (path) => path.replace(/\\/*\$/, '');\nexport default { input: [...capellViteInputs(), 'resources/css/app.css'] };", true],
    'only in a comment' => ["// input: [...capellViteInputs()]\nexport default { input: ['resources/css/app.css'] };", false],
]);

it('says in German how to add the files to the Vite configuration', function (): void {
    File::put(base_path('vite.config.js'), "export default { input: ['resources/css/app.css'] };");
    app()->setLocale('de');

    expect((new ViteInputsCheck)->check()->remediation)
        ->toStartWith('Importieren Sie capellViteInputs aus')
        ->toContain('...capellViteInputs()')
        ->toContain('capell-vite-inputs.js');
});
