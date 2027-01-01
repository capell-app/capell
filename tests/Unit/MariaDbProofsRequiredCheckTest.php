<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

// Outcome: the proofs are a required check on main, so they must run in the merge queue, and must also report on a pull
// request (a skipped job counts as passed). Without that report no pull request could enter the queue.
it('runs the MariaDB proofs in the merge queue and reports them on a pull request without running them', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/mariadb-suite.yml');
    $job = $workflow['jobs']['mariadb-proofs'];

    expect($workflow['on'])->toHaveKeys(['merge_group', 'pull_request'])
        ->and($workflow['on']['pull_request'])->not->toHaveKeys(['paths', 'paths-ignore'])
        ->and($job['name'])->toBe('Opt-in proofs on MariaDB 11.8')
        ->and($job['if'] ?? null)->toBe("\${{ github.event_name != 'pull_request' }}")
        ->and($job)->not->toHaveKey('continue-on-error');
});
