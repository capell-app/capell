<?php

declare(strict_types=1);

use Capell\Core\Actions\Extensions\VerifyInstalledExtensionAction;
use Illuminate\Filesystem\Filesystem;

it('reports each expectation the installed package does not meet', function (): void {
    $original = base_path();
    $root = sys_get_temp_dir() . '/capell-verifier-action-' . bin2hex(random_bytes(8));
    mkdir($root . '/vendor/composer', 0777, true);
    mkdir($root . '/vendor/vendor/action-fixture', 0777, true);
    file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'vendor/action-fixture', 'version' => '4.0.0', 'install-path' => '../vendor/action-fixture',
        'dist' => ['shasum' => 'abc'],
    ]]], JSON_THROW_ON_ERROR));
    file_put_contents($root . '/vendor/vendor/action-fixture/capell.json', json_encode(['name' => 'vendor/action-fixture', 'slug' => 'action-fixture'], JSON_THROW_ON_ERROR));
    try {
        app()->setBasePath($root);
        $report = VerifyInstalledExtensionAction::run('vendor/action-fixture', '^5', '4.0.0', 'another-slug', 'def');
        expect($report->passed)->toBeFalse()
            ->and(array_column($report->failures, 'code'))->toContain('version_outside_constraint', 'not_an_upgrade', 'manifest_identity_mismatch', 'checksum_mismatch');
    } finally {
        app()->setBasePath($original);
        new Filesystem()->deleteDirectory($root);
    }
});

it('uses the application vendor directory for verification', function (): void {
    $original = base_path();
    $root = sys_get_temp_dir() . '/capell-verifier-action-' . bin2hex(random_bytes(8));
    mkdir($root . '/vendor/composer', 0777, true);
    file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'vendor/action-fixture', 'version' => '4.0.0', 'install-path' => '../vendor/action-fixture',
    ]]], JSON_THROW_ON_ERROR));
    try {
        app()->setBasePath($root);
        $report = VerifyInstalledExtensionAction::run('vendor/action-fixture', '^4');
        expect($report->installedVersion)->toBe('4.0.0')->and($report->passed)->toBeFalse()
            ->and(array_column($report->failures, 'code'))->toContain('manifest_missing')->not->toContain('not_installed')->not->toContain('version_outside_constraint');
    } finally {
        app()->setBasePath($original);
        new Filesystem()->deleteDirectory($root);
    }
});
