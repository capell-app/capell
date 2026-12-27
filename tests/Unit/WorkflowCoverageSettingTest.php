<?php

declare(strict_types=1);

/**
 * setup-php leaves coverage as the runner has it when a step does not say. So each step says it: none, or a
 * driver with a comment that names what reads the coverage.
 *
 * @return list<string> the lines of steps that do not
 */
function setupPhpStepsWithoutCoverageSetting(string $workflow): array
{
    $lines = explode("\n", $workflow);
    $faults = [];

    foreach ($lines as $index => $line) {
        if (preg_match('/^(\s*)(-\s+)?uses:\s*[\'"]?shivammathur\/setup-php@/', $line, $match) !== 1) {
            continue;
        }

        $indent = strlen($match[1]) + strlen($match[2] ?? '');
        $setting = null;

        foreach (array_slice($lines, $index + 1) as $next) {
            if (trim($next) !== '' && strlen($next) - strlen(ltrim($next)) < $indent) {
                break;
            }

            if (preg_match('/^\s+coverage:\s*(.+)$/', $next, $value) === 1) {
                $setting = trim($value[1]);
            }
        }

        if ($setting === null || preg_match('/^([\'"]?)none\1(\s+#.*)?$|^\S+\s+#\s*\S/', $setting) !== 1) {
            $faults[] = sprintf('line %d: %s', $index + 1, $setting ?? 'no coverage setting');
        }
    }

    return $faults;
}

it('says in every setup-php step whether coverage is on, and why', function (): void {
    $faults = [];

    foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [] as $path) {
        $stepFaults = setupPhpStepsWithoutCoverageSetting((string) file_get_contents($path));

        if ($stepFaults !== []) {
            $faults[basename($path)] = $stepFaults;
        }
    }

    expect($faults)->toBe([]);
});

it('finds a step without the setting or without a reason', function (string $setting, int $faults): void {
    $workflow = <<<YAML
        jobs:
          tests:
            steps:
              - name: Setup PHP
                uses: shivammathur/setup-php@v2
                with:
                  php-version: '8.4'
                  {$setting}
              - name: The next step
                uses: another/action@v1
                with:
                  coverage: none
        YAML;

    expect(setupPhpStepsWithoutCoverageSetting($workflow))->toHaveCount($faults);
})->with([
    'off' => ['coverage: none', 0],
    'on, with a reason' => ['coverage: pcov # The report below reads it.', 0],
    'on, without a reason' => ['coverage: pcov', 1],
    'not said' => ['tools: composer:v2', 1],
]);
