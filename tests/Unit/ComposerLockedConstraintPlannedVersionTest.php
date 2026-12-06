<?php

declare(strict_types=1);

use Capell\Tests\Support\ComposerLockedConstraintGuard;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @return list<array{manifest: string, section: string, dependency: string, constraint: string}> */
function plannedFloorRequirement(string $constraint): array
{
    return [['manifest' => 'packages/admin/composer.json', 'section' => 'require', 'dependency' => 'capell-app/core', 'constraint' => $constraint]];
}

/** @return array<string, array{version: string, source: string}> */
function plannedFloorLocked(): array
{
    return ['capell-app/core' => ['version' => 'v1.0.89', 'source' => 'App composer.lock']];
}

/** @return array<string, array{version: string, source: string}> */
function plannedFloorPlan(string $version): array
{
    return ['capell-app/core' => ['version' => $version, 'source' => 'the release plan (CAPELL_RELEASE_PLANNED_VERSIONS)']];
}

it('admits a floor raised to the version this release publishes', function (): void {
    expect(ComposerLockedConstraintGuard::failures(plannedFloorRequirement('^1.0.90'), plannedFloorLocked(), [], plannedFloorPlan('1.0.90')))
        ->toBe([]);
});

it('refuses a floor above the version this release publishes', function (): void {
    expect(ComposerLockedConstraintGuard::failures(plannedFloorRequirement('^1.0.91'), plannedFloorLocked(), [], plannedFloorPlan('1.0.90')))
        ->toBe(['packages/admin/composer.json require capell-app/core ^1.0.91 excludes 1.0.90 from the release plan (CAPELL_RELEASE_PLANNED_VERSIONS).']);
});

it('still refuses a constraint that excludes the locked version when the plan does not publish a newer one', function (array $planned): void {
    $failures = ComposerLockedConstraintGuard::failures(plannedFloorRequirement('^1.0.90'), plannedFloorLocked(), [], $planned);

    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toStartWith('packages/admin/composer.json require capell-app/core ^1.0.90 excludes v1.0.89 from App composer.lock.');
})->with([
    'no plan' => [[]],
    'plan older than the lock' => [plannedFloorPlan('1.0.88')],
]);

it('refuses a constraint that admits the locked version but not the one this release locks', function (): void {
    expect(ComposerLockedConstraintGuard::failures(plannedFloorRequirement('>=1.0.80 <1.0.90'), plannedFloorLocked(), [], plannedFloorPlan('1.0.90')))
        ->toHaveCount(1);
});

describe('planned versions', function (): void {
    beforeEach(function (): void {
        $this->repository = sys_get_temp_dir() . '/capell-planned-floor-' . bin2hex(random_bytes(8));
        mkdir($this->repository);
        $this->git = function (array $arguments): string {
            $process = new Process(['git', '-C', $this->repository, '-c', 'user.name=Tag fixture', '-c', 'user.email=tag-fixture@example.invalid', ...$arguments]);
            // Hang ceiling only: a busy host must slow this down, never fail it.
            $process->setTimeout(300);
            $process->mustRun();

            return trim($process->getOutput());
        };
        ($this->git)(['init', '--quiet']);
        ($this->git)(['commit', '--quiet', '--allow-empty', '-m', 'fixture']);

        foreach (['v1.0.9', 'v1.0.89', 'v1.0.90-beta.1', 'v1.0.x'] as $tag) {
            ($this->git)(['tag', $tag]);
        }

        // Core also carries an older product's v2 tags on history main never reached.
        ($this->git)(['tag', 'v2.0.88', ($this->git)(['commit-tree', ($this->git)(['rev-parse', 'HEAD^{tree}']), '-m', 'unrelated'])]);

        $this->previous = getenv(ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE);
    });

    afterEach(function (): void {
        putenv($this->previous === false
            ? ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE
            : ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE . '=' . $this->previous);
        (new Filesystem)->deleteDirectory($this->repository);
    });

    it('falls back to the next patch after the highest stable Core tag this commit descends from', function (): void {
        putenv(ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE);

        expect(ComposerLockedConstraintGuard::plannedVersions($this->repository))->toBe(['capell-app/core' => [
            'version' => '1.0.90',
            'source' => 'the next patch after Core tag v1.0.89 (CAPELL_RELEASE_PLANNED_VERSIONS is unset)',
        ]]);
    });

    it('takes the release plan over the tags when the release exports one', function (): void {
        putenv(ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE . '=capell-app/admin=1.1.0 capell-app/core=1.1.0');

        expect(ComposerLockedConstraintGuard::plannedVersions($this->repository))->toBe([
            'capell-app/admin' => ['version' => '1.1.0', 'source' => 'the release plan (CAPELL_RELEASE_PLANNED_VERSIONS)'],
            'capell-app/core' => ['version' => '1.1.0', 'source' => 'the release plan (CAPELL_RELEASE_PLANNED_VERSIONS)'],
        ]);
    });

    it('refuses a malformed release plan rather than ignoring it', function (string $plan): void {
        putenv(ComposerLockedConstraintGuard::PLANNED_VERSIONS_VARIABLE . '=' . $plan);

        expect(fn (): array => ComposerLockedConstraintGuard::plannedVersions($this->repository))
            ->toThrow(RuntimeException::class);
    })->with(['capell-app/core=1.0.90-beta.1', 'capell-app/core', 'capell-app/core=1.0.90 capell-app/core=1.0.91']);
});
