<?php

declare(strict_types=1);

/**
 * Prepares the application in the given folder for an install with Admin, in a process of its own, and then
 * loads its User model as every later command does. With "missing" the admin package is not downloaded yet.
 */

use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Core\Support\Patching\Patch;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;

[, $autoload, $site, $admin] = $argv;

$loader = require $autoload;
if ($admin === 'missing') {
    $loader->unregister();
    spl_autoload_register(static fn (string $class): ?bool => str_starts_with($class, 'Capell\\Admin\\') ? null : $loader->loadClass($class));
}

$app = new Application($site);
$app->instance('config', new Repository(['capell' => ['install' => ['mode' => 'standalone']]]));
$app->instance('translator', new Translator(new ArrayLoader, 'en'));
Facade::setFacadeApplication($app);
CapellCore::swap(new class
{
    /** @return Collection<string, mixed> */
    public function getPackages(): Collection
    {
        return collect();
    }
});

$registry = new InstallPatchRegistry;
$registry->register(static fn (InstallPatchContext $context): Patch => new UserModelPatch);
$app->instance(InstallPatchRegistry::class, $registry);

PrepareInstallApplicationAction::run(
    inputData: new InstallInputData(
        siteUrl: 'https://prepare.example.test',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        extraPackages: ['capell-app/admin'],
    ),
    hasFilamentAdminPanelProvider: false,
    interactive: false,
    useFreshDemoDefaults: false,
    reporter: new NullProgressReporter,
    confirmPatch: static fn (): ?bool => null,
    recordManualInstallChange: static function (string $message): void {
        fwrite(STDERR, $message);
    },
);

require $site . '/app/Models/User.php';

echo in_array(UserModelPatch::IMPERSONATION_TRAIT, (array) class_uses('App\\Models\\User'), true) ? 'ready for admin' : 'unchanged';
