<?php

declare(strict_types=1);

use Capell\Tests\Support\CommandFixture;
use Symfony\Component\Process\Process;

function runPhpSyntaxFormattingProcess(array $command): Process
{
    $process = new Process($command, dirname(__DIR__, 2));
    // Hang ceiling only: a busy host must slow this down, never fail it.
    $process->setTimeout(300);
    $process->run();

    return $process;
}

function writePhpSyntaxFixture(string $body): string
{
    $path = sys_get_temp_dir() . '/capell-php-syntax-' . bin2hex(random_bytes(6)) . '.php';
    file_put_contents($path, "<?php\n\ndeclare(strict_types=1);\n\nfinal class PhpSyntaxFixture\n{\n    public function run(): int\n    {\n        return {$body};\n    }\n}\n");

    return $path;
}

it('fails the lint:changed syntax step on the parse error the formatter chain once produced', function (): void {
    $path = writePhpSyntaxFixture('new ArrayObject->count()');

    $process = runPhpSyntaxFormattingProcess(['scripts/check-php-syntax.sh', $path]);
    unlink($path);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('PHP syntax error after formatting: ' . $path);
});

it('keeps parenthesised and PHP 8.4 new-expression method calls parseable through Pint', function (string $body): void {
    $path = writePhpSyntaxFixture($body);

    $pint = runPhpSyntaxFormattingProcess([PHP_BINARY, 'vendor/bin/pint', '--config', 'pint.json', $path]);
    $syntax = runPhpSyntaxFormattingProcess(['scripts/check-php-syntax.sh', $path]);
    $formatted = (string) file_get_contents($path);
    unlink($path);

    expect($pint->getExitCode())->toBe(0)
        ->and($syntax->getExitCode())->toBe(0, $syntax->getErrorOutput() . $formatted)
        ->and($formatted)->not->toContain('new ArrayObject->');
})->with([
    'parenthesised without braces' => ['(new ArrayObject)->count()'],
    'parenthesised with braces' => ['(new ArrayObject())->count()'],
    'PHP 8.4 unparenthesised' => ['new ArrayObject()->count()'],
]);

it('stops lint:changed when the formatter leaves a changed PHP file that no longer parses', function (string $formatted, bool $parses): void {
    $fixture = new CommandFixture;
    foreach (['scripts/lint-changed.sh', 'scripts/check-php-syntax.sh', 'scripts/parallel-workers.php'] as $script) {
        $fixture->files->copy($script);
    }

    chmod($fixture->files->root . '/scripts/check-php-syntax.sh', 0755);
    $fixture->files->write('src/Changed.php', "<?php\n\nreturn 1;\n");
    $fixture->fake('git', 'if (in_array("diff", $argv, true)) { echo "src/Changed.php\n"; }');
    $fixture->fake('pint', 'file_put_contents("src/Changed.php", ' . var_export("<?php\n\nreturn {$formatted};\n", true) . ');');

    try {
        $process = $fixture->run(['bash', 'scripts/lint-changed.sh'], ['PHP_BINARY' => PHP_BINARY]);

        expect($fixture->calls('pint'))->toHaveCount(1)
            ->and($process->isSuccessful())->toBe($parses, $process->getOutput() . $process->getErrorOutput());

        if (! $parses) {
            expect($process->getErrorOutput())->toContain('PHP syntax error after formatting: src/Changed.php');
        }
    } finally {
        $fixture->close();
    }
})->with([
    'a formatted file that parses' => ['(new ArrayObject)->count()', true],
    'a formatted file that no longer parses' => ['new ArrayObject->count()', false],
]);
