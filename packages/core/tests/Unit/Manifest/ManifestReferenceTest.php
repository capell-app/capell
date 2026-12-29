<?php

declare(strict_types=1);

use Capell\Core\Enums\ExtensionSurface;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestValidator;

/**
 * Authors learn which `capell.json` keys exist from the manifest reference and from editor
 * completion driven by the published schema. A key the validator accepts but neither lists
 * leaves authors guessing; a key the schema lists but the validator rejects breaks a manifest
 * that the editor said was fine.
 *
 * @return list<string>
 */
function manifestReferenceDocumentedKeys(): array
{
    $contents = (string) file_get_contents(dirname(__DIR__, 5) . '/docs/packages/manifest-reference.md');

    preg_match_all('/^\|\s*`([^`]+)`\s*\|/m', $contents, $matches);

    return array_values(array_unique($matches[1]));
}

/** @return array<string, mixed> */
function manifestReferenceSchema(): array
{
    return json_decode(
        (string) file_get_contents(dirname(__DIR__, 3) . '/resources/schema/capell-manifest-v3.schema.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
}

it('documents every top-level key the manifest validator accepts', function (): void {
    $undocumented = array_values(array_diff(ManifestValidator::VALID_ROOT_FIELDS, manifestReferenceDocumentedKeys()));

    expect($undocumented)->toBe([]);
});

it('documents no top-level key the manifest validator rejects', function (): void {
    $unknown = array_values(array_diff(manifestReferenceDocumentedKeys(), ManifestValidator::VALID_ROOT_FIELDS));

    expect($unknown)->toBe([]);
});

it('publishes exactly the top-level keys the manifest validator accepts in the JSON schema', function (): void {
    $schema = manifestReferenceSchema();

    expect(array_keys($schema['properties']))
        ->toEqualCanonicalizing(ManifestValidator::VALID_ROOT_FIELDS);
});

it('gives every published top-level key an effect on the hydrated manifest', function (): void {
    $base = [
        ...capellManifestV3Array('vendor/reference'),
        'agent_tools' => 'none',
    ];
    $samples = [
        'name' => 'vendor/another',
        'slug' => 'another',
        'displayName' => 'Another',
        'kind' => 'theme',
        'capellApiVersion' => '^2.0',
        'version' => '2.0.0',
        'description' => 'Another description.',
        'documentationUrl' => 'https://example.com/docs',
        'visibility' => 'internal',
        'launchStatus' => 'preview',
        'namespace' => 'Vendor\\Another',
        'product' => ['group' => 'Others', 'tier' => 'premium', 'bundle' => 'others'],
        'surfaces' => ['frontend'],
        'dependencies' => ['requires' => ['vendor/needed']],
        'providers' => ['runtime' => ['Vendor\\Another\\Provider']],
        'contributes' => [['type' => 'route', 'class' => 'Vendor\\Another\\Routes']],
        'database' => ['migrations' => true],
        'commands' => ['install' => 'vendor:install'],
        'actions' => ['install' => 'Vendor\\Another\\InstallAction'],
        'contributionTraceability' => ['deferredContributions' => ['vendor.later']],
        'settings' => ['Vendor\\Another\\Settings'],
        'permissions' => ['another.view'],
        'capabilities' => ['another-capability'],
        'capabilityContracts' => ['provides' => ['form-catalogue' => 1]],
        'privacy' => ['purposes' => ['newsletter' => 'marketing']],
        'security' => ['riskTier' => 'low'],
        'performance' => capellManifestV3Array('vendor/reference', overrides: ['performance' => ['adminQueryBudget' => 5]])['performance'],
        'healthChecks' => [['key' => 'another.check', 'label' => 'Another check']],
        'commercial' => ['proposedLicense' => 'premium'],
        'marketplace' => ['summary' => 'Another summary.'],
        'scopes' => ['site'],
        'extends' => 'vendor/parent',
        'themeKey' => 'another',
        'runtime' => 'livewire',
        'defaultSelected' => true,
        'roles' => ['default-theme'],
        'rolePriority' => 10,
        'install' => ['tips' => [['variant' => 'another', 'priority' => 1]]],
        'demo' => true,
        'order' => 5,
        'installPath' => '/srv/another',
        'agent_tools' => [['name' => 'another.lookup']],
        'agent_tools_reason' => 'Nothing to offer.',
        'uninstall' => ['dataBehaviour' => 'keep'],
    ];

    // $schema is an editor pointer hydration ignores, and only one manifest-version is accepted.
    expect([...array_keys($samples), '$schema', 'manifest-version'])
        ->toEqualCanonicalizing(array_keys(manifestReferenceSchema()['properties']))
        ->and(fn (): CapellManifestData => CapellManifestData::fromArray([...$base, 'manifest-version' => 2]))
        ->toThrow(InvalidManifestException::class);

    $hydrated = serialize(CapellManifestData::fromArray($base));
    $ignored = array_filter(
        $samples,
        static fn (mixed $sample, string $key): bool => serialize(CapellManifestData::fromArray([...$base, $key => $sample])) === $hydrated,
        ARRAY_FILTER_USE_BOTH,
    );

    expect(array_keys($ignored))->toBe([]);
});

it('publishes every surface the manifest validator accepts in the JSON schema', function (): void {
    expect(data_get(manifestReferenceSchema(), 'properties.surfaces.items.enum'))->toEqualCanonicalizing(ExtensionSurface::values());
});
