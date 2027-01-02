<?php

declare(strict_types=1);

namespace Capell\Marketplace\Tests\Support;

use Capell\Core\Support\Process\ProcessFactoryInterface;
use Closure;
use Override;
use Symfony\Component\Process\Process;

/** Answers each program by a part of its command line, in place of Composer and artisan. */
final class ScriptedProcessFactory implements ProcessFactoryInterface
{
    /** @var list<string> */
    public array $commands = [];

    /** @var array<string, array<string, string|false>> What each command was given to read, by its line. */
    public array $environments = [];

    /** @param  array<string, array{0: int, 1?: string, 2?: Closure(): void}>  $answers  Exit code, words on the error stream, and what happens meanwhile. */
    public function __construct(public array $answers = []) {}

    /** @param  array<string, string|false>|null  $environment */
    #[Override]
    public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
    {
        $line = is_array($command) ? implode(' ', $command) : $command;
        $this->commands[] = $line;
        $this->environments[$line] = $environment ?? [];

        foreach ($this->answers as $part => $answer) {
            if (! str_contains($line, $part)) {
                continue;
            }

            if (isset($answer[2])) {
                $answer[2]();
            }

            return $this->process($answer[0], $answer[1] ?? '');
        }

        return $this->process(0, '');
    }

    public function ran(string $part): int
    {
        return count(array_filter($this->commands, static fn (string $line): bool => str_contains($line, $part)));
    }

    private function process(int $exitCode, string $words): Process
    {
        return new Process(['sh', '-c', 'printf %s "$1" >&2; exit $2', 'sh', $words, (string) $exitCode]);
    }
}
