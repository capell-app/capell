<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestSchemaValidator;

it('accepts every real Core and Packages manifest', function (?string $path): void {
    if ($path === null) {
        $this->markTestSkipped('Packages checkout absent; set CAPELL_PACKAGES_REPO_PATH or clone ~/Sites/packages/capell/capell-packages-4. Committed compatibility fixtures still run.');
    }

    $json = file_get_contents($path);
    expect($json)->toBeString();
    (new ManifestSchemaValidator)->validateJson($json);
})->with(function (): iterable {
    $root = dirname(__DIR__, 2);
    foreach (glob($root . '/packages/*/capell.json') ?: [] as $path) {
        yield 'Core/' . basename(dirname($path)) => [$path];
    }

    $packages = getenv('CAPELL_PACKAGES_REPO_PATH') ?: getenv('HOME') . '/Sites/packages/capell/capell-packages-4';
    if (! is_dir($packages)) {
        yield 'Packages checkout unavailable' => [null];

        return;
    }

    foreach (glob($packages . '/packages/*/capell.json') ?: [] as $path) {
        yield 'Packages/' . basename(dirname($path)) => [$path];
    }
});

it('accepts shipped manifest compatibility fixtures as JSON and PHP arrays', function (string $path): void {
    $json = file_get_contents($path);
    expect($json)->toBeString();
    $validator = new ManifestSchemaValidator;
    $validator->validateJson($json);
    $validator->validate(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
})->with(function (): iterable {
    foreach (glob(dirname(__DIR__, 2) . '/packages/core/tests/fixtures/manifests/schema/compatibility/*.json') ?: [] as $path) {
        yield basename($path, '.json') => [$path];
    }
});

it('reports every independent schema error including nested list entries', function (): void {
    $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/packages/core/capell.json'), flags: JSON_THROW_ON_ERROR);
    $data->order = 'first';
    $data->defaultSelected = 'yes';
    $data->performance->cssSizeBudgetBytes = -1;
    $data->performance->cacheTags = [123, false];

    try {
        (new ManifestSchemaValidator)->validateJson(json_encode($data, JSON_THROW_ON_ERROR));
        $this->fail('Expected all invalid fields to be reported.');
    } catch (InvalidManifestException $invalidManifestException) {
        foreach (['order', 'defaultSelected', 'performance.cssSizeBudgetBytes', 'performance.cacheTags.0', 'performance.cacheTags.1'] as $path) {
            expect($invalidManifestException->getMessage())->toContain($path);
        }
    }
});
