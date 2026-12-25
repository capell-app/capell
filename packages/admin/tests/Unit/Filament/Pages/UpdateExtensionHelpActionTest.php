<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\Extensions\Tables\Actions\UpdateExtensionHelpAction;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/*
 * With `--with-dependencies` Composer leaves alone every package the project's own composer.json names, so it changes
 * nothing when the new version needs a newer one of those. `migrate` alone leaves the stored pages as they were before
 * the update; `capell:upgrade` runs the migrations and clears those pages.
 */
it('names a command that brings what the new version needs and shows visitors the result', function (array $record, string $composer): void {
    expect(UpdateExtensionHelpAction::command($record))->toBe($composer . ' && php artisan capell:upgrade --force');
})->with([
    'an extension from Capell' => [['packageName' => 'capell-app/example'], "composer update 'capell-app/*' --with-all-dependencies"],
    'an extension of another maker' => [['packageName' => 'acme/reports'], "composer update 'capell-app/*' acme/reports --with-all-dependencies"],
    'a record without a package' => [[], "composer update 'capell-app/*' --with-all-dependencies"],
]);

it('gives Composer a command that updates an extension of another maker which needs a newer Capell', function (): void {
    $project = sys_get_temp_dir() . '/capell-update-command-' . bin2hex(random_bytes(8));
    $package = static fn (string $name, string $version, array $require = []): array => [
        'name' => $name, 'version' => $version, 'type' => 'metapackage', 'require' => (object) $require,
    ];
    $old = [
        $package('capell-app/core', '1.0.0'),
        $package('capell-app/admin', '1.0.0', ['capell-app/core' => '1.0.0']),
        $package('acme/reports', '1.0.0', ['capell-app/core' => '^1.0']),
    ];
    $new = [
        $package('capell-app/core', '1.1.0'),
        $package('capell-app/admin', '1.1.0', ['capell-app/core' => '1.1.0']),
        $package('acme/reports', '1.1.0', ['capell-app/core' => '^1.1']),
    ];
    $offer = static function (array $packages) use ($project): void {
        File::put($project . '/composer.json', json_encode([
            'repositories' => [['packagist.org' => false], ['type' => 'package', 'package' => $packages]],
            'require' => ['capell-app/core' => '^1.0', 'capell-app/admin' => '^1.0', 'acme/reports' => '^1.0'],
        ], JSON_THROW_ON_ERROR));
    };
    $run = static function (string $command) use ($project): void {
        $process = Process::fromShellCommandline($command, $project, ['COMPOSER_NO_INTERACTION' => '1', 'COMPOSER_HOME' => $project . '/home', 'COMPOSER_ALLOW_SUPERUSER' => '1']);
        // Hang ceiling only: a busy host must slow this down, never fail it.
        $process->setTimeout(300);
        $process->mustRun();
    };
    $installed = static fn (): array => array_column(json_decode(File::get($project . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR)['packages'], 'version', 'name');

    try {
        File::ensureDirectoryExists($project);
        $offer($old);
        $run('composer update');
        $offer([...$old, ...$new]);

        $run('composer update acme/reports --with-all-dependencies');
        expect($installed()['acme/reports'])->toBe('1.0.0');

        $run(explode(' && ', UpdateExtensionHelpAction::command(['packageName' => 'acme/reports']))[0]);
        expect($installed())->toEqualCanonicalizing(['capell-app/core' => '1.1.0', 'capell-app/admin' => '1.1.0', 'acme/reports' => '1.1.0']);
    } finally {
        File::deleteDirectory($project);
    }
});
