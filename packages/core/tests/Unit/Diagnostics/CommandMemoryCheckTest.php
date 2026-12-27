<?php

declare(strict_types=1);

use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckOutcome;
use Capell\Core\Support\Diagnostics\Checks\CommandMemoryCheck;

function commandMemoryRow(string $limit, bool $opcache, bool $commandLine = true): ?DoctorCheckResultData
{
    app()->bind(CommandMemoryCheck::class, fn (): CommandMemoryCheck => new CommandMemoryCheck($limit, $opcache, $commandLine));

    return BuildDoctorReportAction::run(includePackageDoctors: false)->checks->firstWhere('id', 'core.php.command-memory');
}

it('warns when commands may use less memory than they need', function (string $limit, bool $opcache, string $message, string $change): void {
    $row = commandMemoryRow($limit, $opcache);

    expect($row?->outcome())->toBe(DoctorCheckOutcome::Warning)
        ->and($row?->message)->toContain($message)
        ->and($row?->remediation)->toContain($change);
})->with([
    'just under 256 MB without OPcache' => ['255M', false, '255 MB', '256M'],
    'the limit PHP starts with, without OPcache' => ['128M', false, '128 MB', 'opcache.enable_cli=1'],
    'just under 128 MB with OPcache' => ['127M', true, '127 MB', '128M'],
]);

it('has no row when there is nothing to change', function (string $limit, bool $opcache, bool $commandLine): void {
    expect(commandMemoryRow($limit, $opcache, $commandLine))->toBeNull();
})->with([
    'enough without OPcache' => ['256M', false, true],
    'enough with OPcache' => ['128M', true, true],
    'no limit' => ['-1', false, true],
    'a figure that PHP reads as 1G, with a warning' => ['1.5G', false, true],
    'a web request, which has a limit of its own' => ['128M', false, false],
]);
