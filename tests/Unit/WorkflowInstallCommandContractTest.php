<?php

declare(strict_types=1);

// The release smokes do not run on pull requests, so a capell:install line that passes a
// removed option, or an unattended one with no administrator, would only fail at release time.

const WORKFLOW_INSTALL_OPTIONS = [
    'site-type', 'packages', 'theme', 'site-name', 'url', 'admin-email', 'demo', 'force', 'plan', 'panel',
    'no-interaction', 'no-ansi', 'verbose', 'quiet',
];

/**
 * Each capell:install command in a workflow, joined across line continuations. A command in the
 * else branch of a `capell:install --help` check installs the previous release, which still
 * takes its older options, so it is left out.
 *
 * @return list<string>
 */
function workflowInstallCommands(string $workflow): array
{
    $lines = preg_split('/\R/', $workflow) ?: [];
    $commands = [];

    foreach ($lines as $index => $line) {
        if (! str_contains($line, 'capell:install')) {
            continue;
        }

        if (str_contains($line, 'capell:install --help')) {
            continue;
        }

        $previous = trim($lines[$index - 1] ?? '');
        $guard = implode("\n", array_slice($lines, max(0, $index - 4), 4));
        if ($previous === 'else' && str_contains($guard, 'capell:install --help')) {
            continue;
        }

        $command = $line;
        for ($next = $index; str_ends_with(rtrim($lines[$next] ?? ''), '\\') && isset($lines[$next + 1]); $next++) {
            $command .= ' ' . trim($lines[$next + 1]);
        }

        $commands[] = trim(substr($command, (int) strpos($command, 'capell:install')));
    }

    return $commands;
}

/** @return list<string> */
function workflowInstallViolations(string $workflow): array
{
    $violations = [];

    foreach (workflowInstallCommands($workflow) as $command) {
        preg_match_all('/(?<![\w-])--([a-z][a-z-]*)/', $command, $matches);

        foreach (array_diff($matches[1], WORKFLOW_INSTALL_OPTIONS) as $option) {
            $violations[] = sprintf('%s passes removed option --%s', $command, $option);
        }

        if (in_array('no-interaction', $matches[1], true) && ! in_array('admin-email', $matches[1], true) && ! in_array('plan', $matches[1], true)) {
            $violations[] = sprintf('%s runs unattended without --admin-email', $command);
        }
    }

    return $violations;
}

it('runs capell:install in every workflow with the kept options and an administrator', function (): void {
    $violations = [];

    foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [] as $path) {
        foreach (workflowInstallViolations((string) file_get_contents($path)) as $violation) {
            $violations[] = basename($path) . ': ' . $violation;
        }
    }

    expect($violations)->toBe([]);
});

it('reports an unattended install without --admin-email and a removed option', function (): void {
    $workflow = <<<'YAML'
          php artisan capell:install --no-interaction --url=http://127.0.0.1:8000
          php artisan capell:install --no-interaction --url=http://127.0.0.1:8000 \
            --admin-email=a@example.test --clear-cache
          if php artisan capell:install --help | grep -q -- '--admin-email'; then
            php artisan capell:install --no-interaction --admin-email=b@example.test
          else
            php artisan capell:install --no-interaction --email=b@example.test --password=secret
          fi
        YAML;

    expect(workflowInstallViolations($workflow))->toBe([
        'capell:install --no-interaction --url=http://127.0.0.1:8000 runs unattended without --admin-email',
        'capell:install --no-interaction --url=http://127.0.0.1:8000 \ --admin-email=a@example.test --clear-cache passes removed option --clear-cache',
    ]);
});
