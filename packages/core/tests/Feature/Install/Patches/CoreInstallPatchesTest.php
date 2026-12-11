<?php

declare(strict_types=1);

use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\Patches\AdminPanelThemePatch;
use Capell\Core\Support\Install\Patches\RuntimeRoleBootstrapPatch;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Core\Support\Install\Patches\ViteThemeInputPatch;
use Capell\Core\Support\Install\RegisteredInstallPatch;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->originalBasePath = $this->app->basePath();
    // An empty application: no User model customisation and no Filament panel provider files yet.
    $this->temporaryBasePath = sys_get_temp_dir() . '/capell-core-install-patches-test-' . bin2hex(random_bytes(8));
    File::makeDirectory($this->temporaryBasePath, 0755, true);
    $this->app->setBasePath($this->temporaryBasePath);
});

afterEach(function (): void {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->temporaryBasePath);
});

/**
 * The Core install patches the container's registry offers for a selection, keyed by patch class.
 *
 * @return array<class-string, RegisteredInstallPatch>
 */
function coreInstallPatchesFor(InstallPatchContext $context): array
{
    $corePatches = [RuntimeRoleBootstrapPatch::class, UserModelPatch::class, AdminPanelThemePatch::class, ViteThemeInputPatch::class];

    return collect(resolve(InstallPatchRegistry::class)->patchesFor($context))
        ->filter(fn (RegisteredInstallPatch $registered): bool => in_array($registered->patch::class, $corePatches, true))
        ->keyBy(fn (RegisteredInstallPatch $registered): string => $registered->patch::class)
        ->all();
}

it('offers all four Core install patches to an Admin install with a Filament panel', function (): void {
    $patches = coreInstallPatchesFor(new InstallPatchContext(['capell-app/admin'], hasFilamentAdminPanelProvider: true));

    expect(array_keys($patches))->toEqualCanonicalizing([
        RuntimeRoleBootstrapPatch::class,
        UserModelPatch::class,
        AdminPanelThemePatch::class,
        ViteThemeInputPatch::class,
    ])
        ->and($patches[AdminPanelThemePatch::class]->confirmation?->label)->toBe(__('capell-core::install.patches.admin_panel_theme_confirm_label'))
        ->and($patches[AdminPanelThemePatch::class]->confirmation?->skippedMessage)->toBe(__('capell-core::install.patches.admin_panel_theme_skipped'))
        ->and($patches[RuntimeRoleBootstrapPatch::class]->confirmation)->toBeNull()
        ->and($patches[UserModelPatch::class]->confirmation)->toBeNull()
        ->and($patches[ViteThemeInputPatch::class]->confirmation)->toBeNull();
});

it('offers only the runtime role bootstrap patch when Admin is not selected', function (): void {
    $patches = coreInstallPatchesFor(new InstallPatchContext(['capell-app/frontend'], hasFilamentAdminPanelProvider: true));

    expect(array_keys($patches))->toBe([RuntimeRoleBootstrapPatch::class]);
});

it('leaves the admin panel theme out when Admin is selected without a Filament panel', function (): void {
    $patches = coreInstallPatchesFor(new InstallPatchContext(['capell-app/admin'], hasFilamentAdminPanelProvider: false));

    expect(array_keys($patches))->toEqualCanonicalizing([
        RuntimeRoleBootstrapPatch::class,
        UserModelPatch::class,
        ViteThemeInputPatch::class,
    ]);
});
