<?php

declare(strict_types=1);

use Capell\Tests\Support\ComposerLockedConstraintGuard;
use Composer\Semver\Semver;

/** The first release of a library that has what Capell calls, and the last one without it. */
it('asks for a release that has what Capell uses', function (string $dependency, string $package, string $without, string $with): void {
    $root = dirname(__DIR__, 2);
    $manifests = array_map(
        static fn (string $path): string => substr($path, strlen($root) + 1),
        [$root . '/composer.json', ...(glob($root . '/packages/*/composer.json') ?: [])],
    );
    $requirements = array_filter(
        ComposerLockedConstraintGuard::requirements($root, $manifests),
        static fn (array $requirement): bool => $requirement['dependency'] === $dependency,
    );

    expect(array_column($requirements, 'manifest'))->toContain('composer.json', $package);

    foreach ($requirements as $requirement) {
        expect(Semver::satisfies($without, $requirement['constraint']))->toBeFalse($requirement['manifest'])
            ->and(Semver::satisfies($with, $requirement['constraint']))->toBeTrue($requirement['manifest']);
    }
})->with([
    'the pages above a page, from the top down' => ['aimeos/laravel-nestedset', 'packages/core/composer.json', '7.3.1', '7.3.2'],
    'the names of permissions of your own' => ['bezhansalleh/filament-shield', 'packages/admin/composer.json', '4.2.9', '4.3.0'],
]);
