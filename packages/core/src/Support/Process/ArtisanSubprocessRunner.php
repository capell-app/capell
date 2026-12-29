<?php

declare(strict_types=1);

namespace Capell\Core\Support\Process;

use Capell\Core\Support\Composer\ComposerProcessEnvironment;

final readonly class ArtisanSubprocessRunner
{
    public function __construct(private ProcessFactoryInterface $processFactory) {}

    /**
     * @param  list<string>  $arguments
     * @param  callable(string): void  $onLine
     * @param  array<string, string>  $environment  values the child must read instead of the ones this process loaded at boot
     */
    public function run(array $arguments, callable $onLine, ?float $timeout = 120, array $environment = []): int
    {
        $process = $this->processFactory->make(
            [...new RuntimeBinaryResolver()->php(), ...PhpMemoryLimit::arguments(), 'artisan', ...$arguments],
            base_path(),
            [...ArtisanProcessEnvironment::prepare(ComposerProcessEnvironment::forInstall($_SERVER)), ...$environment],
        );
        $process->setTimeout($timeout);
        $process->run(function (string $type, string $buffer) use ($onLine): void {
            foreach (explode("\n", trim($buffer)) as $line) {
                if ($line !== '') {
                    $onLine($line);
                }
            }
        });

        return $process->getExitCode() ?? 1;
    }
}
