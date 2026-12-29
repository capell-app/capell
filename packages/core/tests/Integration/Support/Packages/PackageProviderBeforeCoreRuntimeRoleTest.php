<?php

declare(strict_types=1);

use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\Core\Tests\Support\RuntimeLifecycleFixture;
use Illuminate\Support\Env;

it('registers a package provider that is discovered before the Core provider has bound the runtime role', function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: RuntimeLifecycleFixture::$packageName,
        providers: ['runtime' => [RuntimeLifecycleFixture::class]],
    ));
    app()->singletonIf(CapellPackageRegistry::class);
    resolve(CapellPackageRegistry::class)->register($manifest);

    app()->offsetUnset(RuntimeRoleResolver::class);
    app()->offsetUnset(RuntimeRoleSelectionData::class);

    $originalRole = Env::get('CAPELL_RUNTIME_ROLE');
    Env::getRepository()->set('CAPELL_RUNTIME_ROLE', RuntimeRole::Public->value);

    try {
        app()->register(RuntimeLifecycleFixture::class, force: true);
    } finally {
        $originalRole === null
            ? Env::getRepository()->clear('CAPELL_RUNTIME_ROLE')
            : Env::getRepository()->set('CAPELL_RUNTIME_ROLE', (string) $originalRole);
    }

    expect(resolve(RuntimeRoleResolver::class)->role())->toBe(RuntimeRole::Public)
        ->and(resolve(RuntimeRoleSelectionData::class)->role)->toBe(RuntimeRole::Public);
});
