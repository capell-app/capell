<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/release/ReleaseEngine.php';

use Capell\Release\CommandRunner;
use Capell\Release\DependencyGraph;
use Capell\Release\LockstepFloor;
use Capell\Release\PlanValidator;
use Capell\Release\ProcessCommandRunner;
use Capell\Release\ReleaseEngine;
use Capell\Release\ReleaseException;
use Capell\Release\ResumeDecision;

it('captures large output from both process streams without blocking', function (): void {
    $runner = new ProcessCommandRunner;
    $result = $runner->run([
        PHP_BINARY,
        '-r',
        'fwrite(STDERR, str_repeat("error", 20000)); echo str_repeat("output", 20000);',
    ]);

    expect($result['exitCode'])->toBe(0)
        ->and($result['output'])->toHaveLength(120000)
        ->and($result['error'] ?? '')->toHaveLength(100000);
});

it('orders direct dependencies before consumers', function (): void {
    expect(DependencyGraph::order(['admin' => ['core'], 'core' => [], 'marketplace' => ['admin', 'core']]))
        ->toBe(['core', 'admin', 'marketplace']);
});

it('rejects dependency cycles', function (): void {
    DependencyGraph::order(['core' => ['admin'], 'admin' => ['core']]);
})->throws(ReleaseException::class, 'Dependency cycle');

it('rejects self versions and legacy Capell constraints', function (array $manifest): void {
    (new PlanValidator)->validateManifest($manifest);
})->with([
    [['version' => '1.0.0']],
    [['require' => ['capell-app/core' => '*']]],
    [['require' => ['capell-app/core' => '^4.0']]],
    [['require' => ['capell-app/core' => '^3.0']]],
    [['require' => ['capell-app/core' => '~4.0']]],
    [['require' => ['capell-app/core' => '>=4 <5']]],
    [['require' => ['capell-app/core' => '4']]],
    [['require' => ['capell-app/core' => '0.0.*']]],
])->throws(ReleaseException::class);

it('accepts a stable v1 internal minimum', function (string $constraint): void {
    (new PlanValidator)->validateManifest(['require' => ['capell-app/core' => $constraint]]);
    expect(true)->toBeTrue();
})->with(['^1.0', '^1.0.34']);

it('allows the declared release inventory to add or retire packages around a published baseline', function (array $definitions): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));

    PlanValidator::assertDeclaredMaturity($plan, $definitions);

    expect(true)->toBeTrue();
})->with([
    'retired package' => [[]],
    'replacement package' => [[['name' => 'capell-app/admin', 'maturity' => 'stable']]],
    'new package' => [[
        ['name' => 'capell-app/core', 'maturity' => 'stable'],
        ['name' => 'capell-app/admin', 'maturity' => 'stable'],
    ]],
]);

it('requires published packages that remain declared to retain their declared maturity', function (): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));

    expect(fn () => PlanValidator::assertDeclaredMaturity($plan, [
        ['name' => 'capell-app/core', 'maturity' => 'beta'],
    ]))->toThrow(
        ReleaseException::class,
        'Package capell-app/core declares maturity beta in config/release-packages.json but the plan resolves stable.',
    );
});

it('rejects release metadata that does not describe the exact version transition', function (array $package): void {
    expect(fn () => PlanValidator::assertVersionTransition($package))
        ->toThrow(ReleaseException::class, 'Invalid release transition for capell-app/core.');
})->with([
    'unknown type' => [['name' => 'capell-app/core', 'current_version' => '1.0.0', 'proposed_version' => '1.0.1', 'release_type' => 'hotfix', 'maturity' => 'stable']],
    'baseline with current version' => [['name' => 'capell-app/core', 'current_version' => '1.0.0', 'proposed_version' => '1.0.0', 'release_type' => 'baseline', 'maturity' => 'stable']],
    'skipped patch' => [['name' => 'capell-app/core', 'current_version' => '1.0.0', 'proposed_version' => '1.0.2', 'release_type' => 'patch', 'maturity' => 'stable']],
    'invalid beta opening' => [['name' => 'capell-app/core', 'current_version' => '1.0.0', 'proposed_version' => '1.1.0-beta.2', 'release_type' => 'beta', 'maturity' => 'beta']],
    'invalid promotion' => [['name' => 'capell-app/core', 'current_version' => '1.1.0-beta.2', 'proposed_version' => '1.1.1', 'release_type' => 'promote', 'maturity' => 'stable']],
]);

it('validates local package requirements against an imported external ledger', function (): void {
    $sourceCommit = str_repeat('a', 40);
    $externalCommit = str_repeat('b', 40);
    $externalTree = str_repeat('c', 40);
    $localTree = str_repeat('d', 40);
    $external = [
        'name' => 'capell-app/core',
        'path' => 'packages/core',
        'repository' => 'capell-app/core',
        'version' => '1.0.0',
        'previous_version' => null,
        'source_commit' => $externalCommit,
        'subtree_hash' => $externalTree,
        'direct_capell_dependencies' => [],
        'resolved_minimum_versions' => [],
        'maturity' => 'stable',
    ];
    $local = [
        'name' => 'capell-app/example',
        'path' => 'packages/example',
        'repository' => 'capell-app/example',
        'version' => '1.0.0',
        'previous_version' => null,
        'source_commit' => $sourceCommit,
        'source_tag' => 'example/v1.0.0',
        'subtree_hash' => $localTree,
        'direct_capell_dependencies' => ['capell-app/core'],
        'resolved_minimum_versions' => ['capell-app/core' => '1.0.0'],
        'maturity' => 'stable',
    ];
    $selected = [
        'name' => 'capell-app/example',
        'path' => 'packages/example',
        'split_repository' => 'capell-app/example',
        'current_version' => null,
        'proposed_version' => '1.0.0',
        'source_commit' => $sourceCommit,
        'source_tag' => 'example/v1.0.0',
        'subtree_hash' => $localTree,
        'direct_capell_dependencies' => ['capell-app/core'],
        'resolved_minimum_versions' => ['capell-app/core' => '1.0.0'],
        'reason' => 'baseline',
        'release_type' => 'baseline',
        'publication_state' => 'pending',
        'tag_sha' => null,
        'maturity' => 'stable',
    ];
    $plan = [
        'schema_version' => 1,
        'source' => ['repository' => 'source', 'commit' => $sourceCommit],
        'inventory' => [['name' => 'capell-app/example', 'path' => 'packages/example', 'repository' => 'capell-app/example', 'version' => '1.0.0']],
        'external_ledger' => [$external],
        'ledger' => [$local],
        'packages' => [$selected],
        'dependency_order' => ['capell-app/example'],
    ];

    (new PlanValidator)->validate($plan);
    expect(true)->toBeTrue();

    $missing = $plan;
    $missing['external_ledger'] = [];
    expect(fn () => (new PlanValidator)->validate($missing))
        ->toThrow(ReleaseException::class, 'unknown, duplicate, or self dependency');

    $incompatible = $plan;
    $incompatible['external_ledger'][0]['version'] = '1.1.0';
    expect(fn () => (new PlanValidator)->validate($incompatible))
        ->toThrow(ReleaseException::class, 'incompatible minimum');

    $cycle = $plan;
    $cycle['external_ledger'][0]['direct_capell_dependencies'] = ['capell-app/example'];
    $cycle['external_ledger'][0]['resolved_minimum_versions'] = ['capell-app/example' => '1.0.0'];
    expect(fn () => (new PlanValidator)->validate($cycle))
        ->toThrow(ReleaseException::class, 'Dependency cycle');
});

it('resumes only an existing matching immutable tag', function (): void {
    expect(ResumeDecision::forTag(null, 'abc'))->toBe('publish')
        ->and(ResumeDecision::forTag('abc', 'abc'))->toBe('resume');
    ResumeDecision::forTag('def', 'abc');
})->throws(ReleaseException::class, 'immutable tag');

it('publishes a verified split and records atomic resumable state', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tagSha = str_repeat('d', 40);
    $runner = new class($sha, $tree, $split, $tagSha) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split, private readonly string $tagSha) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $joined = implode(' ', $command);

            if (str_contains($joined, 'git/ref/heads/main')) {
                return ['output' => str_repeat('f', 40), 'exitCode' => 0];
            }

            return match (true) {
                str_contains($joined, 'status --porcelain') => ['output' => '', 'exitCode' => 0],
                str_contains($joined, 'rev-parse HEAD') => ['output' => $this->sha, 'exitCode' => 0],
                str_contains($joined, 'rev-parse FETCH_HEAD') => ['output' => str_repeat('f', 40), 'exitCode' => 0],
                str_contains($joined, ':packages/core') => ['output' => $this->tree, 'exitCode' => 0],
                str_contains($joined, '--format=%ct') => ['output' => '1790000000', 'exitCode' => 0],
                str_contains($joined, 'commit-tree') => ['output' => $this->split, 'exitCode' => 0],
                str_contains($joined, str_repeat('f', 40) . '^{tree}') => ['output' => str_repeat('e', 40), 'exitCode' => 0],
                str_contains($joined, '^{tree}') => ['output' => $this->tree, 'exitCode' => 0],
                str_contains($joined, 'git/ref/tags') && count(array_filter($this->commands, fn (array $seen): bool => str_contains(implode(' ', $seen), 'git/ref/tags'))) === 1 => ['output' => '', 'exitCode' => 1],
                str_contains($joined, 'git/ref/tags') => ['output' => $this->tagSha, 'exitCode' => 0],
                default => ['output' => '', 'exitCode' => 0],
            };
        }
    };
    $plan = ['schema_version' => 1, 'source' => ['repository' => 'source', 'commit' => $sha], 'inventory' => [['name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core', 'version' => '1.0.0']], 'ledger' => [['name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core', 'version' => '1.0.0', 'previous_version' => null, 'source_commit' => $sha, 'subtree_hash' => $tree, 'direct_capell_dependencies' => [], 'resolved_minimum_versions' => [], 'maturity' => 'stable']], 'packages' => [[
        'name' => 'capell-app/core', 'path' => 'packages/core', 'split_repository' => 'capell-app/core', 'current_version' => null,
        'proposed_version' => '1.0.0', 'source_commit' => $sha, 'source_tag' => 'core/v1.0.0', 'subtree_hash' => $tree, 'direct_capell_dependencies' => [],
        'resolved_minimum_versions' => [], 'reason' => 'baseline', 'release_type' => 'baseline', 'publication_state' => 'pending', 'tag_sha' => null, 'maturity' => 'stable',
    ]], 'dependency_order' => ['capell-app/core']];
    $path = tempnam(sys_get_temp_dir(), 'release-plan-');
    putenv('GH_TOKEN=test-token');
    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);
    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($state['packages']['capell-app/core']['split_sha'])->toBe($split)
        ->and($state['packages']['capell-app/core']['tag_sha'])->toBe($tagSha)
        ->and(implode("\n", array_map(fn (array $command): string => implode(' ', $command), $runner->commands)))
        ->toContain('commit-tree')->toContain(':refs/heads/main')->toContain('--force-with-lease=refs/heads/main:' . str_repeat('f', 40))->toContain(':refs/tags/v1.0.0')
        ->toContain('rev-parse FETCH_HEAD')->not->toContain('capell-release-capell-')->not->toContain('refs/remotes/');
    $commitTreeCommands = array_values(array_filter($runner->commands, static fn (array $command): bool => in_array('commit-tree', $command, true)));
    expect($commitTreeCommands)->toHaveCount(1)
        ->and($commitTreeCommands[0][0])->toBe('env')
        ->and($commitTreeCommands[0])->toContain('GIT_AUTHOR_NAME=Capell Release')
        ->and($commitTreeCommands[0])->toContain('GIT_AUTHOR_DATE=2026-09-21T14:13:20Z')
        ->and($commitTreeCommands[0])->toContain('GIT_COMMITTER_DATE=2026-09-21T14:13:20Z');
    $commands = array_map(fn (array $command): string => implode(' ', $command), $runner->commands);
    $mainIndex = array_find_key($commands, fn (string $command): bool => str_contains($command, ':refs/heads/main'));
    $sourceTagIndex = array_find_key($commands, fn (string $command): bool => str_contains($command, 'refs/tags/core/v1.0.0:refs/tags/core/v1.0.0'));
    $tagIndex = array_find_key($commands, fn (string $command): bool => str_contains($command, ':refs/tags/v1.0.0'));
    expect($mainIndex)->toBeLessThan($sourceTagIndex)
        ->and($sourceTagIndex)->toBeLessThan($tagIndex)
        ->and(array_filter($commands, static fn (string $command): bool => str_contains($command, 'release-eligibility.php') || str_contains($command, 'release-preflight.php')))->toBeEmpty()
        ->and($state)->not->toHaveKey('preflight');
    @unlink($path);
    @unlink($path . '.state.json');
});

it('disables git hooks on every push it issues', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tagSha = str_repeat('d', 40);
    $runner = new class($sha, $tree, $split, $tagSha) implements CommandRunner
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split, private readonly string $tagSha) {}

        /** @param list<string> $command */
        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $joined = implode(' ', $command);

            if (str_contains($joined, 'git/ref/heads/main')) {
                return ['output' => str_repeat('f', 40), 'exitCode' => 0];
            }

            return match (true) {
                str_contains($joined, 'rev-parse HEAD') => ['output' => $this->sha, 'exitCode' => 0],
                str_contains($joined, 'rev-parse FETCH_HEAD') => ['output' => str_repeat('f', 40), 'exitCode' => 0],
                str_contains($joined, ':packages/core') => ['output' => $this->tree, 'exitCode' => 0],
                str_contains($joined, '--format=%ct') => ['output' => '1790000000', 'exitCode' => 0],
                str_contains($joined, 'commit-tree') => ['output' => $this->split, 'exitCode' => 0],
                str_contains($joined, str_repeat('f', 40) . '^{tree}') => ['output' => str_repeat('e', 40), 'exitCode' => 0],
                str_contains($joined, '^{tree}') => ['output' => $this->tree, 'exitCode' => 0],
                str_contains($joined, 'git/ref/tags') && count(array_filter($this->commands, fn (array $seen): bool => str_contains(implode(' ', $seen), 'git/ref/tags'))) === 1 => ['output' => '', 'exitCode' => 1],
                str_contains($joined, 'git/ref/tags') => ['output' => $this->tagSha, 'exitCode' => 0],
                default => ['output' => '', 'exitCode' => 0],
            };
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'release-plan-');
    putenv('GH_TOKEN=test-token');
    try {
        new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);
    } finally {
        @unlink($path);
        @unlink($path . '.state.json');
    }

    // The sealed release worktrees lack the shared pre-push hook's
    // configuration, so a push that lets hooks run fails with only
    // "failed to push some refs". Every push - split main, source tag and
    // split tag - must therefore disable hooks for that invocation.
    $pushes = array_values(array_filter($runner->commands, static fn (array $command): bool => in_array('push', $command, true)));
    $refspecs = array_map(static fn (array $command): string => end($command), $pushes);
    expect($refspecs)->toContain($split . ':refs/heads/main')
        ->toContain('refs/tags/core/v1.0.0:refs/tags/core/v1.0.0')
        ->toContain($split . ':refs/tags/v1.0.0');
    foreach ($pushes as $push) {
        expect(array_slice($push, 0, 4))->toBe(['git', '-c', 'core.hooksPath=/dev/null', 'push']);
    }
});

it('publishes without retired eligibility or preflight gates', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tagSha = str_repeat('d', 40);
    $runner = new class($sha, $tree, $split, $tagSha) implements CommandRunner
    {
        public array $commands = [];

        private int $tagRefChecks = 0;

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split, private readonly string $tagSha) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            if (str_contains($text, 'git/ref/heads/main') || str_contains($text, 'ls-remote --tags') || str_contains($text, 'rev-parse -q --verify refs/tags/')) {
                return ['output' => '', 'exitCode' => 1];
            }

            if (str_contains($text, 'git/ref/tags')) {
                return ++$this->tagRefChecks === 1
                    ? ['output' => '', 'exitCode' => 1]
                    : ['output' => $this->tagSha, 'exitCode' => 0];
            }

            if (str_contains($text, 'gh release view')) {
                return ['output' => '', 'exitCode' => 1];
            }

            return ['output' => match (true) {
                str_contains($text, 'status --porcelain') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core') => $this->tree,
                str_contains($text, '--format=%ct') => '1790000000',
                str_contains($text, 'commit-tree') => $this->split,
                str_contains($text, '^{tree}') => $this->tree,
                default => '',
            }, 'exitCode' => 0];
        }
    };

    putenv('GH_TOKEN=test-token');
    $path = tempnam(sys_get_temp_dir(), 'release-plan-');
    try {
        $plan = releaseEnginePlan($sha, $tree);
        // publish() now re-asserts declared maturity, which compares the plan
        // ledger against the root's config/release-packages.json. This case is
        // about the retired eligibility/preflight gates, not the real package
        // inventory, so give it a root whose declarations match its one-package
        // plan rather than the repository's own five-package inventory.
        new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);

        $commands = array_map(static fn (array $command): string => implode(' ', $command), $runner->commands);
        $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);
        expect(array_filter($commands, static fn (string $command): bool => str_contains($command, 'release-eligibility.php') || str_contains($command, 'release-preflight.php')))->toBeEmpty()
            ->and($state['packages']['capell-app/core']['state'])->toBe('published')
            ->and($state['packages']['capell-app/core']['split_sha'])->toBe($split)
            ->and($state['packages']['capell-app/core']['tag_sha'])->toBe($tagSha)
            ->and($state)->not->toHaveKey('preflight');
    } finally {
        @unlink($path);
        @unlink($path . '.state.json');
    }
});

it('aborts a mismatched remote tag before pushing', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $runner = new class($sha, $tree, $split) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status --porcelain') => '', str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core'), str_contains($text, '^{tree}') => $this->tree,
                str_contains($text, '--format=%ct') => '1790000000',
                str_contains($text, 'commit-tree') => $this->split, str_contains($text, 'git/ref/tags') => str_repeat('d', 40),
                str_contains($text, 'git/tags/') => str_repeat('e', 40), default => '',
            }, 'exitCode' => 0];
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, tempnam(sys_get_temp_dir(), 'plan-')))
        ->toThrow(ReleaseException::class, 'immutable tag');

    expect(array_filter($runner->commands, fn (array $command): bool => in_array('push', $command, true)))->toBeEmpty();
});

it('verify rejects remote main drift', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tag = str_repeat('d', 40);
    $runner = new readonly class($sha, $tree, $tag) implements CommandRunner
    {
        public function __construct(private string $sha, private string $tree, private string $tag) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core') => $this->tree,str_contains($text, 'isPrerelease') => 'false',str_contains($text, 'git/ref/tags') => $this->tag,str_contains($text, 'git/ref/heads/main') => str_repeat('e', 40),default => 'ok'
            }, 'exitCode' => 0];
        }
    };
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    file_put_contents($path . '.state.json', json_encode(['packages' => ['capell-app/core' => ['tag_sha' => $tag, 'split_sha' => $split]]], JSON_THROW_ON_ERROR));
    $plan = releaseEnginePlan($sha, $tree);
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->verify($plan, $path))
        ->toThrow(ReleaseException::class, 'Remote main drift');
    @unlink($path);
    @unlink($path . '.state.json');
});

it('verify lists the source tags once for the whole plan and reports progress per package', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tag = str_repeat('d', 40);
    $runner = new class($sha, $tree, $tag, $split) implements CommandRunner
    {
        public int $sourceListings = 0;

        public bool $adminTagged = true;

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $tag, private readonly string $split) {}

        /** @param list<string> $command */
        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);
            if (str_contains($text, 'ls-remote')) {
                $this->sourceListings++;
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/') => $this->tree,
                str_contains($text, 'isPrerelease') => 'false',
                str_contains($text, 'git/ref/tags') => $this->tag,
                str_contains($text, 'git/ref/heads/main') => $this->split,
                str_contains($text, 'ls-remote') => ($this->adminTagged ? sprintf("%s\trefs/tags/admin/v1.0.0\n", $this->sha) : '') . sprintf("%s\trefs/tags/core/v1.0.0\n", $this->sha),
                default => 'ok',
            }, 'exitCode' => 0];
        }
    };
    $plan = twoPackageReleasePlan($sha, ['capell-app/core' => $tree, 'capell-app/admin' => $tree]);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $entry = ['tag_sha' => $tag, 'split_sha' => $split];
    file_put_contents($path . '.state.json', json_encode(['packages' => ['capell-app/core' => $entry, 'capell-app/admin' => $entry]], JSON_THROW_ON_ERROR));
    $reported = [];

    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->verify($plan, $path, function (int $checked, int $total, string $name) use (&$reported): void {
        $reported[] = [$checked, $total, $name];
    });

    expect($runner->sourceListings)->toBe(1)
        ->and($reported)->toBe([[1, 2, 'capell-app/core'], [2, 2, 'capell-app/admin']]);

    $runner->adminTagged = false;
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->verify($plan, $path))
        ->toThrow(ReleaseException::class, 'Source tag drift for capell-app/admin.');
    @unlink($path);
    @unlink($path . '.state.json');
});

it('verifies source tags against the declared source checkout origin', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $root = releaseEngineRootForPlan(releaseEnginePlan($sha, $tree));
    $runner = new class($sha, $tree, $split) implements CommandRunner
    {
        public ?string $sourceTagWorkingDirectory = null;

        public function __construct(
            private readonly string $sha,
            private readonly string $tree,
            private readonly string $split,
        ) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);

            if (str_contains($text, 'ls-remote --tags origin')) {
                $this->sourceTagWorkingDirectory = $workingDirectory;
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core') => $this->tree,
                str_contains($text, 'isPrerelease') => 'false',
                str_contains($text, 'git/ref/tags') => $this->split,
                str_contains($text, 'git/ref/heads/main') => $this->split,
                str_contains($text, 'ls-remote --tags origin') => $this->sha . "\trefs/tags/core/v1.0.0",
                default => '',
            }, 'exitCode' => 0];
        }
    };
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    file_put_contents($path . '.state.json', json_encode([
        'packages' => [
            'capell-app/core' => [
                'tag_sha' => $split,
                'split_sha' => $split,
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    $plan = releaseEnginePlan($sha, $tree);

    new ReleaseEngine($root, $runner)->verify($plan, $path);

    expect($runner->sourceTagWorkingDirectory)->toBe($root);
    @unlink($path);
    @unlink($path . '.state.json');
});

it('publish refuses exact source subtree drift before splitting', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class($sha) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(private readonly string $sha) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, '--format=%ct') => '1790000000',default => str_repeat('f', 40)
            }, 'exitCode' => 0];
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, tempnam(sys_get_temp_dir(), 'plan-')))
        ->toThrow(ReleaseException::class, 'Source tree drift');
    expect(array_filter($runner->commands, fn (array $command): bool => array_intersect(['commit-tree', 'push'], $command) !== []))->toBeEmpty();
});

/** @return array<string,mixed> */
function releaseEnginePlan(string $sha, string $tree): array
{
    $history = ['name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core', 'version' => '1.0.0', 'previous_version' => null, 'source_commit' => $sha, 'subtree_hash' => $tree, 'direct_capell_dependencies' => [], 'resolved_minimum_versions' => [], 'maturity' => 'stable'];

    return ['schema_version' => 1, 'source' => ['repository' => 'source', 'commit' => $sha], 'inventory' => [['name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core', 'version' => '1.0.0']], 'ledger' => [$history], 'packages' => [[
        'name' => 'capell-app/core', 'path' => 'packages/core', 'split_repository' => 'capell-app/core', 'current_version' => null, 'proposed_version' => '1.0.0',
        'source_commit' => $sha, 'source_tag' => 'core/v1.0.0', 'subtree_hash' => $tree, 'direct_capell_dependencies' => [], 'resolved_minimum_versions' => [], 'reason' => 'baseline',
        'release_type' => 'baseline', 'publication_state' => 'pending', 'tag_sha' => null, 'maturity' => 'stable',
    ]], 'dependency_order' => ['capell-app/core']];
}

/** @param array<string,mixed> $plan */
function releaseEngineRootForPlan(array $plan): string
{
    $root = sys_get_temp_dir() . '/capell-release-' . bin2hex(random_bytes(5));
    mkdir($root . '/config', 0777, true);
    $definitions = array_map(fn (array $entry): array => [
        'name' => $entry['name'],
        'path' => $entry['path'],
        'repository' => $entry['repository'],
        'maturity' => $entry['maturity'],
    ], $plan['ledger']);
    file_put_contents($root . '/config/release-packages.json', json_encode($definitions, JSON_THROW_ON_ERROR));

    foreach ($plan['packages'] as $package) {
        $manifestPath = $root . '/' . $package['path'] . '/composer.json';
        mkdir(dirname($manifestPath), 0777, true);
        file_put_contents($manifestPath, json_encode([
            'name' => $package['name'],
            'require' => array_fill_keys($package['direct_capell_dependencies'], '^1.0'),
        ], JSON_THROW_ON_ERROR));
    }

    return $root;
}

function twoPackageReleasePlan(string $sha, array $trees): array
{
    $plan = releaseEnginePlan($sha, $trees['capell-app/core']);
    $plan['inventory'][] = ['name' => 'capell-app/admin', 'path' => 'packages/admin', 'repository' => 'capell-app/admin', 'version' => '1.0.0'];
    $plan['ledger'][] = ['name' => 'capell-app/admin', 'path' => 'packages/admin', 'repository' => 'capell-app/admin', 'version' => '1.0.0', 'previous_version' => null, 'source_commit' => $sha, 'subtree_hash' => $trees['capell-app/admin'], 'direct_capell_dependencies' => [], 'resolved_minimum_versions' => [], 'maturity' => 'stable'];
    $plan['packages'][] = ['name' => 'capell-app/admin', 'path' => 'packages/admin', 'split_repository' => 'capell-app/admin', 'current_version' => null, 'proposed_version' => '1.0.0', 'source_commit' => $sha, 'source_tag' => 'admin/v1.0.0', 'subtree_hash' => $trees['capell-app/admin'], 'direct_capell_dependencies' => [], 'resolved_minimum_versions' => [], 'reason' => 'baseline', 'release_type' => 'baseline', 'publication_state' => 'pending', 'tag_sha' => null, 'maturity' => 'stable'];
    $plan['dependency_order'][] = 'capell-app/admin';

    return $plan;
}

it('persists full history and releases every foundation package at one lockstep version', function (): void {
    $root = sys_get_temp_dir() . '/capell-release-' . bin2hex(random_bytes(5));
    mkdir($root . '/config', 0777, true);
    foreach (['core' => [], 'admin' => ['capell-app/core' => '^1.0'], 'marketplace' => ['capell-app/admin' => '^1.0']] as $path => $requires) {
        mkdir($root . '/packages/' . $path, 0777, true);
        file_put_contents($root . '/packages/' . $path . '/composer.json', json_encode(['name' => 'capell-app/' . $path, 'require' => $requires], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    file_put_contents($root . '/config/release-packages.json', json_encode(array_map(fn (string $path): array => ['name' => 'capell-app/' . $path, 'path' => 'packages/' . $path, 'repository' => 'capell-app/' . $path], ['core', 'admin', 'marketplace']), JSON_THROW_ON_ERROR));
    $runner = new class implements CommandRunner
    {
        public string $commit;

        public array $trees = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);
            $output = match (true) {
                str_contains($text, 'status --porcelain') => '',
                str_contains($text, 'rev-parse HEAD') => $this->commit,
                str_contains($text, 'config --get remote.origin.url') => 'git@example.test:capell/core.git',
                str_contains($text, ':packages/core') => $this->trees['core'],
                str_contains($text, ':packages/admin') => $this->trees['admin'],
                str_contains($text, ':packages/marketplace') => $this->trees['marketplace'],
                default => '',
            };

            return ['output' => $output, 'exitCode' => 0];
        }
    };
    $runner->commit = str_repeat('1', 40);
    $runner->trees = ['core' => str_repeat('a', 40), 'admin' => str_repeat('b', 40), 'marketplace' => str_repeat('c', 40)];

    $engine = new ReleaseEngine($root, $runner);
    $baseline = $engine->plan('1.0.0');
    expect($baseline['ledger'])->toHaveCount(3)->and($baseline['packages'])->toHaveCount(3)
        ->and(array_column($baseline['packages'], 'source_tag'))->toBe(['core/v1.0.0', 'admin/v1.0.0', 'marketplace/v1.0.0']);

    $runner->commit = str_repeat('2', 40);
    $runner->trees['core'] = str_repeat('d', 40);
    expect(fn (): array => $engine->plan('incremental', $baseline, ['capell-app/core' => 'minor']))
        ->toThrow(ReleaseException::class, 'Lockstep foundation dependency capell-app/admin->capell-app/core must use ^1.1.');
    expect($engine->raiseFloors('1.1.0'))->toBe(['packages/admin/composer.json', 'packages/marketplace/composer.json']);

    $increment = $engine->plan('incremental', $baseline, ['capell-app/core' => 'minor']);
    expect(array_column($increment['packages'], 'name'))->toBe(['capell-app/core', 'capell-app/admin', 'capell-app/marketplace'])
        ->and(array_values(array_unique(array_column($increment['packages'], 'proposed_version'))))->toBe(['1.1.0'])
        ->and(array_values(array_unique(array_column($increment['packages'], 'release_type'))))->toBe(['minor'])
        ->and(array_values(array_unique(array_column($increment['packages'], 'reason'))))->toBe(['Lockstep minor foundation release.'])
        ->and($increment['ledger'])->toHaveCount(3);

    $runner->commit = str_repeat('3', 40);
    $runner->trees['marketplace'] = str_repeat('e', 40);
    expect($engine->raiseFloors('1.2.0'))->toBe(['packages/admin/composer.json', 'packages/marketplace/composer.json']);
    $next = $engine->plan('incremental', $increment, ['capell-app/marketplace' => 'minor']);
    expect(array_column($next['packages'], 'name'))->toBe(['capell-app/core', 'capell-app/admin', 'capell-app/marketplace'])
        ->and(array_values(array_unique(array_column($next['packages'], 'proposed_version'))))->toBe(['1.2.0'])
        ->and(array_values(array_unique(array_column($next['packages'], 'release_type'))))->toBe(['minor'])
        ->and(array_values(array_unique(array_column($next['packages'], 'reason'))))->toBe(['Lockstep minor foundation release.'])
        ->and($next['ledger'])->toHaveCount(3)
        ->and(array_values(array_unique(array_column($next['ledger'], 'version'))))->toBe(['1.2.0']);
});

it('rejects a lockstep foundation dependency still pinned at self.version', function (): void {
    $root = sys_get_temp_dir() . '/capell-release-' . bin2hex(random_bytes(5));
    mkdir($root . '/config', 0777, true);
    foreach (['core' => [], 'admin' => ['capell-app/core' => 'self.version']] as $path => $requires) {
        mkdir($root . '/packages/' . $path, 0777, true);
        file_put_contents($root . '/packages/' . $path . '/composer.json', json_encode(['name' => 'capell-app/' . $path, 'require' => $requires], JSON_THROW_ON_ERROR));
    }

    file_put_contents($root . '/config/release-packages.json', json_encode(array_map(fn (string $path): array => ['name' => 'capell-app/' . $path, 'path' => 'packages/' . $path, 'repository' => 'capell-app/' . $path], ['core', 'admin']), JSON_THROW_ON_ERROR));
    $runner = new readonly class implements CommandRunner
    {
        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status --porcelain') => '',
                str_contains($text, 'rev-parse HEAD') => str_repeat('1', 40),
                default => str_repeat('a', 40),
            }, 'exitCode' => 0];
        }
    };

    expect(fn (): array => new ReleaseEngine($root, $runner)->plan('1.0.0'))
        ->toThrow(ReleaseException::class, 'Lockstep foundation dependency capell-app/admin->capell-app/core must use ^1.0.');
});

it('rejects beta and promote bump requests because foundation packages release in stable lockstep', function (string $type): void {
    $root = sys_get_temp_dir() . '/capell-release-' . bin2hex(random_bytes(5));
    mkdir($root . '/config', 0777, true);
    mkdir($root . '/packages/core', 0777, true);
    file_put_contents($root . '/packages/core/composer.json', json_encode(['name' => 'capell-app/core'], JSON_THROW_ON_ERROR));
    file_put_contents($root . '/config/release-packages.json', json_encode([['name' => 'capell-app/core', 'path' => 'packages/core', 'repository' => 'capell-app/core']], JSON_THROW_ON_ERROR));
    $runner = new readonly class implements CommandRunner
    {
        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status --porcelain') => '',
                str_contains($text, 'rev-parse HEAD') => str_repeat('1', 40),
                default => str_repeat('a', 40),
            }, 'exitCode' => 0];
        }
    };
    expect(fn (): array => new ReleaseEngine($root, $runner)->plan('1.0.0', null, ['capell-app/core' => $type]))
        ->toThrow(ReleaseException::class, 'Foundation packages release in stable lockstep.');
})->with(['beta', 'promote']);

it('rejects invalid ledger dependency semantics', function (Closure $mutate, string $message): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));
    $plan['ledger'][] = ['name' => 'capell-app/admin', 'path' => 'packages/admin', 'repository' => 'capell-app/admin', 'version' => '1.0.0', 'previous_version' => null, 'source_commit' => str_repeat('a', 40), 'subtree_hash' => str_repeat('c', 40), 'direct_capell_dependencies' => ['capell-app/core'], 'resolved_minimum_versions' => ['capell-app/core' => '1.0.0'], 'maturity' => 'stable'];
    $plan['inventory'][] = ['name' => 'capell-app/admin', 'path' => 'packages/admin', 'repository' => 'capell-app/admin', 'version' => '1.0.0'];
    $mutate($plan);
    expect(fn () => (new PlanValidator)->validate($plan))->toThrow(ReleaseException::class, $message);
})->with([
    'unknown dependency' => [function (array &$plan): void {
        $plan['ledger'][1]['direct_capell_dependencies'] = ['capell-app/missing'];
        $plan['ledger'][1]['resolved_minimum_versions'] = ['capell-app/missing' => '1.0.0'];
    }, 'unknown'],
    'self dependency' => [function (array &$plan): void {
        $plan['ledger'][1]['direct_capell_dependencies'] = ['capell-app/admin'];
        $plan['ledger'][1]['resolved_minimum_versions'] = ['capell-app/admin' => '1.0.0'];
    }, 'self'],
    'cycle' => [function (array &$plan): void {
        $plan['ledger'][0]['direct_capell_dependencies'] = ['capell-app/admin'];
        $plan['ledger'][0]['resolved_minimum_versions'] = ['capell-app/admin' => '1.0.0'];
    }, 'Dependency cycle'],
    'missing minimum' => [function (array &$plan): void {
        $plan['ledger'][1]['resolved_minimum_versions'] = [];
    }, 'resolve every'],
    'extra minimum' => [function (array &$plan): void {
        $plan['ledger'][1]['resolved_minimum_versions']['capell-app/admin'] = '1.0.0';
    }, 'resolve every'],
    'incompatible minimum' => [function (array &$plan): void {
        $plan['ledger'][1]['resolved_minimum_versions']['capell-app/core'] = '1.1.0';
    }, 'incompatible'],
]);

it('rejects non-canonical versions in ledger and selected packages', function (): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));
    $plan['ledger'][0]['version'] = '1.01.00';
    expect(fn () => (new PlanValidator)->validate($plan))->toThrow(ReleaseException::class, 'Ledger entry');
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));
    $plan['packages'][0]['proposed_version'] = '1.01.00';
    expect(fn () => (new PlanValidator)->validate($plan))->toThrow(ReleaseException::class, 'Invalid proposed version');
});

it('rejects a foundation plan with mixed package versions', function (): void {
    $plan = twoPackageReleasePlan(str_repeat('a', 40), [
        'capell-app/core' => str_repeat('b', 40),
        'capell-app/admin' => str_repeat('c', 40),
    ]);
    $plan['packages'][1]['current_version'] = '1.0.0';
    $plan['packages'][1]['proposed_version'] = '1.0.1';
    $plan['packages'][1]['source_tag'] = 'admin/v1.0.1';
    $plan['packages'][1]['release_type'] = 'patch';
    $plan['ledger'][1]['previous_version'] = '1.0.0';
    $plan['ledger'][1]['version'] = '1.0.1';
    $plan['inventory'][1]['version'] = '1.0.1';

    expect(fn () => (new PlanValidator)->validate($plan))
        ->toThrow(ReleaseException::class, 'one lockstep version');
});

it('rejects cross-representation disagreements', function (Closure $mutate, string $message): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));
    $mutate($plan);
    expect(fn () => (new PlanValidator)->validate($plan))->toThrow(ReleaseException::class, $message);
})->with([
    'inventory version' => [fn (array &$plan): string => $plan['inventory'][0]['version'] = '1.0.1', 'Inventory and ledger'],
    'inventory path' => [fn (array &$plan): string => $plan['inventory'][0]['path'] = 'packages/wrong', 'Inventory and ledger'],
    'selected unknown' => [fn (array &$plan): string => $plan['packages'][0]['name'] = 'capell-app/unknown', 'absent from ledger'],
    'selected path' => [fn (array &$plan): string => $plan['packages'][0]['path'] = 'packages/wrong', 'source tag'],
    'selected repository' => [fn (array &$plan): string => $plan['packages'][0]['split_repository'] = 'capell-app/wrong', 'disagrees with ledger'],
    'selected version' => [fn (array &$plan): string => $plan['packages'][0]['proposed_version'] = '1.0.1', 'source tag'],
    'selected hash' => [fn (array &$plan): string => $plan['packages'][0]['subtree_hash'] = str_repeat('c', 40), 'disagrees with ledger'],
    'selected dependencies' => [fn (array &$plan): array => $plan['packages'][0]['direct_capell_dependencies'] = ['capell-app/missing'], 'disagrees with ledger'],
    'selected minimums' => [fn (array &$plan): array => $plan['packages'][0]['resolved_minimum_versions'] = ['capell-app/missing' => '1.0.0'], 'disagrees with ledger'],
]);

it('rejects stale release state before running publication commands', function (): void {
    $plan = releaseEnginePlan(str_repeat('a', 40), str_repeat('b', 40));
    $path = tempnam(sys_get_temp_dir(), 'release-plan-');
    file_put_contents($path . '.state.json', json_encode(['plan_sha256' => str_repeat('0', 64), 'source_commit' => $plan['source']['commit'], 'packages' => []], JSON_THROW_ON_ERROR));
    $runner = new class implements CommandRunner
    {
        public array $commands = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;

            return ['output' => '', 'exitCode' => 0];
        }
    };
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path))
        ->toThrow(ReleaseException::class, 'different plan');
    expect($runner->commands)->toBeEmpty();
    @unlink($path);
    @unlink($path . '.state.json');
});

it('never exposes command stderr secrets when a push fails', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $secret = 'ghs_super_secret_token';
    $runner = new readonly class($sha, $tree, $split, $secret) implements CommandRunner
    {
        public function __construct(private string $sha, private string $tree, private string $split, private string $secret) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);
            if (in_array('push', $command, true)) {
                return ['output' => '', 'error' => 'authorization: Bearer ' . $this->secret, 'exitCode' => 1];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core'),str_contains($text, '^{tree}') => $this->tree,str_contains($text, '--format=%ct') => '1790000000',str_contains($text, 'commit-tree') => $this->split,default => ''
            }, 'exitCode' => str_contains($text, 'git/ref/tags') ? 1 : 0];
        }
    };
    putenv('GH_TOKEN=' . $secret);
    try {
        $plan = releaseEnginePlan($sha, $tree);
        new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, tempnam(sys_get_temp_dir(), 'plan-'));
        expect(false)->toBeTrue();
    } catch (ReleaseException $releaseException) {
        expect($releaseException->getMessage())->not->toContain($secret)->not->toContain('Bearer')->toContain('[redacted]');
    }
});

it('preserves completed state while recording a later package', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tag = str_repeat('d', 40);
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $hash = hash('sha256', json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    file_put_contents($path . '.state.json', json_encode(['plan_sha256' => $hash, 'source_commit' => $sha, 'packages' => ['capell-app/earlier' => ['state' => 'published', 'tag_sha' => 'kept']]], JSON_THROW_ON_ERROR));
    $runner = new class($sha, $tree, $split, $tag) implements CommandRunner
    {
        private int $tagCalls = 0;

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split, private readonly string $tag) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $text = implode(' ', $command);
            if (str_contains($text, 'git/ref/tags') && ++$this->tagCalls === 1) {
                return ['output' => '', 'exitCode' => 1];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core'),str_contains($text, '^{tree}') => $this->tree,str_contains($text, '--format=%ct') => '1790000000',str_contains($text, 'commit-tree') => $this->split,str_contains($text, 'git/ref/tags') => $this->tag,default => ''
            }, 'exitCode' => 0];
        }
    };
    putenv('GH_TOKEN=test');
    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);
    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($state['packages']['capell-app/earlier']['tag_sha'])->toBe('kept')->and($state['packages'])->toHaveKey('capell-app/core');
    @unlink($path);
    @unlink($path . '.state.json');
});

it('reuses the recorded split commit when resuming after main was pushed', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $tagSha = str_repeat('d', 40);
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $hash = hash('sha256', json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    file_put_contents($path . '.state.json', json_encode([
        'plan_sha256' => $hash,
        'source_commit' => $sha,
        'packages' => [
            'capell-app/core' => [
                'state' => 'main_pushed',
                'split_sha' => $split,
                'tag' => 'v1.0.0',
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    $runner = new class($sha, $tree, $split, $tagSha) implements CommandRunner
    {
        public array $commands = [];

        private int $tagCalls = 0;

        public function __construct(
            private readonly string $sha,
            private readonly string $tree,
            private readonly string $split,
            private readonly string $tagSha,
        ) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            if (str_contains($text, 'git/ref/tags')) {
                return ++$this->tagCalls === 1
                    ? ['output' => '', 'exitCode' => 1]
                    : ['output' => $this->tagSha, 'exitCode' => 0];
            }

            if (str_contains($text, 'rev-parse -q --verify refs/tags/')
                || str_contains($text, 'ls-remote --tags')) {
                return ['output' => '', 'exitCode' => 1];
            }

            if (str_contains($text, 'gh release view')) {
                return ['output' => '', 'exitCode' => 1];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core') => $this->tree,
                str_contains($text, '^{tree}') => $this->tree,
                str_contains($text, 'git/ref/heads/main') => $this->split,
                default => '',
            }, 'exitCode' => 0];
        }
    };

    putenv('GH_TOKEN=test');
    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);

    $commands = array_map(static fn (array $command): string => implode(' ', $command), $runner->commands);
    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(array_filter($commands, static fn (string $command): bool => str_contains($command, 'commit-tree')))->toBeEmpty()
        ->and(array_filter($commands, static fn (string $command): bool => str_contains($command, ':refs/heads/main')))->toBeEmpty()
        ->and(array_filter($runner->commands, static fn (array $command): bool => ($command[0] ?? null) === PHP_BINARY))->toBeEmpty()
        ->and($state['packages']['capell-app/core']['state'])->toBe('published')
        ->and($state['packages']['capell-app/core']['split_sha'])->toBe($split)
        ->and($state['packages']['capell-app/core']['tag_sha'])->toBe($tagSha);

    @unlink($path);
    @unlink($path . '.state.json');
});

it('fails closed when remote main drifted after a recorded push', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $driftedMain = str_repeat('d', 40);
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $hash = hash('sha256', json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    file_put_contents($path . '.state.json', json_encode([
        'plan_sha256' => $hash,
        'source_commit' => $sha,
        'packages' => [
            'capell-app/core' => [
                'state' => 'main_pushed',
                'split_sha' => $split,
                'tag' => 'v1.0.0',
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    $runner = new class($sha, $tree, $driftedMain) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(
            private readonly string $sha,
            private readonly string $tree,
            private readonly string $driftedMain,
        ) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core') => $this->tree,
                str_contains($text, 'git/ref/heads/main') => $this->driftedMain,
                default => '',
            }, 'exitCode' => 0];
        }
    };

    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path))
        ->toThrow(ReleaseException::class, 'Remote main drift after recorded push for capell-app/core.');

    expect(array_filter(
        $runner->commands,
        static fn (array $command): bool => in_array('push', $command, true) || in_array('commit-tree', $command, true),
    ))->toBeEmpty();

    @unlink($path);
    @unlink($path . '.state.json');
});

it('reuses an unrecorded remote main commit when it already has the planned tree', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $main = str_repeat('c', 40);
    $tagSha = str_repeat('d', 40);
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $runner = new class($sha, $tree, $main, $tagSha) implements CommandRunner
    {
        public array $commands = [];

        private int $tagCalls = 0;

        public function __construct(
            private readonly string $sha,
            private readonly string $tree,
            private readonly string $main,
            private readonly string $tagSha,
        ) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            if (str_contains($text, 'git/ref/tags')) {
                return ++$this->tagCalls === 1
                    ? ['output' => '', 'exitCode' => 1]
                    : ['output' => $this->tagSha, 'exitCode' => 0];
            }

            if (str_contains($text, 'rev-parse -q --verify refs/tags/')
                || str_contains($text, 'ls-remote --tags')) {
                return ['output' => '', 'exitCode' => 1];
            }

            if (str_contains($text, 'gh release view')) {
                return ['output' => '', 'exitCode' => 1];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',
                str_contains($text, 'rev-parse HEAD') => $this->sha,
                str_contains($text, ':packages/core') => $this->tree,
                str_contains($text, 'rev-parse FETCH_HEAD') => $this->main,
                str_contains($text, '^{tree}') => $this->tree,
                str_contains($text, 'git/ref/heads/main') => $this->main,
                default => '',
            }, 'exitCode' => 0];
        }
    };

    putenv('GH_TOKEN=test');
    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);

    $commands = array_map(static fn (array $command): string => implode(' ', $command), $runner->commands);

    expect(array_filter($commands, static fn (string $command): bool => str_contains($command, 'commit-tree')))->toBeEmpty()
        ->and(array_filter($commands, static fn (string $command): bool => str_contains($command, ':refs/heads/main')))->toBeEmpty()
        ->and(array_filter($runner->commands, static fn (array $command): bool => ($command[0] ?? null) === PHP_BINARY))->toBeEmpty();

    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($state['packages']['capell-app/core']['split_sha'])->toBe($main)
        ->and($state['packages']['capell-app/core']['state'])->toBe('published')
        ->and($state['packages']['capell-app/core']['tag_sha'])->toBe($tagSha);

    @unlink($path);
    @unlink($path . '.state.json');
});

it('synthesises identical split commits for identical inputs', function (): void {
    $root = sys_get_temp_dir() . '/capell-deterministic-split-' . bin2hex(random_bytes(5));
    mkdir($root, 0777, true);
    $runner = new ProcessCommandRunner;
    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    $runGit = static function (array $arguments, array $environment = []) use ($runner, $root): string {
        $command = ['git', ...$arguments];
        if ($environment !== []) {
            $command = ['env'];
            foreach ($environment as $name => $value) {
                $command[] = $name . '=' . $value;
            }

            $command = [...$command, 'git', ...$arguments];
        }

        $result = $runner->run($command, $root);
        throw_unless($result['exitCode'] === 0, RuntimeException::class, $result['error'] ?? 'Git command failed.');

        return $result['output'];
    };

    $ambientDates = [
        'GIT_AUTHOR_DATE' => '2000-01-01T00:00:00Z',
        'GIT_COMMITTER_DATE' => '2000-01-01T00:00:00Z',
    ];

    try {
        $runGit(['init', '--quiet']);
        $runGit(['config', 'user.name', 'Fixture Release']);
        $runGit(['config', 'user.email', 'fixture@example.test']);
        file_put_contents($root . '/old.txt', "old\n");
        $runGit(['add', 'old.txt']);
        $parent = $runGit(['commit-tree', $runGit(['write-tree']), '-m', 'Parent']);
        file_put_contents($root . '/planned.txt', "planned\n");
        $runGit(['add', 'planned.txt']);
        $tree = $runGit(['write-tree']);
        $message = 'Release v1.0.0';
        $sourceCommit = $runGit(['commit-tree', $tree, '-p', $parent, '-m', 'Source'], [
            'GIT_AUTHOR_DATE' => '2026-03-04T05:06:07Z',
            'GIT_COMMITTER_DATE' => '2026-03-04T05:06:07Z',
        ]);
        $engine = new ReleaseEngine($root, $runner);
        $environment = new ReflectionMethod(ReleaseEngine::class, 'deterministicCommitEnvironment')
            ->invoke($engine, $sourceCommit);
        throw_unless(is_array($environment), RuntimeException::class, 'Commit environment must be an array.');
        expect($environment['GIT_AUTHOR_DATE'] ?? null)->toBe('2026-03-04T05:06:07Z')
            ->and($environment['GIT_COMMITTER_DATE'] ?? null)->toBe('2026-03-04T05:06:07Z');
        $git = new ReflectionMethod(ReleaseEngine::class, 'git');

        foreach ($ambientDates as $name => $value) {
            putenv($name . '=' . $value);
        }

        $first = $git->invoke($engine, ['commit-tree', $tree, '-p', $parent, '-m', $message], $environment);

        foreach (array_keys($ambientDates) as $name) {
            putenv($name . '=2001-01-01T00:00:00Z');
        }

        $second = $git->invoke($engine, ['commit-tree', $tree, '-p', $parent, '-m', $message], $environment);

        expect($first)->toBe($second);
    } finally {
        foreach (array_keys($ambientDates) as $name) {
            putenv($name);
        }
    }
});

it('records all main pushes before a source tag push fails', function (): void {
    $sha = str_repeat('a', 40);
    $trees = ['capell-app/core' => str_repeat('b', 40), 'capell-app/admin' => str_repeat('c', 40)];
    $plan = twoPackageReleasePlan($sha, $trees);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $secret = 'source-tag-secret-token';
    $runner = new class($sha, $trees, $secret) implements CommandRunner
    {
        public array $commands = [];

        private int $splitCalls = 0;

        private int $treeCalls = 0;

        public function __construct(private readonly string $sha, private array $trees, private readonly string $secret) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);
            if (str_contains($text, 'refs/tags/core/v1.0.0:refs/tags/core/v1.0.0')) {
                return ['output' => '', 'error' => 'Bearer ' . $this->secret, 'exitCode' => 1];
            }

            if (str_contains($text, '--format=%ct')) {
                return ['output' => '1790000000', 'exitCode' => 0];
            }

            if (str_contains($text, 'commit-tree')) {
                return ['output' => ++$this->splitCalls === 1 ? str_repeat('d', 40) : str_repeat('e', 40), 'exitCode' => 0];
            }

            if (str_contains($text, '^{tree}')) {
                return ['output' => ++$this->treeCalls === 1 ? $this->trees['capell-app/core'] : $this->trees['capell-app/admin'], 'exitCode' => 0];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core') => $this->trees['capell-app/core'],str_contains($text, ':packages/admin') => $this->trees['capell-app/admin'],default => ''
            }, 'exitCode' => str_contains($text, 'git/ref/tags') || str_contains($text, 'git/ref/heads/main') ? 1 : 0];
        }
    };
    putenv('GH_TOKEN=test');
    try {
        new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);
        expect(false)->toBeTrue();
    } catch (ReleaseException $releaseException) {
        expect($releaseException->getMessage())->not->toContain($secret);
    }

    $commands = array_map(fn (array $command): string => implode(' ', $command), $runner->commands);
    expect(array_filter($commands, fn (string $command): bool => str_contains($command, ':refs/tags/v1.0.0')))->toBeEmpty()
        ->and(array_filter($commands, fn (string $command): bool => str_contains($command, 'release create')))->toBeEmpty();
    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);
    expect(array_keys($state['packages']))->toBe(['capell-app/core', 'capell-app/admin'])
        ->and(array_column($state['packages'], 'state'))->toBe(['main_pushed', 'main_pushed']);
    @unlink($path);
    @unlink($path . '.state.json');
});

it('rejects a missing Composer manifest before remote mutation', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class($sha, $tree) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(private readonly string $sha, private readonly string $tree) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core') => $this->tree,default => ''
            }, 'exitCode' => 0];
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    $root = releaseEngineRootForPlan($plan);
    unlink($root . '/packages/core/composer.json');
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    expect(fn () => new ReleaseEngine($root, $runner)->publish($plan, $path))->toThrow(ReleaseException::class, 'Composer manifest is missing');
    expect(array_filter($runner->commands, fn (array $command): bool => in_array('push', $command, true) || ($command[0] ?? '') === 'gh'))->toBeEmpty();
    @unlink($path);
    @unlink($path . '.state.json');
});

it('checks a later mismatched tag before any main push or state write', function (): void {
    $sha = str_repeat('a', 40);
    $trees = ['capell-app/core' => str_repeat('b', 40), 'capell-app/admin' => str_repeat('c', 40)];
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    $runner = new class($sha, $trees) implements CommandRunner
    {
        public array $commands = [];

        private int $splits = 0;

        private int $splitTrees = 0;

        private int $tagRefs = 0;

        public function __construct(private readonly string $sha, private array $trees) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);
            if (str_contains($text, '--format=%ct')) {
                return ['output' => '1790000000', 'exitCode' => 0];
            }

            if (str_contains($text, 'commit-tree')) {
                return ['output' => ++$this->splits === 1 ? str_repeat('d', 40) : str_repeat('e', 40), 'exitCode' => 0];
            }

            if (str_contains($text, '^{tree}')) {
                return ['output' => ++$this->splitTrees === 1 ? $this->trees['capell-app/core'] : $this->trees['capell-app/admin'], 'exitCode' => 0];
            }

            if (str_contains($text, 'git/ref/tags')) {
                return ++$this->tagRefs === 1 ? ['output' => '', 'exitCode' => 1] : ['output' => str_repeat('f', 40), 'exitCode' => 0];
            }

            if (str_contains($text, 'git/tags/')) {
                return ['output' => str_repeat('9', 40), 'exitCode' => 0];
            }

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core') => $this->trees['capell-app/core'],str_contains($text, ':packages/admin') => $this->trees['capell-app/admin'],default => ''
            }, 'exitCode' => 0];
        }
    };
    $plan = twoPackageReleasePlan($sha, $trees);
    expect(fn () => new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path))->toThrow(ReleaseException::class, 'immutable tag');
    expect(array_filter($runner->commands, fn (array $command): bool => in_array('push', $command, true)))->toBeEmpty()->and(file_exists($path . '.state.json'))->toBeFalse();
});

it('resumes a matching tag without retired preflight state', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $split = str_repeat('c', 40);
    $runner = new class($sha, $tree, $split) implements CommandRunner
    {
        public array $commands = [];

        public function __construct(private readonly string $sha, private readonly string $tree, private readonly string $split) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;
            $text = implode(' ', $command);

            return ['output' => match (true) {
                str_contains($text, 'status') => '',str_contains($text, 'rev-parse HEAD') => $this->sha,str_contains($text, ':packages/core'),str_contains($text, '^{tree}') => $this->tree,str_contains($text, '--format=%ct') => '1790000000',str_contains($text, 'commit-tree'),str_contains($text, 'git/ref/tags'),str_contains($text, 'git/tags/') => $this->split,default => ''
            }, 'exitCode' => 0];
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    $path = tempnam(sys_get_temp_dir(), 'plan-');
    new ReleaseEngine(releaseEngineRootForPlan($plan), $runner)->publish($plan, $path);
    $commands = array_map(static fn (array $command): string => implode(' ', $command), $runner->commands);
    $state = json_decode((string) file_get_contents($path . '.state.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(array_filter($commands, static fn (string $command): bool => str_contains($command, ':refs/tags/v1.0.0')))->toBeEmpty()
        ->and(array_filter($runner->commands, static fn (array $command): bool => ($command[0] ?? null) === PHP_BINARY))->toBeEmpty()
        ->and($state['packages']['capell-app/core']['state'])->toBe('published')
        ->and($state['packages']['capell-app/core']['tag_sha'])->toBe($split);
    @unlink($path);
    @unlink($path . '.state.json');
});

it('refuses to publish a plan whose maturity contradicts the declared inventory', function (): void {
    // The gap this closes: the App's fast-release lane runs `release.php publish`
    // and `release.php verify` and never `validate`, so before this guard the
    // only caller of assertDeclaredMaturity on the real release path was a check
    // against the previous baseline. A declaration flipped after the plan was
    // generated would have cut an immutable stable tag for a beta package.
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class implements CommandRunner
    {
        public array $commands = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;

            return ['output' => '', 'exitCode' => 0];
        }
    };

    $plan = releaseEnginePlan($sha, $tree);
    $root = releaseEngineRootForPlan($plan);
    $definitionsPath = $root . '/config/release-packages.json';
    $definitions = json_decode((string) file_get_contents($definitionsPath), true, 512, JSON_THROW_ON_ERROR);
    $definitions[0]['maturity'] = 'beta';
    file_put_contents($definitionsPath, json_encode($definitions, JSON_THROW_ON_ERROR));

    putenv('GH_TOKEN=test-token');

    expect(fn () => new ReleaseEngine($root, $runner)->publish($plan, tempnam(sys_get_temp_dir(), 'plan-')))
        ->toThrow(
            ReleaseException::class,
            'Package capell-app/core declares maturity beta in config/release-packages.json but the plan resolves stable.',
        );

    // The refusal must land before any remote work: a tag pushed and then
    // rejected is not a refusal, it is a wrong release with an error after it.
    expect($runner->commands)->toBeEmpty();
});

it('refuses to publish a plan whose split repository differs from the declared inventory', function (): void {
    // A plan edited or regenerated before publish can name another repository
    // for a package. publish() pushes the split and an immutable tag to
    // split_repository, so the destination must be the one config/release-packages.json
    // declares for that package, and the refusal must land before any remote work.
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class implements CommandRunner
    {
        public array $commands = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;

            return ['output' => '', 'exitCode' => 0];
        }
    };

    $plan = releaseEnginePlan($sha, $tree);
    $root = releaseEngineRootForPlan($plan);
    // Keep the plan internally consistent: validate() already catches a package
    // that disagrees with its own ledger, so only the definitions on disk can
    // expose this one.
    $plan['packages'][0]['split_repository'] = 'someone-else/core';
    $plan['ledger'][0]['repository'] = 'someone-else/core';
    $plan['inventory'][0]['repository'] = 'someone-else/core';

    putenv('GH_TOKEN=test-token');

    expect(fn () => new ReleaseEngine($root, $runner)->publish($plan, tempnam(sys_get_temp_dir(), 'plan-')))
        ->toThrow(
            ReleaseException::class,
            'Package capell-app/core would be pushed to someone-else/core but config/release-packages.json declares capell-app/core.',
        );

    expect($runner->commands)->toBeEmpty();
});

it('refuses to verify a plan whose split repository differs from the declared inventory', function (): void {
    // verify() reads the tag it is told to trust from split_repository, so a plan pointing at
    // another repository would vouch for a release that was never published there.
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class implements CommandRunner
    {
        public array $commands = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;

            return ['output' => '', 'exitCode' => 0];
        }
    };

    $plan = releaseEnginePlan($sha, $tree);
    $root = releaseEngineRootForPlan($plan);
    $plan['packages'][0]['split_repository'] = 'someone-else/core';
    $plan['ledger'][0]['repository'] = 'someone-else/core';
    $plan['inventory'][0]['repository'] = 'someone-else/core';

    expect(fn () => new ReleaseEngine($root, $runner)->verify($plan, tempnam(sys_get_temp_dir(), 'plan-')))
        ->toThrow(
            ReleaseException::class,
            'Package capell-app/core would be pushed to someone-else/core but config/release-packages.json declares capell-app/core.',
        );

    expect($runner->commands)->toBeEmpty();
});

it('refuses to move an aggregate tag that already points at another commit', function (): void {
    $sha = str_repeat('a', 40);
    $tree = str_repeat('b', 40);
    $runner = new class implements CommandRunner
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function run(array $command, ?string $workingDirectory = null): array
        {
            $this->commands[] = $command;

            return ['output' => in_array('ls-remote', $command, true) ? str_repeat('c', 40) . "\trefs/tags/v1.0.0" : '', 'exitCode' => 0];
        }
    };
    $plan = releaseEnginePlan($sha, $tree);
    $engine = new ReleaseEngine(releaseEngineRootForPlan($plan), $runner);

    expect(fn (): ?string => $engine->publishAggregateTag($plan))
        ->toThrow(ReleaseException::class, 'Existing aggregate tag v1.0.0 does not match the planned source commit.')
        ->and(array_filter($runner->commands, fn (array $command): bool => in_array('push', $command, true)))->toBeEmpty();
});

it('publishes an empty split remote without transferring obsolete package history', function (): void {
    $result = (new ProcessCommandRunner)->run([
        PHP_BINARY,
        dirname(__DIR__) . '/fixtures/empty-split-publication.php',
    ]);

    expect($result['exitCode'])->toBe(0, $result['error'] ?? '')
        ->and($result['output'])->toContain('PASS commits=1 parents=0')
        ->toContain('deterministic=yes main+tag=pushed');
});

it('raises only lockstep sibling constraints in the require section', function (): void {
    $contents = json_encode([
        'name' => 'capell-app/admin',
        'require' => ['php' => '^8.4', 'capell-app/core' => '^1.0', 'capell-app/external' => '^1.0'],
        'require-dev' => ['capell-app/core' => '^1.0'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $raised = json_decode(LockstepFloor::raise($contents, ['capell-app/core', 'capell-app/admin'], '1.4.2'), true, 512, JSON_THROW_ON_ERROR);

    expect($raised['require'])->toBe(['php' => '^8.4', 'capell-app/core' => '^1.4', 'capell-app/external' => '^1.0'])
        ->and($raised['require-dev'])->toBe(['capell-app/core' => '^1.0'])
        ->and(LockstepFloor::raise($contents, ['capell-app/core'], '1.0.0'))->toBe($contents);
});

it('raises floors from the command line and then validates the plan', function (): void {
    $root = sys_get_temp_dir() . '/capell-release-' . bin2hex(random_bytes(5));
    mkdir($root . '/config', 0777, true);
    foreach (['core' => [], 'admin' => ['capell-app/core' => '^1.0']] as $path => $requires) {
        mkdir($root . '/packages/' . $path, 0777, true);
        file_put_contents($root . '/packages/' . $path . '/composer.json', json_encode(['name' => 'capell-app/' . $path, 'require' => $requires], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    file_put_contents($root . '/config/release-packages.json', json_encode(array_map(fn (string $path): array => ['name' => 'capell-app/' . $path, 'path' => 'packages/' . $path, 'repository' => 'capell-app/' . $path, 'maturity' => 'stable'], ['core', 'admin']), JSON_THROW_ON_ERROR));
    $git = static function (string ...$arguments) use ($root): string {
        $result = (new ProcessCommandRunner)->run(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.test', ...$arguments], $root);
        expect($result['exitCode'])->toBe(0, implode(' ', $arguments) . ': ' . ($result['error'] ?? ''));

        return $result['output'];
    };
    $release = static fn (string ...$arguments): array => (new ProcessCommandRunner)->run([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/release.php', ...$arguments], $root);
    putenv('CAPELL_RELEASE_SOURCE_ROOT=' . $root);

    try {
        $git('init', '-q', '-b', 'main');
        $git('remote', 'add', 'origin', 'git@example.test:capell/core.git');
        $git('add', '.');
        $git('commit', '-q', '-m', 'baseline');
        $plan = $release('plan', '--baseline-version=1.0.0');
        expect($plan['exitCode'])->toBe(0, $plan['error'] ?? '');
        file_put_contents($root . '/../baseline-' . basename($root) . '.json', $plan['output']);
        $baselinePath = $root . '/../baseline-' . basename($root) . '.json';

        file_put_contents($root . '/packages/core/extra.txt', 'change');
        $git('add', '.');
        $git('commit', '-q', '-m', 'change');
        $stale = $release('plan', '--from=' . $baselinePath, '--bump=capell-app/core=minor');
        expect($stale['exitCode'])->toBe(1)->and($stale['error'] ?? '')->toContain('must use ^1.1.');

        $raised = $release('raise-floors', '1.1.0');
        expect($raised['exitCode'])->toBe(0)->and($raised['output'])->toBe('packages/admin/composer.json');
        $git('add', '.');
        $git('commit', '-q', '-m', 'raise floors');
        $fresh = $release('plan', '--from=' . $baselinePath, '--bump=capell-app/core=minor');
        expect($fresh['exitCode'])->toBe(0, $fresh['error'] ?? '');
        $planPath = $root . '/../minor-' . basename($root) . '.json';
        file_put_contents($planPath, $fresh['output']);

        $valid = $release('validate', $planPath);
        expect($valid['exitCode'])->toBe(0, $valid['error'] ?? '')->and($valid['output'])->toContain('Plan is valid.');
    } finally {
        putenv('CAPELL_RELEASE_SOURCE_ROOT');
    }
});

it('refuses every publication path whose planned split trees carry a stale lockstep floor', function (string $constraint, bool $accepted): void {
    $runner = new readonly class($constraint) implements CommandRunner
    {
        public function __construct(private string $constraint) {}

        public function run(array $command, ?string $workingDirectory = null): array
        {
            return ['output' => json_encode(['name' => 'capell-app/admin', 'require' => ['capell-app/core' => $this->constraint, 'php' => '^8.4']], JSON_THROW_ON_ERROR), 'exitCode' => 0];
        }
    };
    $plan = [
        'inventory' => [['name' => 'capell-app/core'], ['name' => 'capell-app/admin']],
        'packages' => [['name' => 'capell-app/admin', 'subtree_hash' => str_repeat('a', 40), 'proposed_version' => '1.3.1']],
    ];
    $engine = new ReleaseEngine(sys_get_temp_dir(), $runner);

    if ($accepted) {
        $engine->assertPlanFloors($plan);
        expect(true)->toBeTrue();

        return;
    }

    expect(fn () => $engine->assertPlanFloors($plan))
        ->toThrow(ReleaseException::class, 'Lockstep foundation dependency capell-app/admin->capell-app/core must use ^1.3.');
})->with([
    'raised floor' => ['^1.3', true],
    'patch floor in the release minor' => ['^1.3.0', true],
    'patch floor at the release' => ['^1.3.1', true],
    'patch floor newer than the release' => ['^1.3.2', false],
    'patch floor in an older minor' => ['^1.2.9', false],
    'baseline floor' => ['^1.0', false],
    'older minor' => ['^1.2', false],
    'exact pin' => ['1.3.1', false],
]);

it('keeps a sibling patch floor that is still valid for the release and raises one from an older minor', function (): void {
    $contents = json_encode([
        'name' => 'capell-app/marketplace',
        'require' => ['capell-app/admin' => '^1.4.1', 'capell-app/core' => '^1.3.5'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $raised = json_decode(LockstepFloor::raise($contents, ['capell-app/core', 'capell-app/admin'], '1.4.2'), true, 512, JSON_THROW_ON_ERROR);

    expect($raised['require'])->toBe(['capell-app/admin' => '^1.4.1', 'capell-app/core' => '^1.4']);
});

it('raises the oldest sibling a package still refuses, and leaves every other refusal alone', function (): void {
    $contents = json_encode([
        'name' => 'capell-app/core',
        'require' => ['php' => '^8.4'],
        'conflict' => ['capell-app/admin' => '<1.0.100', 'capell-app/installer' => '*', 'capell-app/navigation' => '<=1.0.64'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $names = ['capell-app/core', 'capell-app/admin'];

    expect(LockstepFloor::raise($contents, $names, '1.0.101'))->toBe($contents)
        ->and(json_decode(LockstepFloor::raise($contents, $names, '1.1.0'), true, 512, JSON_THROW_ON_ERROR)['conflict'])
        ->toBe(['capell-app/admin' => '<1.1', 'capell-app/installer' => '*', 'capell-app/navigation' => '<=1.0.64']);
});

it('refuses a release whose refused siblings do not fit its version', function (string $refused, string $version, bool $accepted): void {
    $check = function () use ($refused, $version): void {
        LockstepFloor::assertManifest(['conflict' => ['capell-app/admin' => $refused]], 'capell-app/core', ['capell-app/core', 'capell-app/admin'], $version);
    };

    $accepted
        ? expect($check)->not->toThrow(ReleaseException::class)
        : expect($check)->toThrow(ReleaseException::class, 'Lockstep foundation conflict capell-app/core->capell-app/admin');
})->with([
    'the release itself is the oldest allowed' => ['<1.0.100', '1.0.100', true],
    'a later patch release' => ['<1.0.100', '1.0.101', true],
    'the sibling released beside it would be refused' => ['<1.0.101', '1.0.100', false],
    'a minor release still allows the older minor' => ['<1.0.100', '1.1.0', false],
    'a raised rule in a minor release' => ['<1.1', '1.1.0', true],
]);
