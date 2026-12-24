<?php

declare(strict_types=1);

use Capell\Core\Support\PackageRegistry\RunningPackageRemoval;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->cache = sys_get_temp_dir() . '/capell-running-removal-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->cache);
});

afterEach(function (): void {
    File::deleteDirectory($this->cache);
});

it('names every package of the removals that are running, and none once they have ended', function (): void {
    $first = RunningPackageRemoval::begin($this->cache, 'vendor/first');
    $second = RunningPackageRemoval::begin($this->cache, 'vendor/second');
    $first->add(['vendor/first', 'vendor/dependency']);

    expect(RunningPackageRemoval::packages($this->cache))->toEqualCanonicalizing(['vendor/first', 'vendor/dependency', 'vendor/second']);

    $first->end();
    expect(RunningPackageRemoval::packages($this->cache))->toBe(['vendor/second']);

    $second->end();
    expect(RunningPackageRemoval::packages($this->cache))->toBe([])
        ->and(File::files($this->cache))->toBe([]);
});

it('ignores the note of a removal that was killed, and clears it away', function (): void {
    $process = new Process([PHP_BINARY, '-r', sprintf(
        'require %s; $removal = %s::begin(%s, "vendor/killed"); echo "ready"; sleep(60);',
        var_export(new ReflectionClass(RunningPackageRemoval::class)->getFileName(), true),
        RunningPackageRemoval::class,
        var_export($this->cache, true),
    )]);
    $process->start();
    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'ready'));

    expect(RunningPackageRemoval::packages($this->cache))->toBe(['vendor/killed']);

    $process->signal(SIGKILL);
    $process->wait();

    expect(File::files($this->cache))->toHaveCount(1)
        ->and(RunningPackageRemoval::packages($this->cache))->toBe([]);

    RunningPackageRemoval::forgetLeftovers($this->cache);
    expect(File::files($this->cache))->toBe([]);
});

it('goes on without a note when the folder cannot be written', function (): void {
    $removal = RunningPackageRemoval::begin($this->cache . '/missing', 'vendor/first');
    $removal->add(['vendor/dependency']);
    $removal->end();

    expect(RunningPackageRemoval::packages($this->cache . '/missing'))->toBe([]);
});
