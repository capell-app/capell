<?php

declare(strict_types=1);

use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Actions\Diagnostics\BuildThemeDoctorReportAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorReportData;
use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Support\Health\DiskCapacityHealthCheck;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;

/**
 * What each check says in both languages, by its ID, where the two are the same.
 *
 * @param  Closure(): DoctorReportData  $report
 * @return list<string>
 */
function checksWithTheSameWords(Closure $report): array
{
    app()->setLocale('en');
    $english = collect($report()->checks)->keyBy(fn (DoctorCheckResultData $check): string => $check->id);
    app()->setLocale('de');
    $german = collect($report()->checks)->keyBy(fn (DoctorCheckResultData $check): string => $check->id);

    expect($german->keys()->all())->toBe($english->keys()->all())->not->toBeEmpty();

    $same = [];

    foreach ($german as $id => $check) {
        $original = $english->get($id);

        if ($check->label === $original?->label
            || $check->message === $original?->message
            || ($check->remediation !== null && $check->remediation === $original?->remediation)) {
            $same[] = $id . ': ' . $check->label . ' | ' . $check->message . ' | ' . $check->remediation;
        }
    }

    return $same;
}

it('says in German what every doctor check looks at, found and advises', function (): void {
    expect(checksWithTheSameWords(fn (): DoctorReportData => BuildDoctorReportAction::run()))->toBe([]);
});

it('says in German what the theme doctor finds in a theme that has nothing', function (): void {
    $folder = sys_get_temp_dir() . '/theme-without-files-' . bin2hex(random_bytes(4));

    // The manifest loader names what is wrong with a file in English, for developers.
    expect(array_values(array_filter(
        checksWithTheSameWords(fn (): DoctorReportData => BuildThemeDoctorReportAction::run('nothing', $folder)),
        fn (string $check): bool => ! str_contains($check, 'Manifest des Themes'),
    )))->toBe([]);
});

it('says in German how much room the disk has', function (): void {
    app()->setLocale('de');

    $result = new DiskCapacityHealthCheck(path: '/', minimumFreeBytes: 2048, probe: static fn (): int => 1024)->run();

    expect($result->summary)->toContain('frei, nötig sind mindestens')
        ->and($result->remediation)->toStartWith('Schaffen Sie Speicherplatz');
});

it('advises a command that can be run when a theme has no manifest', function (string $locale): void {
    app()->setLocale($locale);

    $report = BuildThemeDoctorReportAction::run('acme', sys_get_temp_dir() . '/theme-without-files-' . bin2hex(random_bytes(4)));
    $manifest = collect($report->checks)->firstOrFail(fn (DoctorCheckResultData $check): bool => $check->id === 'theme.manifest.valid');

    expect($manifest->remediation)->toContain('php artisan capell:make:theme acme --local');
})->with(['en', 'de']);

it('says in German that a rebuild failed for a reason nobody noted', function (): void {
    app()->setLocale('de');
    $folder = sys_get_temp_dir() . '/capell-rebuild-failed-' . bin2hex(random_bytes(4));
    $freshness = new PackageCacheFreshness(new Filesystem, $folder, $folder);
    File::ensureDirectoryExists(dirname($freshness->rebuildFailedPath()));
    File::put($freshness->rebuildFailedPath(), '');

    try {
        expect($freshness->describe(PackageCacheState::RebuildFailed))->toContain('(ein unbekannter Fehler)');
    } finally {
        File::deleteDirectory($folder);
    }
});
