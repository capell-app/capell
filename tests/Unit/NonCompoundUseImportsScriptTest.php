<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/** @return array{int|null, string} */
function runNonCompoundUseCheck(string ...$arguments): array
{
    $process = new Process([PHP_BINARY, 'scripts/check-non-compound-use-imports.php', ...$arguments], dirname(__DIR__, 2));
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);
    $process->run();

    return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
}

/** @return array{string, string} the fixture path and PHP's lint output for it */
function nonCompoundUseFixture(string $source): array
{
    $path = sys_get_temp_dir() . '/capell-non-compound-use-' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($path, $source);

    $lint = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-l', $path]);
    $lint->setTimeout(300);
    $lint->run();

    return [$path, $lint->getOutput() . $lint->getErrorOutput()];
}

it('fails on a global-namespace use Override import that makes PHP warn and PHPUnit fail the run', function (): void {
    // Bug caught: `use Override;` in two namespace-less test files raised a compile warning, and
    // failOnWarning failed the merge-queue run with every test passing (capell#1639).
    [$path, $lint] = nonCompoundUseFixture("<?php\n\ndeclare(strict_types=1);\n\nuse Override;\nuse Illuminate\\Support\\Str;\n\nit('x', fn () => null);\n");

    try {
        [$exitCode, $output] = runNonCompoundUseCheck($path);
    } finally {
        unlink($path);
    }

    expect($lint)->toContain("The use statement with non-compound name 'Override' has no effect")
        ->and($exitCode)->toBe(1)
        ->and($output)->toContain($path . ':5')
        ->and($output)->not->toContain($path . ':6');
});

it('accepts namespaced imports, trait uses and closure uses', function (): void {
    $sources = [
        "<?php\nnamespace App;\n\nuse Override;\n",
        "<?php\n\nnew class {\n    use Countable;\n};\n\$f = function () use (\$x) {};\n",
    ];

    foreach ($sources as $source) {
        [$path] = nonCompoundUseFixture($source);

        try {
            [$exitCode, $output] = runNonCompoundUseCheck($path);
        } finally {
            unlink($path);
        }

        expect($exitCode)->toBe(0, $output);
    }
});

it('finds no non-compound global imports in the tracked tree', function (): void {
    [$exitCode, $output] = runNonCompoundUseCheck();

    expect($exitCode)->toBe(0, $output);
});
