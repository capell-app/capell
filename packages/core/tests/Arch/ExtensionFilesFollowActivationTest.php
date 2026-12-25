<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('puts the files of an extension in place wherever one is installed or turned on', function (): void {
    // Bug caught: a new way to install an extension that leaves its scripts and styles answering 404.
    $coveredElsewhere = [
        // Each of its callers does it, after the setup: they are looked for below.
        'core/src/Actions/Extensions/InstallAndSetUpExtensionAction.php',
        // capell:install puts the files of all its packages in place once, in InstallStepExecutor.
        'core/src/Actions/Install/InstallPackagesAction.php',
        // A trait none of Capell's own commands uses.
        'core/src/Console/Commands/Concerns/HasPackageInstall.php',
        // capell:upgrade does it once, in PutExtensionFilesInPlaceUpgradeTask.
        'core/src/Actions/Upgrade/ReconcileEnabledPackageRequirementsAction.php',
        // Its only caller, ExtensionsPage, does it after the whole bundle.
        'admin/src/Actions/Extensions/InstallExtensionBundleAction.php',
    ];
    $forgotten = [];
    $seen = [];

    foreach (Finder::create()->files()->name('*.php')->in(glob(dirname(__DIR__, 3) . '/*/src')) as $file) {
        $path = str_replace(dirname(__DIR__, 3) . '/', '', $file->getPathname());
        $source = $file->getContents();

        if (preg_match('/\b(InstallPackage|EnablePackage|InstallAndSetUpExtension)Action::(run|make|dispatch)/', $source) !== 1) {
            continue;
        }

        $seen[] = $path;

        if (! in_array($path, $coveredElsewhere, true) && preg_match('/PutExtensionFilesInPlace(ForOwner)?Action::run|putExtensionFilesInPlace\(/', $source) !== 1) {
            $forgotten[] = $path;
        }
    }

    expect($forgotten)->toBe([])
        ->and(array_diff($coveredElsewhere, $seen))->toBe([])
        ->and($seen)->toContain('core/src/Console/Commands/InstallExtensionCommand.php');
});
