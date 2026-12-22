<?php

declare(strict_types=1);

use Capell\Core\Enums\PackageRole;
use Capell\Core\Tests\Support\NestedTestProcess;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Command\Command;

/*
 * Runs what the generated README tells an author to run. Composer needs network access, and a
 * full extension needs the optional packages, so CAPELL_PACKAGES_ROOT names a checkout of them.
 */

/** Points the generated package at this checkout, in place of the published Capell packages. */
function useCapellCheckouts(string $directory, string $packagesRoot): void
{
    $path = $directory . '/composer.json';
    $composer = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
    $composer['minimum-stability'] = 'dev';

    foreach ([dirname(__DIR__, 3) => ['core', 'admin', 'frontend', 'marketplace'], $packagesRoot => ['layout-builder', 'block-library', 'navigation', 'theme-foundation']] as $root => $names) {
        foreach ($names as $name) {
            $composer['repositories'][] = [
                'type' => 'path',
                'url' => $root . '/packages/' . $name,
                'options' => ['symlink' => false, 'versions' => ['capell-app/' . $name => '1.x-dev']],
            ];
        }
    }

    File::put($path, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

it('installs and passes the tests of a newly scaffolded package', function (string $command, array $arguments, string $folder): void {
    $packagesRoot = getenv('CAPELL_PACKAGES_ROOT');

    if (! is_string($packagesRoot) || ! is_dir($packagesRoot . '/packages/layout-builder')) {
        $this->markTestSkipped('Set CAPELL_PACKAGES_ROOT to a checkout of the optional packages.');
    }

    Http::fake();
    registerRolePackage('capell-app/theme-foundation', PackageRole::DefaultTheme);
    registerRolePackage('capell-app/layout-builder', PackageRole::ScaffoldFullProfile);
    $files = new ScriptFixture;

    try {
        artisanCommand($command, [...$arguments, '--path' => $files->root, '--no-interaction' => true])->assertExitCode(Command::SUCCESS);
        useCapellCheckouts($files->root . '/' . $folder, $packagesRoot);

        foreach ([['composer', 'install', '--no-interaction', '--no-progress'], ['composer', 'test']] as $step) {
            $process = NestedTestProcess::make($step, $files->root . '/' . $folder)->setTimeout(600);
            $process->run();

            expect($process->getExitCode())->toBe(0, implode(' ', $step) . PHP_EOL . $process->getOutput() . $process->getErrorOutput());
        }
    } finally {
        $files->close();
    }
})->with([
    'full extension' => ['capell:make:extension', ['package' => 'acme/notice-board', '--profile' => 'full'], 'notice-board'],
    'theme' => ['capell:make:theme', ['theme' => 'studio-north', '--scaffold-only' => true], 'studio-north-theme'],
]);
