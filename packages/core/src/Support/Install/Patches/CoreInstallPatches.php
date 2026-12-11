<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install\Patches;

use Capell\Core\Support\Install\InstallPatchConfirmation;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\PanelProviderTargetResolver;
use Capell\Core\Support\Patching\Patch;

/** The application patches `capell:install` applies to prepare a Laravel app for Capell. */
final class CoreInstallPatches
{
    public static function register(InstallPatchRegistry $registry): void
    {
        $registry->register(
            static fn (InstallPatchContext $context): Patch => new RuntimeRoleBootstrapPatch,
            key: 'core.runtime-role-bootstrap',
        );

        $registry->register(
            static fn (InstallPatchContext $context): ?Patch => $context->hasPackage('capell-app/admin') && ! (new UserModelPatch)->isReadyForAdmin()
                ? new UserModelPatch
                : null,
            key: 'core.user-model',
        );

        $registry->register(
            static fn (InstallPatchContext $context): ?Patch => $context->hasPackage('capell-app/admin')
                && (resolve(PanelProviderTargetResolver::class)->resolve($context->adminPanel, adoptDefault: true) !== []
                    || ($context->hasFilamentAdminPanelProvider && resolve(PanelProviderTargetResolver::class)->providerPaths() === []))
                ? new AdminPanelThemePatch($context->adminPanel, adoptDefault: true)
                : null,
            new InstallPatchConfirmation(
                label: __('capell-core::install.patches.admin_panel_theme_confirm_label'),
                hint: __('capell-core::install.patches.admin_panel_theme_confirm_hint'),
                skippedMessage: __('capell-core::install.patches.admin_panel_theme_skipped'),
            ),
            key: 'core.admin-panel-theme',
        );

        $registry->register(
            static fn (InstallPatchContext $context): ?Patch => $context->hasPackage('capell-app/admin')
                ? new ViteThemeInputPatch
                : null,
            key: 'core.vite-theme-input',
        );
    }
}
