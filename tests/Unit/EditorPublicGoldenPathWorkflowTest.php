<?php

declare(strict_types=1);

use Capell\Core\Support\Security\PublicOutputLeakPolicy;
use Capell\Tests\Support\CommandFixture;
use Capell\Tests\Support\WorkflowConditionEvaluator;
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

it('runs the editor journey on tags, nightly on main, on request and before an editor change merges, and retains bounded failure evidence', function (): void {
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/workflows/editor-public-golden-path.yml');
    expect(array_keys($workflow['on']))->toEqualCanonicalizing(['pull_request', 'push', 'schedule', 'workflow_call', 'workflow_dispatch'])
        ->and($workflow['on']['pull_request']['paths'])->toContain('packages/core/**', 'packages/admin/**', 'packages/frontend/**', 'tests/Browser/**')
        ->and($workflow['on']['push'])->toBe(['tags' => ['*']])
        ->and($workflow['on']['schedule'])->toHaveCount(1)
        // Every night, not on chosen days.
        ->and($workflow['on']['schedule'][0]['cron'])->toMatch('/^\d+ \d+ \* \* \*$/');
    $job = $workflow['jobs']['editor-public-golden-path'];
    // A condition could skip the nightly run, and a skipped run reads as a green one. The only
    // one allowed leaves out pull requests that cannot read the companion packages.
    $runs = static fn (string $event, string $source = '', string $actor = 'octocat'): bool => new WorkflowConditionEvaluator([
        'github.event_name' => $event,
        'github.repository' => 'capell-app/capell',
        'github.event.pull_request.head.repo.full_name' => $source,
        'github.actor' => $actor,
    ])->evaluate($job['if']);
    foreach (['push', 'schedule', 'workflow_call', 'workflow_dispatch'] as $event) {
        expect($runs($event))->toBeTrue($event);
    }

    expect($runs('pull_request', 'capell-app/capell'))->toBeTrue()
        ->and($runs('pull_request', 'octocat/capell'))->toBeFalse()
        ->and($runs('pull_request', 'capell-app/capell', 'dependabot[bot]'))->toBeFalse();
    expect($job['defaults']['run']['working-directory'])->toBe('repositories/capell');

    $checkouts = array_values(array_filter($job['steps'], static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@')));
    foreach ($checkouts as $checkout) {
        expect($checkout['with']['persist-credentials'])->toBeFalse();
    }

    expect(array_column(array_column($checkouts, 'with'), 'repository'))->toContain('capell-app/capell-packages', 'capell-app/capell-screenshot-tools');
    $uploads = array_values(array_filter($job['steps'], static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@')));
    expect($uploads)->toHaveCount(1)
        ->and($uploads[0]['if'])->toBe('failure()')
        ->and($uploads[0]['with']['retention-days'])->toBeBetween(1, 14)
        ->and($uploads[0]['with']['path'])->toBe('${{ runner.temp }}/editor-public-golden-path');
});

it('allows the same public attributes in the journey as the public output policy does', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__) . '/Browser/support/public-output.js');
    $listed = static function (string $constant) use ($source): array {
        expect(preg_match('/const ' . $constant . ' = (?:new Set\()?\[(.*?)\]/s', $source, $list))->toBe(1);
        preg_match_all("/'([^']+)'/", $list[1], $names);

        return $names[1];
    };
    $policy = new PublicOutputLeakPolicy;

    expect($listed('ALLOWED_CAPELL_ATTRIBUTES'))->toEqualCanonicalizing($policy->allowedCapellRuntimeAttributes())
        ->and($listed('ALLOWED_CAPELL_ATTRIBUTE_PREFIXES'))->toEqualCanonicalizing($policy->allowedCapellRuntimeAttributePrefixes());
});

it('prepares an isolated cache-enabled consumer and dispatches the public lifecycle journey', function (): void {
    $fixture = goldenPathCommandFixture();
    $fixture->fake('composer', <<<'PHP'
        if ($argv[1] === 'create-project') {
            $root = $argv[count($argv) - 2];
            foreach (['database', 'public', 'storage/logs'] as $path) { mkdir($root . '/' . $path, 0755, true); }
            file_put_contents($root . '/.env.example', 'APP_NAME=Consumer');
            file_put_contents($root . '/vite.config.js', 'export default {}');
        }
        PHP);
    $fixture->fake('php', 'if (in_array("--version", $argv, true)) { echo "Laravel Framework 13.0.0"; }');
    $fixture->files->write('node_modules/.bin/playwright', '#!' . PHP_BINARY . ' -n' . <<<'PHP_WRAP'

    <?php
    file_put_contents(getenv('CAPELL_GOLDEN_PATH_ARTIFACT_DIR') . '/journeys.jsonl', json_encode([
        'arguments' => array_slice($argv, 1), 'url' => getenv('CAPELL_GOLDEN_PATH_URL'),
    ], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND);
    PHP_WRAP);
    chmod($fixture->files->root . '/node_modules/.bin/playwright', 0755);
    try {
        $process = runGoldenPathFixture($fixture);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $consumer = $fixture->files->root . '/consumer';
        $environment = Dotenv::parse((string) file_get_contents($consumer . '/.env'));
        expect($environment)->toMatchArray([
            'APP_DEBUG' => 'false', 'CAPELL_HTML_CACHE' => 'true',
            'CAPELL_HTML_CACHE_ORIGIN_SWR' => 'false', 'CAPELL_HTML_CACHE_INVALIDATION_MODE' => 'instant',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $consumer . '/database/database.sqlite',
        ]);
        $journeys = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($fixture->files->root . '/evidence/journeys.jsonl', FILE_IGNORE_NEW_LINES) ?: [],
        );
        expect($journeys)->toHaveCount(6);
        foreach (['tests/Browser/editor-public-golden-path', 'tests/Browser/admin-phone-width', 'packages/admin/tests/Browser/rich-editor-stored-html', 'packages/admin/tests/Browser/changes-without-typing', 'packages/admin/tests/Browser/signed-out-form', 'packages/frontend/tests/Browser/default-demo-smoke'] as $index => $spec) {
            expect($journeys[$index]['url'])->toBe('http://127.0.0.1:8765')
                ->and($journeys[$index]['arguments'])->toContain($fixture->files->root . '/' . $spec . '.spec.js', '--project=chromium', '--output=' . $consumer . '/playwright-output/' . basename($spec));
        }

        $repositories = array_values(array_filter($fixture->calls('composer'), static fn (array $call): bool => ($call['arguments'][0] ?? '') === 'config' && ($call['arguments'][2] ?? '') === '--json'));
        // Content Sections and Block Library are part of Layout Builder now; the Packages checkout no longer has them.
        expect(array_map(static fn (array $repository): string => $repository['arguments'][1], $repositories))->toBe([
            'repositories.capell-core', 'repositories.capell-admin', 'repositories.capell-frontend', 'repositories.capell-marketplace',
            'repositories.capell-discovery-foundation', 'repositories.capell-html-cache', 'repositories.capell-layout-builder', 'repositories.capell-navigation',
        ]);
        foreach ($repositories as $repository) {
            $definition = json_decode($repository['arguments'][3], true, flags: JSON_THROW_ON_ERROR);
            expect($definition['type'])->toBe('path')->and($definition['options']['symlink'])->toBeTrue()
                ->and(is_dir($definition['url']))->toBeTrue();
        }

        $calls = array_column($fixture->calls('php'), 'arguments');
        expect($calls)->toContain(['artisan', 'migrate', '--force', '--ansi'], ['artisan', 'filament:assets', '--ansi']);
    } finally {
        $fixture->close();
    }
});

it('runs on another setup only what that setup is about, and refuses one it does not know', function (string $variant, int $exitCode, array $specs, string $browser): void {
    $fixture = goldenPathCommandFixture();
    $fixture->fake('composer', <<<'PHP'
        if ($argv[1] === 'create-project') {
            $root = $argv[count($argv) - 2];
            foreach (['database', 'public', 'storage/logs'] as $path) { mkdir($root . '/' . $path, 0755, true); }
            file_put_contents($root . '/.env.example', 'APP_NAME=Consumer');
            file_put_contents($root . '/vite.config.js', 'export default {}');
        }
        PHP);
    $fixture->fake('php', 'if (in_array("--version", $argv, true)) { echo "Laravel Framework 13.0.0"; }');
    $fixture->files->write('node_modules/.bin/playwright', "#!/usr/bin/env bash\necho \"journey: \$*\"\n");
    chmod($fixture->files->root . '/node_modules/.bin/playwright', 0755);

    try {
        $process = runGoldenPathFixture($fixture, ['CAPELL_GOLDEN_PATH_VARIANT' => $variant]);
        preg_match_all('#journey: test \S+/(\S+)\.spec\.js .*--project=(\S+)#m', $process->getOutput(), $journeys);

        expect($process->getExitCode())->toBe($exitCode, $process->getErrorOutput())
            ->and($journeys[1])->toBe($specs, $process->getOutput())
            ->and(array_unique($journeys[2]))->toBe($specs === [] ? [] : [$browser]);
    } finally {
        $fixture->close();
    }
})->with([
    'Firefox' => ['firefox', 0, ['editor-public-golden-path'], 'firefox'],
    'WebKit' => ['webkit', 0, ['editor-public-golden-path'], 'webkit'],
    'axe' => ['accessibility', 0, ['accessibility'], 'chromium'],
    'a misspelt one' => ['fire-fox', 2, [], ''],
    // The command line of the test runner has no 256 MB limit, so the setup would prove nothing.
    'small memory without the limit' => ['small-memory', 2, [], ''],
]);

it('runs every journey and names the ones that failed', function (): void {
    $fixture = goldenPathCommandFixture();
    $fixture->fake('composer', <<<'PHP'
        if ($argv[1] === 'create-project') {
            $root = $argv[count($argv) - 2];
            foreach (['database', 'public', 'storage/logs'] as $path) { mkdir($root . '/' . $path, 0755, true); }
            file_put_contents($root . '/.env.example', 'APP_NAME=Consumer');
            file_put_contents($root . '/vite.config.js', 'export default {}');
        }
        PHP);
    $fixture->fake('php', 'if (in_array("--version", $argv, true)) { echo "Laravel Framework 13.0.0"; }');
    $fixture->files->write('node_modules/.bin/playwright', "#!/usr/bin/env bash\n[[ \"$*\" != *editor-public-golden-path.spec.js* ]]\n");
    chmod($fixture->files->root . '/node_modules/.bin/playwright', 0755);

    try {
        $process = runGoldenPathFixture($fixture);
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('Journey failed: editor-public-golden-path')->not->toContain('Journey failed: admin-phone-width')
            ->and($process->getOutput())->toContain('Journey passed: admin-phone-width');
    } finally {
        $fixture->close();
    }
});

it('looks only for names the admin still uses', function (): void {
    $root = dirname(__DIR__, 2);
    $words = [];

    // "Sign out" is Filament's own.
    foreach ([...(glob($root . '/packages/admin/resources/lang/en/*.php') ?: []), ...(glob($root . '/vendor/filament/filament/resources/lang/en/{,*/,*/*/}*.php', GLOB_BRACE) ?: [])] as $file) {
        $texts = require $file;
        array_walk_recursive($texts, function (mixed $text) use (&$words): void {
            $words[] = $text;
        });
    }

    preg_match_all("/(?:\\bname: |getByLabel\(|getByText\()'([^']+)'/", (string) file_get_contents($root . '/tests/Browser/editor-public-golden-path.spec.js'), $names);

    // A button that is renamed stops the journey, which runs only at night and on a release.
    expect($names[1])->toContain('Publish')
        ->and(array_values(array_diff(array_unique($names[1]), $words)))->toBe([]);
});

it('rejects a dirty source or mismatching companion revision before creating a consumer', function (string $condition, string $message): void {
    $fixture = goldenPathCommandFixture();
    if ($condition === 'dirty') {
        $fixture->fake('git', 'echo in_array("status", $argv, true) ? "M tracked.php" : str_repeat("a", 40);');
    }

    try {
        $process = runGoldenPathFixture($fixture, $condition === 'mismatch' ? ['CAPELL_PACKAGES_HEAD' => 'different-source'] : []);
        expect($process->getExitCode())->toBe(2)
            ->and($process->getErrorOutput())->toContain($message)
            ->and($fixture->calls('composer'))->toBe([]);
    } finally {
        $fixture->close();
    }
})->with([
    'dirty' => ['dirty', 'requires a clean tracked Capell checkout'],
    'mismatch' => ['mismatch', 'must match the checked-out companion source'],
]);

it('executes the redaction and anonymous-output behavioural contracts', function (): void {
    if (! is_dir(dirname(__DIR__, 2) . '/node_modules/@playwright/test')) {
        $this->markTestSkipped('The browser test dependencies are not installed; run npm ci to execute the public-output contracts.');
    }

    $process = new Process(['node', '--test', 'tests/Browser/support/public-output.test.js'], dirname(__DIR__, 2));
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);

    expect($process->run())->toBe(0, $process->getOutput() . $process->getErrorOutput());
});

it('redacts backend credentials before writing retained failure evidence', function (): void {
    $fixture = new CommandFixture;
    $fixture->files->write('backend.log', 'email=owner@example.test password=private-value Bearer secret-bearer');
    try {
        $process = $fixture->run(['node', dirname(__DIR__, 2) . '/tests/Browser/support/redact-log.js', $fixture->files->root . '/evidence/backend-redacted.log', $fixture->files->root . '/backend.log'], [
            'CAPELL_DIAGNOSTIC_SECRETS' => '["owner@example.test", "private-value", "secret-bearer"]',
        ]);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(file_get_contents($fixture->files->root . '/evidence/backend-redacted.log'))->toContain('[redacted]')
            ->not->toContain('owner@example.test')->not->toContain('private-value')->not->toContain('secret-bearer');
    } finally {
        $fixture->close();
    }
});

function goldenPathCommandFixture(): CommandFixture
{
    $fixture = new CommandFixture;
    $fixture->files->copy('scripts/run-editor-public-golden-path.sh');
    $fixture->files->copy('tests/fixtures/editor-public-golden-path.json');
    foreach (['redact-log.js', 'failure-evidence.js', 'public-output.js'] as $file) {
        $fixture->files->copy('tests/Browser/support/' . $file);
    }

    $fixture->files->copy('package.json');
    $fixture->fake('git', 'if (in_array("rev-parse", $argv, true)) { echo str_repeat("a", 40); }');
    foreach (['core', 'admin', 'frontend', 'marketplace'] as $package) {
        $fixture->files->write('packages/' . $package . '/composer.json', '{}');
    }

    foreach (['discovery-foundation', 'html-cache', 'layout-builder', 'navigation'] as $package) {
        $fixture->files->write('companion/packages/' . $package . '/composer.json', '{}');
    }

    $fixture->files->write('node_modules/.bin/playwright', '#!/usr/bin/env bash');
    chmod($fixture->files->root . '/node_modules/.bin/playwright', 0755);

    return $fixture;
}

/** @param array<string, string> $environment */
function runGoldenPathFixture(CommandFixture $fixture, array $environment = []): Process
{
    return $fixture->run(['bash', 'scripts/run-editor-public-golden-path.sh'], array_replace([
        'CAPELL_CHECKOUT' => $fixture->files->root,
        'CAPELL_PACKAGES_ROOT' => $fixture->files->root . '/companion',
        'CAPELL_GOLDEN_PATH_CONSUMER_ROOT' => $fixture->files->root . '/consumer',
        'CAPELL_GOLDEN_PATH_ARTIFACT_DIR' => $fixture->files->root . '/evidence',
        'CAPELL_GOLDEN_PATH_REQUIRE_CLEAN' => 'true',
        'CAPELL_PACKAGES_HEAD' => '',
    ], $environment));
}
