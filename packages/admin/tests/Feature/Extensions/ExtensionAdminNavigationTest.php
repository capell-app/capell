<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\BuildExtensionOperationsSummaryAction;
use Capell\Admin\Actions\Extensions\ResolveExtensionAssetPathAction;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class)->group('extension');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('keeps the sidebar free of extension counts and does not resolve screenshot assets to draw it', function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/navigation-screenshot',
        surfaces: ['admin'],
        overrides: ['marketplace' => ['screenshots' => [['path' => 'images/screenshot.jpg', 'alt' => 'Screenshot']]]],
    ));
    resolve(CapellPackageRegistry::class)->register($manifest);
    $assets = bindFakeAction(ResolveExtensionAssetPathAction::class);

    test()->get('/admin')->assertOk();

    expect($assets->called)->toBeFalse()
        ->and(ExtensionsPage::getNavigationBadge())->toBeNull();

    BuildExtensionOperationsSummaryAction::run();
    expect($assets->called)->toBeTrue();
});
