<?php

declare(strict_types=1);

use Capell\Core\ThemeStudio\Assets\ThemeTokenStore;
use Capell\Core\ThemeStudio\Data\BrandProfileData;
use Capell\Core\ThemeStudio\Data\ThemeDefinitionData;
use Capell\Core\ThemeStudio\Data\ThemePresetData;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->presetDirectory = sys_get_temp_dir() . '/capell-json-presets-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->presetDirectory);

    $this->registry = new ThemeRegistry($this->presetDirectory);
    $this->registry->register(new ThemeDefinitionData(
        key: 'default',
        name: 'Foundation',
        description: 'Test theme.',
        package: 'capell-app/theme-foundation',
        previewImage: '',
        tags: [],
        bestFit: [],
        presets: [new ThemePresetData(key: 'default', name: 'Foundation', description: '', previewImage: '')],
    ));
});

afterEach(function (): void {
    File::deleteDirectory($this->presetDirectory);
});

it('offers a JSON file in the presets folder as a selectable Foundation preset and reaches the token css', function (): void {
    File::put($this->presetDirectory . '/studio-north.json', json_encode([
        'name' => 'Studio North',
        'values' => ['primaryColor' => '#123a5c', 'radius' => 'lg'],
    ]));

    $definition = $this->registry->definition('default');

    expect($definition->presetOptions())->toBe(['default' => 'Foundation', 'studio-north' => 'Studio North'])
        ->and($this->registry->definitions()['default']->preset('studio-north'))->not->toBeNull();

    $brand = (new BrandProfileData)->merge($definition->presetOrFail('studio-north')->resolvedValues());
    $css = File::get(new ThemeTokenStore($this->presetDirectory . '/tokens')->put('default', 'studio-north', $brand));

    expect($css)->toContain('#123a5c');

    File::delete($this->presetDirectory . '/studio-north.json');

    expect($this->registry->definition('default')->preset('studio-north'))->toBeNull();
});

it('skips a file with anything but public tokens and plain values', function (string $contents): void {
    File::put($this->presetDirectory . '/bad.json', $contents);

    expect($this->registry->definition('default')->presetOptions())->toBe(['default' => 'Foundation']);
})->with([
    'not JSON' => ['{'],
    'unknown token' => ['{"name":"Bad","values":{"customTokens":"x"}}'],
    'css injection' => ['{"name":"Bad","values":{"primaryColor":"red;} body{display:none"}}'],
    'no name' => ['{"values":{}}'],
]);

it('does not let a JSON file replace a built-in preset', function (): void {
    File::put($this->presetDirectory . '/default.json', '{"name":"Hijack","values":{}}');

    expect($this->registry->definition('default')->presetOptions())->toBe(['default' => 'Foundation']);
});
