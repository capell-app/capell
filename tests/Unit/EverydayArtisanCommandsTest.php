<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

function everydayArtisanTestbench(string ...$arguments): Process
{
    $root = dirname(__DIR__, 2);
    $process = new Process([PHP_BINARY, $root . '/scripts/run-testbench-command.php', ...$arguments], $root);
    $process->setTimeout(180);
    $process->mustRun();

    return $process;
}

it('lists only the everyday Capell commands', function (): void {
    $registry = json_decode(everydayArtisanTestbench('list', '--format=json')->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    $visible = array_values(array_filter(
        array_column(array_filter($registry['commands'], static fn (array $command): bool => $command['hidden'] === false), 'name'),
        static fn (string $name): bool => str_starts_with($name, 'capell:') || str_starts_with($name, 'marketplace:'),
    ));
    sort($visible);

    // A new command is hidden unless an everyday user needs it. See docs/development/commands.md.
    expect($visible)->toBe([
        'capell:admin-login-link',
        'capell:backup:create',
        'capell:doctor',
        'capell:extension-install',
        'capell:extension-uninstall',
        'capell:frontend-after-install',
        'capell:install',
        'capell:make:extension',
        'capell:make:page-type',
        'capell:make:theme',
        'capell:package-cache:clear',
        'capell:theme:activate',
        'capell:upgrade',
    ]);
});

it('still runs a hidden Capell command by name', function (): void {
    $output = everydayArtisanTestbench('capell:extensions:hash', dirname(__DIR__) . '/Support')->getOutput();

    expect($output)->toMatch('/[a-f0-9]{64}/');
});
