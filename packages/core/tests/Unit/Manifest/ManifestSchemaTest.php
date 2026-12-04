<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ManifestValidator;
use Opis\JsonSchema\CompliantValidator;

/** @return array<string, mixed> */
function manifestSchemaFixture(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/manifests/schema/' . $name . '.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('loads supported manifest fixture contracts', function (string $fixture): void {
    $data = manifestSchemaFixture($fixture);
    (new ManifestValidator)->validateStructure($data);

    expect(CapellManifestData::fromArray($data)->name)->toBe('vendor/package');
})->with(['valid-minimal', 'valid-contributions']);

it('rejects a fixture containing an unsupported nested product field', function (): void {
    expect(fn () => (new ManifestValidator)->validateStructure(manifestSchemaFixture('invalid-product-key')))
        ->toThrow(InvalidManifestException::class, 'product');
});

it('rejects schema violations that would otherwise be silently coerced or ignored', function (string $path, mixed $value): void {
    $data = manifestSchemaFixture('valid-minimal');
    data_set($data, $path, $value);

    expect(fn () => (new ManifestValidator)->validateStructure($data))->toThrow(InvalidManifestException::class);
})->with([
    'boolean selection' => ['defaultSelected', 'yes'],
    'integer ordering' => ['order', 'first'],
    'unknown performance field' => ['performance.typo', 10],
    'invalid optional budget' => ['performance.cssSizeBudgetBytes', -1],
    'unknown security field' => ['security.publicOutput.typo', true],
    'uninstall declaration' => ['uninstall.dataBehaviour', 'sometimes'],
    'admin label' => ['contributes', [['type' => 'admin-page', 'class' => 'Vendor\\Package\\Settings', 'label' => 123]]],
    'schedule without frequency' => ['contributes', [['type' => 'scheduled-job', 'class' => 'Vendor\\Package\\Job', 'command' => 'example:run']]],
    'frequency without identity' => ['contributes', [['type' => 'scheduled-job', 'class' => 'Vendor\\Package\\Job', 'frequency' => 'daily']]],
]);

it('preserves buyer-facing contribution and uninstall declarations when hydrating manifests', function (): void {
    $data = manifestSchemaFixture('valid-contributions');
    $manifest = CapellManifestData::fromArray($data);

    expect($manifest->toArray()['uninstall'])->toBe(['dataBehaviour' => 'keeps'])
        ->and($manifest->contributes[0]->metadata)->toBe(['command' => 'example:refresh', 'frequency' => 'hourly'])
        ->and($manifest->contributes[2]->metadata['label'])->toBe('Entries');
});

it('accepts empty object maps and preserves an empty traceability list', function (): void {
    $data = manifestSchemaFixture('valid-minimal');
    $data['security'] = ['publicOutput' => []];
    $data['capabilityContracts'] = ['provides' => [], 'consumes' => []];
    $data['contributionTraceability'] = [];
    $data['commands'] = [];
    $data['actions'] = [];

    expect(fn () => (new ManifestValidator)->validateStructure($data))->not->toThrow(InvalidManifestException::class);
});

it('keeps hydrated manifests valid when optional metadata is absent', function (): void {
    $manifest = CapellManifestData::fromArray(manifestSchemaFixture('valid-minimal'));

    expect(fn () => (new ManifestValidator)->validateStructure($manifest->toArray()))->not->toThrow(InvalidManifestException::class);
});

it('validates JSON fixture manifests against the published schema', function (string $fixture, bool $valid): void {
    $directory = dirname(__DIR__, 2) . '/fixtures/manifests/schema/';
    $schema = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/schema/capell-manifest-v3.schema.json');
    $data = json_decode((string) file_get_contents($directory . $fixture . '.json'), flags: JSON_THROW_ON_ERROR);

    expect((new CompliantValidator)->validate($data, $schema)->isValid())->toBe($valid);
})->with([
    ['valid-minimal', true],
    ['valid-contributions', true],
    ['invalid-product-key', false],
]);

it('rejects wrong JSON container types through the manifest loader', function (string $field, mixed $value): void {
    /** @var stdClass $data */
    $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/manifests/schema/valid-minimal.json'), flags: JSON_THROW_ON_ERROR);
    $data->{$field} = $value;

    $directory = sys_get_temp_dir() . '/capell-manifest-schema-' . bin2hex(random_bytes(8));
    mkdir($directory);
    $path = $directory . '/capell.json';
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));

    try {
        expect(fn (): CapellManifestData => new ManifestLoader(new ManifestValidator)->load($path))->toThrow(InvalidManifestException::class);
    } finally {
        unlink($path);
        rmdir($directory);
    }
})->with([
    'object instead of permissions list' => ['permissions', new stdClass],
    'list instead of security object' => ['security', []],
]);

it('loads an empty security object from a JSON fixture', function (): void {
    $manifest = new ManifestLoader(new ManifestValidator)->load(dirname(__DIR__, 2) . '/fixtures/manifests/schema/valid-minimal.json');

    expect($manifest->name)->toBe('vendor/package');
});

it('retains a declaration that uninstall deletes package data', function (): void {
    $data = manifestSchemaFixture('valid-minimal');
    $data['uninstall'] = ['dataBehaviour' => 'deletes'];
    (new ManifestValidator)->validateStructure($data);

    expect(CapellManifestData::fromArray($data)->toArray()['uninstall'])->toBe(['dataBehaviour' => 'deletes']);
});

it('accepts omitted optional commercial proposal values', function (): void {
    $data = manifestSchemaFixture('valid-minimal');
    $data['commercial'] = ['privateDocsRequested' => false];
    (new ManifestValidator)->validateStructure($data);

    expect(CapellManifestData::fromArray($data)->commercial->toArray())->toBe([
        'proposedLicense' => null,
        'requestedCertification' => null,
        'supportPolicy' => null,
        'privateDocsRequested' => false,
    ]);
});
