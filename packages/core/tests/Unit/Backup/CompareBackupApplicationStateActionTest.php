<?php

declare(strict_types=1);

use Capell\Core\Actions\Backup\CompareBackupApplicationStateAction;
use Capell\Core\Data\Backup\BackupApplicationStateData;

function backupStateFixture(array $overrides = []): BackupApplicationStateData
{
    return new BackupApplicationStateData(...[
        'composerLockSha256' => str_repeat('a', 64),
        'capellPackages' => ['capell-app/core' => 'v1.0.0'],
        'extensions' => ['capell-app/example' => '1.0.0'],
        'migrationHead' => ['name' => '2026_01_01_000000_first', 'batch' => 1],
        'appKeyFingerprint' => str_repeat('b', 16),
        ...$overrides,
    ]);
}

it('reports nothing when the running application matches the snapshot', function (): void {
    expect(CompareBackupApplicationStateAction::run(backupStateFixture(), backupStateFixture()))->toBe([]);
});

it('names each changed, added and removed package and extension', function (): void {
    $differences = implode("\n", CompareBackupApplicationStateAction::run(
        backupStateFixture(),
        backupStateFixture([
            'capellPackages' => ['capell-app/core' => 'v2.0.0', 'capell-app/blog' => 'v1.1.0'],
            'extensions' => [],
        ]),
    ));

    expect($differences)
        ->toContain('capell-app/core v1.0.0 -> v2.0.0')
        ->toContain('capell-app/blog absent -> v1.1.0')
        ->toContain('capell-app/example 1.0.0 -> absent');
});

it('reports a different lock file and migration head, and ignores the key fingerprint', function (): void {
    $differences = CompareBackupApplicationStateAction::run(
        backupStateFixture(),
        backupStateFixture([
            'composerLockSha256' => str_repeat('c', 64),
            'migrationHead' => ['name' => '2026_02_01_000000_second', 'batch' => 2],
            'appKeyFingerprint' => str_repeat('d', 16),
        ]),
    );

    expect($differences)->toHaveCount(2)
        ->and(implode("\n", $differences))->toContain('composer.lock')->toContain('2026_02_01_000000_second (batch 2)');
});
